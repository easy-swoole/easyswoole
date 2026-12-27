<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Internal\Deadline;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use RuntimeException;
use UnexpectedValueException;

/** 服务组命令集中声明操作，帮助和参数校验交给 Command 组件。 */
class ServerCommand implements CommandInterface
{
    private ?Input $runtimeInput = null;

    public function __construct(
        private ?BridgeClient $runtime = null,
        private ?ServerControlService $server = null,
    ) {}

    public static function createDefinition(): CommandDefinition
    {
        $definition = CommandDefinition::create('server')->description('EasySwoole server manager')->metadata('runtime', false);
        $definition->action(
            ActionDefinition::create('start')
                ->description('start EasySwoole server')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('d', 'start with daemonize mode'))
                ->metadata('runtime', true)
        );
        $definition->action(
            ActionDefinition::create('stop')
                ->description('stop EasySwoole server')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('force', 'stop with SIGKILL'))
                ->option(Option::number('timeout', 'maximum wait for old server exit in seconds', default: 15)
                    ->validate(static fn ($value) => $value > 0 ? true : 'timeout must be positive'))
        );
        $definition->action(
            ActionDefinition::create('restart')
                ->description('stop EasySwoole server and start again; daemonize by default')
                ->option(Option::string('mode', 'run mode, such as --mode=produce', default: 'dev'))
                ->option(Option::flag('d', 'start with daemonize mode; use --d=false for foreground', default: true))
                ->option(Option::flag('force', 'stop the old server with SIGKILL'))
                ->option(Option::number('timeout', 'maximum wait for old server exit in seconds', default: 15)
                    ->validate(static fn ($value) => $value > 0 ? true : 'timeout must be positive'))
        );
        $definition->action(
            ActionDefinition::create('reload')
                ->description('reload native Swoole Workers only')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
        );
        $definition->action(
            ActionDefinition::create('status')
                ->description('get EasySwoole server status')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', true)
        );
        return $definition;
    }

    public function definition(): CommandDefinition
    {
        return self::createDefinition();
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        return match ($input->action()) {
            'start' => $this->start($input, $console),
            'stop' => $this->stop($input),
            'restart' => $this->restart($input, $console),
            'reload' => $this->reload($input),
            'status' => $this->status($input),
        };
    }

    private function start(Input $input, Console $console): CommandResult
    {
        $result = new CommandResult();
        defined('EASYSWOOLE_RUNNING') or define('EASYSWOOLE_RUNNING', true);
        $conf = Config::getInstance();
        $daemonize = $input->option('d');
        if ($daemonize) {
            $conf->setConf("MAIN_SERVER.SETTING.daemonize", $daemonize);
        }
        if (empty($conf->getConf('MAIN_SERVER.SETTING.user'))) {
            // 使用启动进程的有效身份，供启动输出和后续状态查询读取。
            $uid = posix_geteuid();
            $user = posix_getpwuid($uid);
            if ($user === false) {
                throw new RuntimeException("cannot resolve system user for effective UID {$uid}");
            }
            $conf->setConf('MAIN_SERVER.SETTING.user', $user['name']);
        }
        $displayItem = Utility::generateEnv(Config::getInstance(), Core::getInstance()->runMode());
        $msg = Utility::easySwooleLog() . "\nEnvironment\n";
        $msg .= Utility::formatStatusSection($displayItem, true) . "\n";
        $console->line(rtrim($msg));
        Core::getInstance()->createServer()->start();
        return $result;
    }

    private function stop(Input $input): CommandResult
    {
        $this->server ??= new ServerControlService();
        $mode = $input->option('mode') ?? 'dev';
        $config = new Config();
        $config->loadMode($mode);
        $description = (new RuntimeInstance($config->tempDir(), $mode))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->stop($pidFile, $input->option('force'), $input->option('timeout'));
        return CommandResult::success("server stop for pid {$pid} at " . date('Y-m-d H:i:s'));
    }

    private function restart(Input $input, Console $console): CommandResult
    {
        $mode = $input->option('mode');
        $config = new Config();
        $config->loadMode($mode);
        $instance = new RuntimeInstance($config->tempDir(), $mode);
        $description = $instance->read();
        $this->server ??= new ServerControlService();
        // 先停止，再等待全部继承实例锁的进程退出，共用一次时间预算。
        $deadline = Deadline::after($input->option('timeout'));
        $pid = $this->server->stop($description['pidFile'], $input->option('force'), $deadline->remaining());
        $instance->acquire($deadline->remaining());
        $instance->release();
        $console->line("server stopped for pid {$pid}; restarting");

        // 新服务只在旧实例完全退出后初始化，沿用原有启动链和事件。
        Utility::opCacheClear();
        Core::getInstance()->initialize($instance->mode);
        Config::getInstance()->setConf('MAIN_SERVER.SETTING.daemonize', $input->option('d'));
        return $this->start($input, $console);
    }

    private function reload(Input $input): CommandResult
    {
        $this->server ??= new ServerControlService();
        $mode = $input->option('mode') ?? 'dev';
        $config = new Config();
        $config->loadMode($mode);
        $description = (new RuntimeInstance($config->tempDir(), $mode))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->reload($pidFile);
        return CommandResult::success("reload signal sent to master PID {$pid} for native Swoole Workers only at " . date('Y-m-d H:i:s'));
    }

    private function status(Input $input): CommandResult
    {
        // 同一次 watch 复用定位结果；下一次分发（包括相同模式）重新读取配置。
        if ($this->runtime === null || ($this->runtimeInput !== null && $this->runtimeInput !== $input)) {
            $this->runtime = Bridge::getInstance()->client($input->option('mode') ?? 'dev');
            $this->runtimeInput = $input;
        }
        $runtime = $this->runtime;
        $reply = $runtime->call('serverStatus');
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message ?? 'cannot query server status');
        }
        $data = $reply->data;
        if (!is_array($data) || !isset($data['env'], $data['runtime']) || !is_array($data['env']) || !is_array($data['runtime'])) {
            throw new UnexpectedValueException('invalid server status returned by Bridge');
        }
        $lines = ['Server status'];
        foreach (['Environment' => 'env', 'Runtime' => 'runtime'] as $title => $section) {
            $lines[] = '';
            $lines[] = $title;
            $lines[] = Utility::formatStatusSection($data[$section], $section === 'env');
        }
        return CommandResult::success(implode(PHP_EOL, $lines), $data);
    }
}
