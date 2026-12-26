<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Selection\Choice;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use UnexpectedValueException;

/** 暂停、恢复和立即执行共用的目标选择与确认流程。 */
abstract class CrontabTaskAction extends FrameworkAction
{
    protected function handle(Input $input): CommandResult
    {
        $action = $input->action();
        $bridgeAction = match ($action) {
            'stop' => 'stopCrontabRule',
            'resume' => 'resumeCrontabRule',
            'runJobNow' => 'runCrontabJobNow',
        };
        $timeout = $action === 'runJobNow' ? 7.0 : 3.0;
        $taskName = $input->option('taskName');
        if ($taskName !== null) {
            $reply = $this->runtime->call($bridgeAction, ['taskName' => $taskName], $timeout);
            return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->message);
        }
        if (!$this->isInteractive()) {
            return CommandResult::failure('interactive selection requires a terminal; pass --taskName');
        }
        $snapshot = $this->runtime->call('crontabInfo');
        if (!$snapshot->isSuccess()) { return CommandResult::failure($snapshot->message); }
        if (!is_array($snapshot->data)) { throw new UnexpectedValueException('invalid crontab task list returned by Bridge'); }
        if (!$snapshot->data) { return CommandResult::success('no crontab tasks available', []); }
        $choices = [];
        foreach ($snapshot->data as $name => $task) {
            $task['taskName'] = (string) $name;
            $choices[] = $task;
        }
        $verb = $action === 'runJobNow' ? 'run now' : $action;
        $selected = $this->selectTasks($choices, $verb);
        if (!$selected) { return CommandResult::success('task selection cancelled', []); }
        $names = implode(', ', array_map(Utility::formatCrontabLabel(...), $selected));
        $answer = $this->readInput(ucfirst($verb) . " tasks: {$names}? [y/N]: ");
        if (!in_array(strtolower(trim($answer ?? '')), ['y', 'yes'], true)) {
            return CommandResult::success('task selection cancelled', []);
        }
        $expected = [];
        foreach ($selected as $task) {
            $expected[$task['taskName']] = ['taskRule' => $task['taskRule'], 'isStop' => $task['isStop']];
        }
        $reply = $this->runtime->call($bridgeAction, [
            'runId' => $snapshot->runId,
            'taskNames' => array_column($selected, 'taskName'),
            'expected' => $expected,
        ], $action === 'runJobNow' ? $timeout * count($selected) : $timeout);
        $messages = [];
        foreach ($reply->data ?? [] as $name => $row) { $messages[] = $name . ': ' . $row['message']; }
        return new CommandResult($reply->isSuccess() ? 0 : 1,
            $messages ? implode(PHP_EOL, $messages) : $reply->message, $reply->data);
    }

    protected function selectTasks(array $choices, string $verb): array
    {
        $items = array_map(static fn (array $row) => new Choice($row['taskName'],
            Utility::formatCrontabLabel($row), $row, Utility::formatCrontabDetails($row)), $choices);
        return $this->console->select("Select crontab tasks to {$verb}:", $items, multiple: true)->values();
    }
}
