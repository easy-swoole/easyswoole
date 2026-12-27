<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Selection\Choice;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use UnexpectedValueException;

/** 定时任务组命令，暂停、恢复和立即执行共用目标选择流程。 */
class CrontabCommand implements CommandInterface
{
    private ?Input $runtimeInput = null;

    public function __construct(private ?BridgeClient $runtime = null) {}

    public static function createDefinition(): CommandDefinition
    {
        $definition = CommandDefinition::create('crontab')->description('EasySwoole crontab manager')->metadata('runtime', false);
        $definition->action(
            ActionDefinition::create('show')
                ->description('show crontab task info')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', true)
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

    public function definition(): CommandDefinition
    {
        return self::createDefinition();
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        // 同一次 watch 复用定位结果；下一次分发（包括相同模式）重新读取配置。
        if ($this->runtime === null || ($this->runtimeInput !== null && $this->runtimeInput !== $input)) {
            $this->runtime = Bridge::getInstance()->client($input->option('mode') ?? 'dev');
            $this->runtimeInput = $input;
        }
        $runtime = $this->runtime;
        return match ($input->action()) {
            'show' => $this->show($runtime),
            'stop', 'resume', 'runJobNow' => $this->task($input, $console, $runtime),
            'stopAll', 'resumeAll' => $this->allTasks($input, $runtime),
            'setCrontabRule' => $this->setCrontabRule($input, $runtime),
            'reload' => $this->reload($input, $runtime),
        };
    }

    private function show(BridgeClient $runtime): CommandResult
    {
        $reply = $runtime->call('crontabInfo');
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message);
        }
        if (!is_array($reply->data)) {
            throw new UnexpectedValueException('invalid crontab task list returned by Bridge');
        }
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

    private function task(Input $input, Console $console, BridgeClient $runtime): CommandResult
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
            $reply = $runtime->call($bridgeAction, ['taskName' => $taskName], $timeout);
            return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, [
                $taskName => ['code' => $reply->code, 'message' => $reply->message],
            ]);
        }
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
        $choices = [];
        foreach ($snapshot->data as $name => $task) {
            $task['taskName'] = (string) $name;
            $choices[] = $task;
        }
        $verb = $action === 'runJobNow' ? 'run now' : $action;
        $selected = $this->selectTasks($console, $choices, $verb);
        if (!$selected) {
            return CommandResult::success('task selection cancelled', []);
        }
        $names = implode(', ', array_map(Utility::formatCrontabLabel(...), $selected));
        if (!$console->confirm(ucfirst($verb) . " tasks: {$names}?")) {
            return CommandResult::success('task selection cancelled', []);
        }
        $expected = [];
        foreach ($selected as $task) {
            $expected[$task['taskName']] = ['taskRule' => $task['taskRule'], 'isStop' => $task['isStop']];
        }
        $reply = $runtime->call($bridgeAction, [
            'taskNames' => array_column($selected, 'taskName'),
            'expected' => $expected,
        ], $action === 'runJobNow' ? $timeout * count($selected) : $timeout, expectedRunId: $snapshot->runId);
        $messages = [];
        foreach ($reply->data ?? [] as $name => $row) {
            $messages[] = $name . ': ' . $row['message'];
        }
        return new CommandResult($reply->isSuccess() ? 0 : 1,
            $messages ? implode(PHP_EOL, $messages) : $reply->message, $reply->data);
    }

    private function selectTasks(Console $console, array $choices, string $verb): array
    {
        $items = array_map(static fn (array $row) => new Choice($row['taskName'],
            Utility::formatCrontabLabel($row), $row, Utility::formatCrontabDetails($row)), $choices);
        return $console->select("Select crontab tasks to {$verb}:", $items, multiple: true)->values();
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
        return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->isSuccess() ? $reply->message : null);
    }

    private function reload(Input $input, BridgeClient $runtime): CommandResult
    {
        $reply = $runtime->call('crontabReload', ['signal' => $input->option('force') ? SIGKILL : SIGTERM]);
        return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->data);
    }
}
