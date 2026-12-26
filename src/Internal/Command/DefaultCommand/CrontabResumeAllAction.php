<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;


class CrontabResumeAllAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('resumeAll')
            ->description('resume all crontab task')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'));
    }
    protected function handle(Input $input): CommandResult
    {
        $reply = $this->runtime->call('resumeAllCrontabRule', []);
        return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->isSuccess() ? $reply->message : null);
    }
}
