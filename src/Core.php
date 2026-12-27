<?php
/**
 * 由 PhpStorm 创建。
 * 作者：yf
 * 日期：2018/5/28
 * 时间：下午6:07
 */

namespace EasySwoole\EasySwoole;


use EasySwoole\Component\Container\Di;
use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\AbstractInterface\Log\LoggerInterface;
use EasySwoole\EasySwoole\AbstractInterface\Log\TriggerLocation;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Internal\Bridge\Bridge;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Utility\DefaultLogger;
use EasySwoole\EasySwoole\Utility\DefaultTrigger;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\Process\ProcessReporter;
use InvalidArgumentException;
use Phar;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Server;
use Swoole\Timer;
use Throwable;

////////////////////////////////////////////////////////////////////
//                          _ooOoo_                               //
//                         o8888888o                              //
//                         88" . "88                              //
//                         (| ^_^ |)                              //
//                         O\  =  /O                              //
//                      ____/`---'\____                           //
//                    .'  \\|     |//  `.                         //
//                   /  \\|||  :  |||//  \                        //
//                  /  _||||| -:- |||||-  \                       //
//                  |   | \\\  -  /// |   |                       //
//                  | \_|  ''\---/''  |   |                       //
//                  \  .-\__  `-`  ___/-. /                       //
//                ___`. .'  /--.--\  `. . ___                     //
//            \  \ `-.   \_ __\ /__ _/   .-` /  /                 //
//      ========`-.____`-.___\_____/___.-`____.-'========         //
//                           `=---='                              //
//      ^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^^        //
//      佛祖保佑                永无BUG               永不修改        //
////////////////////////////////////////////////////////////////////


class Core
{
    use Singleton;

    protected string $runMode = 'dev';
    private ?RuntimeInstance $runtimeInstance = null;
    private ?Bridge $bridge = null;

    function __construct()
    {
        defined('SWOOLE_VERSION') or define('SWOOLE_VERSION', intval(phpversion('swoole')));
        defined('IN_PHAR') or define('IN_PHAR', extension_loaded('phar') && boolval(Phar::running(false)));
        defined('RUNNING_ROOT') or define('RUNNING_ROOT', realpath(getcwd()));
        defined('EASYSWOOLE_ROOT') or define('EASYSWOOLE_ROOT', IN_PHAR ? Phar::running() : realpath(getcwd()));
        defined('EASYSWOOLE_SERVER') or define('EASYSWOOLE_SERVER', 1);
        defined('EASYSWOOLE_WEB_SERVER') or define('EASYSWOOLE_WEB_SERVER', 2);
        defined('EASYSWOOLE_WEB_SOCKET_SERVER') or define('EASYSWOOLE_WEB_SOCKET_SERVER', 3);
        //支持phar或者是其他打包方式
        $eventFile = RUNNING_ROOT . '/EasySwooleEvent.php';
        if (!file_exists($eventFile)) {
            $eventFile = EASYSWOOLE_ROOT . '/EasySwooleEvent.php';
            if(!file_exists($eventFile)){
                throw new RuntimeException("EasySwooleEvent.php file miss, check again or run php easyswoole.php install again");
            }
        }
        require_once $eventFile;
    }

    function runMode(string|null $mode = null): string
    {
        if (!empty($mode)) {
            $this->runMode = $mode;
        }
        return $this->runMode;
    }

    function initialize(string|null $mode = null): static
    {
        if(empty($mode) && empty($this->runMode)) {
            $mode = 'dev';
        }

        $this->runMode($mode);
        //先加载配置文件
        $this->loadEnv();
        //临时文件和Log目录初始化
        $this->sysDirectoryInit();
        // 在用户 initialize 前准备全局共享注册器。
        ProcessRegistry::getInstance();
        EasySwooleEvent::initialize();
        //注册错误回调
        $this->registerErrorHandler();
        return $this;
    }

