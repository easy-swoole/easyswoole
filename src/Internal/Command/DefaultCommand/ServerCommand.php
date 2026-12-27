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
use EasySwoole\EasySwoole\Internal\Command\RuntimeClient;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use UnexpectedValueException;

/** 服务组命令集中声明操作，帮助和参数校验交给 Command 组件。 */
class ServerCommand implements CommandInterface
{
    public function __construct(
        private ?RuntimeClient $runtime = null,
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
                ->metadata('runtime', true)
        );
        $definition->action(
            ActionDefinition::create('stop')
                ->description('stop EasySwoole server')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('force', 'stop with SIGKILL'))
        );
        $definition->action(
            ActionDefinition::create('reload')
                ->description('reload EasySwoole server')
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
            $conf->setConf('MAIN_SERVER.SETTING.user', get_current_user());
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
        $description = (new RuntimeInstance(RUNNING_ROOT, $input->option('mode') ?? 'dev'))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->stop($pidFile, $input->option('force'));
        return CommandResult::success("server stop for pid {$pid} at " . date('Y-m-d H:i:s'));
    }

    private function reload(Input $input): CommandResult
    {
        $this->server ??= new ServerControlService();
        $description = (new RuntimeInstance(RUNNING_ROOT, $input->option('mode') ?? 'dev'))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->reload($pidFile);
        return CommandResult::success("send server reload command to pid:{$pid} at " . date('Y-m-d H:i:s'));
    }

    private function status(Input $input): CommandResult
    {
        $this->runtime ??= new RuntimeClient();
        $this->runtime->setMode($input->option('mode') ?? 'dev');
        $reply = $this->runtime->call('serverStatus');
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
