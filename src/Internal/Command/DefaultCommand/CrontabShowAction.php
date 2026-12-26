<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use UnexpectedValueException;

class CrontabShowAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('show')
            ->description('show crontab task info')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'))
            ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
            ->metadata('watch', true);
    }
    protected function handle(Input $input): CommandResult
    {
        $reply = $this->runtime->call('crontabInfo');
        if (!$reply->isSuccess()) { return CommandResult::failure($reply->message); }
        if (!is_array($reply->data)) { throw new UnexpectedValueException('invalid crontab task list returned by Bridge'); }
        return CommandResult::success($this->formatTaskList($reply->data), $reply->data);
    }

    private function formatTaskList(array $tasks): string
    {
        if (!$tasks) {
            return 'No crontab tasks registered.';
        }
        $stopped = count(array_filter($tasks, static fn(array $task) => !empty($task['isStop'])));
        $running = count($tasks) - $stopped;
        $lines = ['Crontab tasks (total: ' . count($tasks) . ", running: {$running}, stopped: {$stopped})"];
        $index = 0;
        foreach ($tasks as $name => $task) {
            $task['taskName'] = (string) $name;
            $lines[] = '';
            $lines[] = '[' . ++$index . '] ' . Utility::formatCrontabLabel($task);
            $lines[] = '    ' . Utility::formatCrontabDetails($task);
            $runs = $task['taskRunTimes'] ?? 0;
            $lastRun = Utility::formatTime($task['taskLastRunTime'] ?? null);
            $lines[] = "    Runs {$runs}   Last run {$lastRun}";
            $error = $task['lastError'] ?? '';
            $errorTime = Utility::formatTime($task['lastErrorTime'] ?? null);
            if ($error !== '' || $errorTime !== '-') {
                $error = preg_replace('/[\x00-\x1f\x7f]/', '?', $error);
                $lines[] = '    Last error ' . ($error === '' ? '-' : $error);
                $lines[] = '    Last error time ' . $errorTime;
            }
        }
        return implode(PHP_EOL, $lines);
    }
}