    function createServer(): static
    {
        $conf = Config::getInstance()->getConf('MAIN_SERVER');
        if (array_key_exists('task_worker_num', $conf['SETTING'])) {
            throw new InvalidArgumentException(
                'MAIN_SERVER.SETTING.task_worker_num is not supported. '
                . 'use MAIN_SERVER.TASK.workerNum to configure EasySwoole task processes instead.'
            );
        }
        $this->runtimeInstance = new RuntimeInstance(RUNNING_ROOT, $this->runMode);
        $this->runtimeInstance->acquire();
        try {
            ServerManager::getInstance()->createSwooleServer(
                $conf['PORT'], $conf['SERVER_TYPE'], $conf['LISTEN_ADDRESS'], $conf['SETTING'], $conf['RUN_MODEL'], $conf['SOCK_TYPE']
            );
            // 默认事件先注册，应用在 mainServerCreate 中可用 set 完整接管。
            $this->registerDefaultCallBack($conf['SERVER_TYPE']);
            EasySwooleEvent::mainServerCreate(ServerManager::getInstance()->getEventRegister());
            $this->extraHandler();
        } catch (Throwable $error) {
            $this->runtimeInstance->release();
            throw $error;
        }
        return $this;
    }

    function start(): void
    {
        //给主进程也命名
        $serverName = Config::getInstance()->getConf('SERVER_NAME');
        $this->setProcessName($serverName);

        //启动
        ServerManager::getInstance()->start();
    }

    private function sysDirectoryInit(): void
    {
        //创建临时目录    请以绝对路径，不然守护模式运行会有问题
        $tempDir = Config::getInstance()->getConf('TEMP_DIR');
        if (empty($tempDir)) {
            $tempDir = RUNNING_ROOT . '/Temp';
            Config::getInstance()->setConf('TEMP_DIR', $tempDir);
        } else {
            $tempDir = rtrim($tempDir, '/');
        }
        if (!is_dir($tempDir)) {
            if (!mkdir($tempDir, 0777, true) && !is_dir($tempDir)) {
                throw new RuntimeException('cannot create temporary directory');
            }
        }
        defined('EASYSWOOLE_TEMP_DIR') or define('EASYSWOOLE_TEMP_DIR', $tempDir);

        $logDir = Config::getInstance()->getConf('LOG.dir');
        if (empty($logDir)) {
            $logDir = RUNNING_ROOT . '/Log';
            Config::getInstance()->setConf('LOG.dir', $logDir);
        } else {
            $logDir = rtrim($logDir, '/');
        }
        if (!is_dir($logDir)) {
            if (!mkdir($logDir, 0777, true) && !is_dir($logDir)) {
                throw new RuntimeException('cannot create log directory');
            }
        }
        defined('EASYSWOOLE_LOG_DIR') or define('EASYSWOOLE_LOG_DIR', $logDir);

        $mode = $this->runMode();

        // 设置默认文件目录值(如果自行指定了目录则优先使用指定的)
        if (!Config::getInstance()->getConf('MAIN_SERVER.SETTING.pid_file')) {
            Config::getInstance()->setConf('MAIN_SERVER.SETTING.pid_file', $tempDir . "/{$mode}.pid");
        }
        if (!Config::getInstance()->getConf('MAIN_SERVER.SETTING.log_file')) {
            Config::getInstance()->setConf('MAIN_SERVER.SETTING.log_file', $logDir . "/{$mode}.swoole.log");
        }
    }

