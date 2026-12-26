<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;

class ServerReloadAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('reload')
            ->description('reload EasySwoole server')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'));
    }
    public function __construct(private ?ServerControlService $server = null)
    { $this->server ??= new ServerControlService(); }

    protected function handle(Input $input): CommandResult
    {
        $description = (new RuntimeInstance(RUNNING_ROOT, $input->option('mode') ?? 'dev'))->read();
        $pidFile = $description['pidFile'];
        $pid = $this->server->reload($pidFile);
        return CommandResult::success("send server reload command to pid:{$pid} at " . date('Y-m-d H:i:s'));
    }
}
