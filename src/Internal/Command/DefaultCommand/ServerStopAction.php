<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;

class ServerStopAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('stop')
            ->description('stop EasySwoole server')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'))
            ->option(Option::flag('force', 'stop with SIGKILL'));
    }
    public function __construct(private ?\EasySwoole\EasySwoole\Internal\Command\ServerControlService $server = null)
    { $this->server ??= new \EasySwoole\EasySwoole\Internal\Command\ServerControlService(); }

    protected function handle(Input $input): CommandResult
    {
        $description = (new \EasySwoole\EasySwoole\Runtime\RuntimeInstance(RUNNING_ROOT, $input->option('mode') ?? 'dev'))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->stop($pidFile, $input->option('force'));
        return CommandResult::success("server stop for pid {$pid} at " . date('Y-m-d H:i:s'));
    }
}
