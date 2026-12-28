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
use UnexpectedValueException;

/** 服务组命令集中声明操作，帮助和参数校验交给 Command 组件。 */
class ServerCommand implements CommandInterface
{
    public function __construct(
        private ?BridgeClient $runtime = null,
        private ?ServerControlService $server = null,
    ) {}

    public static function createDefinition(): CommandDefinition
    {
        $definition = CommandDefinition::create('server')->description('EasySwoole server manager');
        $definition->action(
            ActionDefinition::create('start')
                ->description('start EasySwoole server')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('d', 'start with daemonize mode'))
        );
        $definition->action(
            ActionDefinition::create('stop')
                ->description('stop EasySwoole server')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('force', 'fetch a Bridge process snapshot and send SIGKILL from CLI; exit is not guaranteed'))
                ->option(Option::number('timeout', 'stop timeout in seconds; with --force, limits the Bridge snapshot request', default: 15)
                    ->validate(static fn ($value) => $value > 0 ? true : 'timeout must be positive'))
        );
        $definition->action(
            ActionDefinition::create('restart')
                ->description('stop EasySwoole server and start again; daemonize by default')
                ->option(Option::string('mode', 'run mode, such as --mode=produce', default: 'dev'))
                ->option(Option::flag('d', 'start with daemonize mode; use --d=false for foreground', default: true))
                ->option(Option::flag('force', 'send SIGKILL to a Bridge process snapshot before waiting for the old instance'))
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
            'stop', 'restart', 'reload' => $this->control($input, $console),
            'status' => $this->status(),
        };
    }

    private function start(Input $input, Console $console): CommandResult
    {
        $result = new CommandResult();
        defined('EASYSWOOLE_RUNNING') or define('EASYSWOOLE_RUNNING', true);
        $conf = Config::getInstance();
        if ($input->action() === 'restart' || $input->provided('d')) {
            $conf->setConf('MAIN_SERVER.SETTING.daemonize', $input->option('d'));
        }
        if (empty($conf->getConf('MAIN_SERVER.SETTING.user'))) {
            // 有用户名映射时明确写入；无映射时沿用当前进程身份。
            $uid = posix_geteuid();
            $user = posix_getpwuid($uid);
            if ($user !== false) {
                $conf->setConf('MAIN_SERVER.SETTING.user', $user['name']);
            }
        }
        $displayItem = Utility::generateEnv(Config::getInstance(), Core::getInstance()->runMode());
        $msg = Utility::easySwooleLog() . "\nEnvironment\n";
        $msg .= Utility::formatStatusSection($displayItem, true) . "\n";
        $console->line(rtrim($msg));
        Core::getInstance()->createServer()->start();
        return $result;
    }

    private function control(Input $input, Console $console): CommandResult
    {
        $mode = Core::getInstance()->runMode();
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $mode);
        $description = $instance->read();

        // 强杀使用带 runId 的 Bridge 快照。普通控制先排除已释放实例留下的 PID 文件。
        $force = $input->option('force');
        if (!$force && !$instance->isOccupied()) {
            return CommandResult::failure("no running server for mode {$mode}");
        }

        $this->server ??= new ServerControlService();
        if ($input->action() === 'reload') {
            $pid = $this->server->reload($description['pidFile']);
            return CommandResult::success("reload signal sent to PID {$pid} for native Swoole Workers only at " . date('Y-m-d H:i:s'));
        }

        // 重启时，停止服务和等待实例锁释放共用一次时间预算。
        $timeout = $input->option('timeout');
        $restart = $input->action() === 'restart';
        $deadline = ($restart || $force) ? Deadline::after($timeout) : null;
        if ($force) {
            $result = $this->forceStop($description, $deadline);
            if (!$restart || $result->exitCode !== 0) {
                return $result;
            }
            $console->line($result->message);
            $pid = $description['masterPid'];
        } else {
            ['pid' => $pid, 'stopped' => $stopped] = $this->server->stop(
                $description['pidFile'],
                $deadline?->remaining() ?? $timeout
            );
            if (!$stopped) {
                $command = 'php easyswoole.php server stop --force';
                if ($input->provided('mode')) {
                    $modeArg = preg_match('/\A[a-zA-Z0-9_.-]+\z/', $mode) ? $mode : escapeshellarg($mode);
                    $command .= ' --mode=' . $modeArg;
                }
                return CommandResult::failure("stop server fail for pid:{$pid}, try [{$command}] again");
            }
            if (!$restart) {
                return CommandResult::success("server stop for pid {$pid} at " . date('Y-m-d H:i:s'));
            }
        }
        $instance->acquire($deadline->remaining());
        $instance->release();
        $console->line("server stopped for pid {$pid}; restarting");

        // 复用命令执行前已初始化的应用，旧实例退出后才创建新服务。
        return $this->start($input, $console);
    }

    /** 先完整取得快照，再由当前 CLI 发信号，Bridge 本身不执行强杀。 */
    private function forceStop(array $description, Deadline $deadline): CommandResult
    {
        $runtime = $this->runtime ?? Bridge::getInstance()->client();
        $reply = $runtime->call('serverProcessInfo', timeout: $deadline->remaining(), expectedRunId: $description['runId']);
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message ?? 'cannot query server process snapshot');
        }
        $results = $this->server->forceStop($reply->data);
        $failed = false;
        $lines = ['SIGKILL attempted for snapshot targets; process exit is not confirmed.'];
        foreach ($results as $row) {
            $lines[] = "PID {$row['pid']}: {$row['message']}";
            $failed = $failed || $row['code'] !== 'ok';
        }
        return new CommandResult($failed ? 1 : 0, implode(PHP_EOL, $lines), $results);
    }

    private function status(): CommandResult
    {
        $runtime = $this->runtime ?? Bridge::getInstance()->client();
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
