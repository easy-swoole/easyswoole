<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Selection\Choice;
use EasySwoole\Command\Console\Text;
use EasySwoole\Command\Console\View\TableView;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Exception\InterruptedException;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use JsonException;
use RuntimeException;
use UnexpectedValueException;

/** 定时任务组命令，暂停、恢复和立即执行共用目标选择流程。 */
class CrontabCommand implements CommandInterface
{
    use ControlsProcesses;

    public function definition(): CommandDefinition
    {
        $definition = CommandDefinition::create('crontab')->description('EasySwoole crontab manager');
        $definition->action(
            ActionDefinition::create('show')
                ->description('show crontab task info')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', self::watchTable(...))
        );
        $definition->action(
            ActionDefinition::create('stop')
                ->description('stop crontab tasks')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::string('taskName', 'task name; omit to select interactively')->validate(
                    static fn ($v) => $v === null || trim($v) !== '' ? true : 'taskName cannot be empty'))
        );
        $definition->action(
            ActionDefinition::create('stopAll')
                ->description('stop all crontab task')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
        );
        $definition->action(
            ActionDefinition::create('resume')
                ->description('resume crontab tasks')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::string('taskName', 'task name; omit to select interactively')->validate(
                    static fn ($v) => $v === null || trim($v) !== '' ? true : 'taskName cannot be empty'))
        );
        $definition->action(
            ActionDefinition::create('resumeAll')
                ->description('resume all crontab task')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
        );
        $definition->action(
            ActionDefinition::create('runJobNow')
                ->description('runJobNow crontab tasks')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::string('taskName', 'task name; omit to select interactively')->validate(
                    static fn ($v) => $v === null || trim($v) !== '' ? true : 'taskName cannot be empty'))
        );
        $definition->action(
            ActionDefinition::create('setCrontabRule')
                ->description('update an crontab task time rule')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::string('taskName', 'crontab task name', required: true)->validate(static fn($v) => trim($v) !== '' ? true : 'taskName must be set'))
                ->option(Option::string('taskRule', 'crontab time rule', required: true)->validate(static fn($v) => trim($v) !== '' ? true : 'taskRule must be set'))
        );
        $definition->action(
            ActionDefinition::create('reload')->description('reload crontab processes; default SIGTERM')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('force', 'use SIGKILL; default SIGTERM'))
        );
        return $definition;
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        $runtime = $this->runtime ?? Bridge::getInstance()->client();
        return match ($input->action()) {
            'show' => $this->show($runtime, $input->provided('watch')),
            'stop', 'resume', 'runJobNow' => $this->task($input, $console, $runtime),
            'stopAll', 'resumeAll' => $this->allTasks($input, $runtime),
            'setCrontabRule' => $this->setCrontabRule($input, $runtime),
            'reload' => $this->reloadComponent($runtime, 'crontab', $input->option('force') ? SIGKILL : SIGTERM),
        };
    }

    private function show(BridgeClient $runtime, bool $watch): CommandResult
    {
        $reply = $runtime->call('crontabInfo');
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message);
        }
        if (!is_array($reply->data)) {
            throw new UnexpectedValueException('invalid crontab task list returned by Bridge');
        }
        if ($watch && $reply->data) {
            return CommandResult::success(data: $reply->data);
        }
        return CommandResult::success($this->formatTaskList($reply->data), $reply->data);
    }

    private static function watchTable(array $tasks): TableView
    {
        $rows = [];
        foreach ($tasks as $name => $task) {
            $rows[] = [
                Text::clean((string) $name, colors: false),
                empty($task['isStop']) ? 'running' : 'stopped', $task['taskRunTimes'] ?? 0,
                Utility::formatTime($task['taskLastRunTime'] ?? null), Utility::formatTime($task['taskNextRunTime'] ?? null),
            ];
        }
        return new TableView(['Name', 'State', 'Runs', 'Last run', 'Next run'], $rows);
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
            $lines[] = '';
            $lines[] = '[' . ++$index . '] ' . Text::clean((string) $name, colors: false);
            $lines[] = '    ' . $this->taskDetails($task);
            $runs = $task['taskRunTimes'] ?? 0;
            $lastRun = Utility::formatTime($task['taskLastRunTime'] ?? null);
            $lines[] = "    Runs {$runs}   Last run {$lastRun}";
            $error = $task['lastError'] ?? '';
            $errorTime = Utility::formatTime($task['lastErrorTime'] ?? null);
            if ($error !== '' || $errorTime !== '-') {
                $error = Text::clean($error, colors: false);
                $lines[] = '    Last error ' . ($error === '' ? '-' : $error);
                $lines[] = '    Last error time ' . $errorTime;
            }
        }
        return implode(PHP_EOL, $lines);
    }

    private function taskDetails(array $task): string
    {
        $rule = Text::clean($task['taskRule'] ?? '-', colors: false);
        $state = empty($task['isStop']) ? 'running' : 'stopped';
        return "Rule {$rule}   State {$state}   Next " . Utility::formatTime($task['taskNextRunTime'] ?? null);
    }

    private function task(Input $input, Console $console, BridgeClient $runtime): CommandResult
    {
        $action = $input->action();
        $bridgeAction = match ($action) {
            'stop' => 'stopCrontabRule',
            'resume' => 'resumeCrontabRule',
            'runJobNow' => 'runCrontabJobNow',
        };
        $taskName = $input->option('taskName');
        $runId = null;
        if ($taskName !== null) {
            $targets = [$taskName];
        } else {
            if (!$console->interactive()) {
                return CommandResult::failure('interactive selection requires a terminal; pass --taskName');
            }
            $snapshot = $runtime->call('crontabInfo');
            if (!$snapshot->isSuccess()) {
                return CommandResult::failure($snapshot->message);
            }
            if (!is_array($snapshot->data)) {
                throw new UnexpectedValueException('invalid crontab task list returned by Bridge');
            }
            if (!$snapshot->data) {
                return CommandResult::success('no crontab tasks available', []);
            }
            $verb = $action === 'runJobNow' ? 'run now' : $action;
            $targets = $this->selectTasks($console, $snapshot->data, $verb);
            if (!$targets) {
                return CommandResult::success('task selection cancelled', []);
            }
            $runId = $snapshot->runId;
            // 用户确认后统一刷新一次，后续单项操作仍限定在原实例。
            $fresh = $runtime->call('crontabInfo', expectedRunId: $runId);
            if (!$fresh->isSuccess()) {
                return CommandResult::failure($fresh->message);
            }
            if (!is_array($fresh->data)) {
                throw new UnexpectedValueException('invalid crontab task list returned by Bridge');
            }
        }

        $timeout = $action === 'runJobNow' ? 7.0 : 3.0;
        $results = [];
        foreach ($targets as $name) {
            if ($taskName === null) {
                $before = $snapshot->data[$name];
                $current = $fresh->data[$name] ?? null;
                if (!$current || $current['taskRule'] !== $before['taskRule'] || $current['isStop'] !== $before['isStop']) {
                    $results[$name] = ['code' => 'error', 'message' => 'selected task has changed'];
                    continue;
                }
            }

            try {
                $reply = $runtime->call($bridgeAction, ['taskName' => $name], $timeout, expectedRunId: $runId);
            } catch (InterruptedException $error) {
                throw $error;
            } catch (RuntimeException|JsonException $error) {
                // 通讯异常时无法确认当前操作，保留已收到的结果，不重发或继续提交。
                $results[$name] = ['code' => 'unknown', 'message' => $error->getMessage()];
                break;
            }
            $results[$name] = ['code' => $reply->code, 'message' => $reply->message];
            if ($runId !== null && $reply->runId !== null && $runId !== $reply->runId) {
                break;
            }
        }

        $messages = [];
        $failed = false;
        foreach ($results as $name => $row) {
            $failed = $failed || $row['code'] !== 'ok';
            $message = $taskName === null ? $name . ': ' . $row['message'] : $row['message'];
            $messages[] = Text::clean($message, colors: false);
        }
        return new CommandResult($failed ? 1 : 0, implode(PHP_EOL, $messages), $results);
    }

    private function selectTasks(Console $console, array $tasks, string $verb): array
    {
        $items = [];
        foreach ($tasks as $name => $task) {
            $name = (string) $name;
            $items[] = new Choice(
                id: $name,
                label: Text::clean($name, colors: false),
                value: $name,
                description: $this->taskDetails($task)
            );
        }
        $selection = $console->select("Select crontab tasks to {$verb}:", $items, multiple: true);
        if (!$selection->choices) {
            return [];
        }
        $names = implode(', ', array_column($selection->choices, 'label'));
        return $console->confirm(ucfirst($verb) . " tasks: {$names}?") ? $selection->values() : [];
    }

    private function allTasks(Input $input, BridgeClient $runtime): CommandResult
    {
        $action = $input->action() === 'stopAll' ? 'stopAllCrontabRule' : 'resumeAllCrontabRule';
        $reply = $runtime->call($action);
        return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->isSuccess() ? $reply->message : null);
    }

    private function setCrontabRule(Input $input, BridgeClient $runtime): CommandResult
    {
        $reply = $runtime->call('setCrontabRule', ['taskName' => $input->option('taskName'), 'taskRule' => $input->option('taskRule')]);
        $message = $reply->message === null ? null : Text::clean($reply->message, colors: false);
        return new CommandResult($reply->isSuccess() ? 0 : 1, $message, $reply->isSuccess() ? $reply->message : null);
    }
}