    private function registerErrorHandler(): void
    {
        ini_set("display_errors", "On");
        $level = Di::getInstance()->get(SysConst::ERROR_REPORT_LEVEL);
        if ($level === null) {
            $level = E_ALL;
        }
        error_reporting($level);

        //初始化配置Logger
        $logger = Di::getInstance()->get(SysConst::LOGGER_HANDLER);
        if (!$logger instanceof LoggerInterface) {
            $logger = Config::getInstance()->getConf('LOG.handler');
        }
        if (!$logger instanceof LoggerInterface) {
            $logger = new DefaultLogger(EASYSWOOLE_LOG_DIR,$this->runMode);
        }
        Logger::getInstance($logger);
        $levels = Config::getInstance()->getConf('LOG.logLevels');
        Logger::getInstance()->logLevels($levels);

        $ignoreCategory = Config::getInstance()->getConf('LOG.ignoreCategory');
        Logger::getInstance()->ignoreCategory($ignoreCategory);

        $displayConsole = Config::getInstance()->getConf('LOG.displayConsole');
        Logger::getInstance()->displayConsole($displayConsole);

        //初始化追追踪器
        $trigger = Di::getInstance()->get(SysConst::TRIGGER_HANDLER);
        if(empty($trigger)){
            $trigger = new DefaultTrigger();
        }
        Trigger::getInstance($trigger);

        //在没有配置自定义错误处理器的情况下，转化为trigger处理
        $errorHandler = Di::getInstance()->get(SysConst::ERROR_HANDLER);
        if (!is_callable($errorHandler)) {
            $errorHandler = function ($errorCode, $description, $file = null, $line = null) {
                $l = new TriggerLocation();
                $l->setFile($file);
                $l->setLine($line);
                Trigger::getInstance()->error($description, $errorCode, $l);
            };
        }
        set_error_handler($errorHandler);

        $func = Di::getInstance()->get(SysConst::SHUTDOWN_FUNCTION);
        if (!is_callable($func)) {
            $func = function () {
                $error = error_get_last();
                if (!empty($error)) {
                    $l = new TriggerLocation();
                    $l->setFile($error['file']);
                    $l->setLine($error['line']);
                    Trigger::getInstance()->error($error['message'], $error['type'], $l);
                }
            };
        }
        register_shutdown_function($func);
    }

    private function registerDefaultCallBack(int $serverType): void
    {
        $register = ServerManager::getInstance()->getEventRegister();
        $name = Config::getInstance()->getConf('SERVER_NAME');
        $group = $name . '.' . $this->runMode;
        $register->add(EventRegister::onStart, function (): void {
            $this->runtimeInstance->publish([
                'masterPid' => getmypid(),
                'pidFile' => Config::getInstance()->getConf('MAIN_SERVER.SETTING.pid_file'),
                'socketPath' => $this->bridge->getConfig()->getSocketFile(),
                'maxPacketSize' => $this->bridge->maxPacketSize,
            ]);
        });
        $register->add(EventRegister::onManagerStart, function () use ($name): void {
            $this->setProcessName($name . '.Manager');
        });
        $reporter = null;
        $heartbeatTimer = null;
        $register->add(EventRegister::onWorkerStart, function (Server $server, int $workerId) use ($group, &$reporter, &$heartbeatTimer): void {
            $processName = $group . '.Worker.' . $workerId;
            $this->setProcessName($processName);
            // 只采样业务 Worker，master 和 manager 的运行管理由 Swoole 负责。
            memory_reset_peak_usage();
            $reporter = ProcessRegistry::getInstance()->registerCurrent(
                'easyswoole.worker.' . $workerId, $processName, $group . '.Worker');
            register_shutdown_function($reporter->shutdown(...));
            if (!$reporter->heartBeat()) {
                return;
            }
            $timer = Timer::tick(ProcessReporter::HEARTBEAT_INTERVAL_MS,
                static function (int $timerId) use ($reporter, &$heartbeatTimer): void {
                    if (!$reporter->heartBeat()) {
                        Timer::clear($timerId);
                        $heartbeatTimer = null;
                    }
                });
            if ($timer === false) {
                Trigger::getInstance()->error('Failed to create Worker heartbeat timer', E_USER_WARNING);
                return;
            }
            $heartbeatTimer = $timer;
        });

        $stopReporter = static function () use (&$reporter, &$heartbeatTimer): void {
            if ($heartbeatTimer !== null) {
                Timer::clear($heartbeatTimer);
                $heartbeatTimer = null;
            }
            $reporter?->shutdown();
        };
        foreach ([EventRegister::onWorkerStop, EventRegister::onWorkerExit] as $event) {
            $register->add($event, $stopReporter);
        }
        $register->add(EventRegister::onShutdown, function (): void {
            $this->runtimeInstance->cleanup();
            $this->runtimeInstance->release();
        });

        if (in_array($serverType, [EASYSWOOLE_WEB_SERVER, EASYSWOOLE_WEB_SOCKET_SERVER], true)
            && !$register->get(EventRegister::onRequest)) {
            $request = function (SwooleRequest $nativeRequest, SwooleResponse $nativeResponse): void {
                // 每次请求独立准备对象和钩子，不缓存请求处理器或异常状态。
                try {
                    $request = new Request($nativeRequest);
                    $response = new Response($nativeResponse);
                    $di = Di::getInstance();
                    $onRequest = $di->get(SysConst::HTTP_GLOBAL_ON_REQUEST);
                    $afterRequest = $di->get(SysConst::HTTP_GLOBAL_AFTER_REQUEST);
                    $exceptionHandler = $di->get(SysConst::HTTP_EXCEPTION_HANDLER);
                } catch (Throwable $error) {
                    Trigger::getInstance()->throwable($error);
                    return;
                }

                try {
                    if ($onRequest === null || $onRequest($request, $response) !== false) {
                        Dispatcher::getInstance()->dispatch($request, $response);
                    }
                } catch (Throwable $error) {
                    $this->handleHttpException($error, $request, $response, $exceptionHandler);
                } finally {
                    // 结束钩子始终在响应提交前执行一次。
                    try {
                        if ($afterRequest !== null) {
                            $afterRequest($request, $response);
                        }
                    } catch (Throwable $error) {
                        $this->handleHttpException($error, $request, $response, $exceptionHandler);
                    }

                    // 已提交或移交的响应不再发送；其余响应只安排一次提交。
                    try {
                        if ($response->isEndResponse() < Response::STATUS_REAL_END && !$response->send()) {
                            Trigger::getInstance()->throwable(new RuntimeException('HTTP response commit failed'));
                        }
                    } catch (Throwable $error) {
                        Trigger::getInstance()->throwable($error);
                    }
                }
            };
            $register->set(EventRegister::onRequest, $request);
            $register->add(EventRegister::onWorkerStart, static function () use ($register, $request): void {
                // 用户 set(request) 接管后，不初始化已不再使用的默认 Dispatcher。
                if (!in_array($request, $register->get(EventRegister::onRequest) ?? [], true)) {
                    return;
                }
                $dispatcher = Dispatcher::getInstance();
                if (Coroutine::getCid() >= 0) {
                    $dispatcher->initialize();
                } else {
                    Coroutine::create($dispatcher->initialize(...));
                }
            });
        }
    }

