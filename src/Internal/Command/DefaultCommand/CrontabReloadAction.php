<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\{ActionDefinition, Option};
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;

class CrontabReloadAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('reload')->description('reload crontab processes; default SIGTERM')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'))
            ->option(Option::flag('force', 'use SIGKILL; default SIGTERM'));
    }

    protected function handle(Input $input): CommandResult
    {
        $reply = $this->runtime->call('crontabReload', ['signal' => $input->option('force') ? SIGKILL : SIGTERM]);
        return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->data);
    }
}
