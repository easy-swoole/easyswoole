<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\{ActionDefinition, Option};
use EasySwoole\Command\Exception\InterruptedException;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;
use RuntimeException;
use Swoole\Process;
use Throwable;

class TaskReloadAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('reload')->description('reload EasySwoole custom Task workers')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'))
            ->option(Option::flag('force', 'use SIGKILL; default SIGTERM'))
            ->option(Option::flag('rolling', 'restart one Task worker at a time'))
            ->option(Option::number('timeout', 'per-worker restart timeout in seconds; requires --rolling', default: 30)
                ->validate(static fn ($value) => $value > 0 ? true : 'timeout must be positive'))
            ->validateInput(static fn (Input $input) => !$input->optionProvided('timeout') || $input->option('rolling')
                ? true : '--timeout requires --rolling');
    }

    protected function handle(Input $input): CommandResult
    {
        $signal = $input->option('force') ? SIGKILL : SIGTERM;
        if (!$input->option('rolling')) {
            $reply = $this->runtime->call('taskReload', ['signal' => $signal]);
            return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->data);
        }
        $completed = [];
        try {
            $initial = $this->runtime->call('taskStatus');
            if (!$initial->isSuccess()) { throw new RuntimeException($initial->message); }
            $workers = $initial->data;
            ksort($workers, SORT_NUMERIC);
            foreach ($workers as $index => $worker) {
                // 每个 Worker 的发送、查询和等待共用一个预算。
                $deadline = $this->now() + $input->option('timeout');
                $reply = $this->runtime->call('taskReload', [
                    'runId' => $initial->runId, 'rolling' => true, 'index' => $index,
                    'pid' => $worker['pid'], 'generation' => $worker['generation'], 'signal' => $signal,
                ], max(.001, $deadline - $this->now()));
                if (!$reply->isSuccess()) { throw new RuntimeException($reply->message); }
                $this->console->line("Task Worker {$index}: waiting for PID {$worker['pid']} to restart");
                while (true) {
                    if ($this->now() >= $deadline) { throw new RuntimeException("timeout waiting for Task Worker {$index} to drain and restart"); }
                    $status = $this->runtime->call('taskStatus', ['runId' => $initial->runId], $deadline - $this->now());
                    if (!$status->isSuccess()) { throw new RuntimeException($status->message); }
                    $replacement = $status->data[$index] ?? null;
                    if ($this->now() < $deadline && $replacement && $replacement['generation'] > $worker['generation']
                        && $replacement['pid'] !== $worker['pid'] && $replacement['accepting'] && !$this->pidExists($worker['pid'])) {
                        $completed[$index] = ['oldPid' => $worker['pid'], 'pid' => $replacement['pid'], 'signal' => $signal];
                        $this->console->line("Task Worker {$index}: PID {$replacement['pid']} ready");
                        break;
                    }
                    usleep((int) (min(.1, max(0, $deadline - $this->now())) * 1e6));
                }
            }
            return CommandResult::success('Task rolling reload completed', $completed);
        } catch (Throwable $error) {
            if ($error instanceof InterruptedException) { throw $error; }
            return CommandResult::failure($error->getMessage(), data: $completed);
        }
    }

    protected function now(): float { return hrtime(true) / 1e9; }
    protected function pidExists(int $pid): bool { return Process::kill($pid, 0); }
}