    /** 异常策略由框架处理，未发送响应的重置交给 HTTP 组件。 */
    private function handleHttpException(Throwable $error, Request $request, Response $response, mixed &$handler): void
    {
        if ($handler !== null) {
            try {
                $handler($error, $request, $response);
                return;
            } catch (Throwable $handlerError) {
                // 仅本次请求停用失败的处理器，后续异常继续使用默认处理。
                $handler = null;
                Trigger::getInstance()->throwable($handlerError);
            }
        }
        Trigger::getInstance()->throwable($error);
        // reset 会清除旧正文、文件和响应头；逻辑结束或已开始发送时保留原响应。
        if ($response->reset()) {
            $response->withStatus(500);
            $response->write('Internal Server Error');
        }
    }

    public function loadEnv(): void
    {
        $file = RUNNING_ROOT . "/{$this->runMode}.php";
        if (!file_exists($file)) {
            $file = EASYSWOOLE_ROOT . "/{$this->runMode}.php";
            if(!file_exists($file)){
                throw new RuntimeException("can not load config file {$this->runMode}.php");
            }
        }
        Config::getInstance()->loadFile($file);
    }

    private function extraHandler(): void
    {
        $registry = ProcessRegistry::getInstance();
        $task = TaskManager::getInstance();
        $crontab = Crontab::getInstance();
        $task->attachRegistry($registry);
        $crontab->attachRegistry($registry);
        $this->bridge = new Bridge($this->runtimeInstance,
            new BaseService($registry, ServerManager::getInstance()->getSwooleServer(), $task, $crontab));
        $registry->addProcess($this->bridge);
        $registry->attachToServer(ServerManager::getInstance()->getSwooleServer());
    }

    /**
     * 设置进程名
     * @param string $processName
     */
    protected function setProcessName(string $processName = ''): void
    {
        if (empty($processName)) {
            return;
        }
        $banOS = ['Darwin','CYGWIN','WINNT'];
        foreach ($banOS as $os){
            if (str_contains(PHP_OS, $os)) {
                return ;
            }
        }
        
        if (function_exists('cli_set_process_title')) {
            cli_set_process_title($processName);
        } else if (function_exists('swoole_set_process_name')) {
            swoole_set_process_name($processName);
        }
    }
}
