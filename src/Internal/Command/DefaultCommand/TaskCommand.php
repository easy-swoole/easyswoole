<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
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
use EasySwoole\EasySwoole\Internal\Deadline;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/** Task 组命令，状态展示和滚动重启均在本组内完成。 */
class TaskCommand implements CommandInterface
{
    private const EPERM = 1;
    private const ESRCH = 3;

    private ?Input $runtimeInput = null;

    public function __construct(private ?BridgeClient $runtime = null) {}

    public static function createDefinition(): CommandDefinition
    {
        $definition = CommandDefinition::create('task')->description('EasySwoole Task worker manager')->metadata('runtime', false);
        $definition->action(
            ActionDefinition::create('show')
                ->description('show custom Task worker status')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', true)
        );
        $definition->action(
            ActionDefinition::create('reload')->description('reload EasySwoole custom Task workers')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::flag('force', 'use SIGKILL; default SIGTERM'))
                ->option(Option::flag('rolling', 'restart one Task worker at a time'))
                ->option(Option::number('timeout', 'per-worker restart timeout in seconds; requires --rolling', default: 30)
                    ->validate(static fn ($value) => $value > 0 ? true : 'timeout must be positive'))
                ->validateInput(static fn (Input $input) => !$input->optionProvided('timeout') || $input->option('rolling')
                    ? true : '--timeout requires --rolling')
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
            'reload' => $this->reload($input, $console, $runtime),
        };
    }

    private function show(BridgeClient $runtime): CommandResult
    {
        $result = new CommandResult();
        $reply = $runtime->call('taskStatus');
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message ?? 'cannot query Task status');
        }
        $rows = $reply->data;
        if (!is_array($rows)) {
            throw new UnexpectedValueException('invalid Task status');
        }
        foreach ($rows as $row) {
            foreach (['pid', 'accepting', 'running', 'success', 'fail'] as $field) {
                if (!is_array($row) || !isset($row[$field]) || !is_int($row[$field]) || $row[$field] < 0) {
                    throw new UnexpectedValueException('invalid Task status');
                }
            }
            if ($row['pid'] === 0 || !in_array($row['accepting'], [0, 1], true)) {
                throw new UnexpectedValueException('invalid Task status');
            }
        }
        $result->data = $rows;
        $lines = ['Task workers (total: ' . count($rows) . ')'];
        if (!$rows) {
            $lines[] = '  No Task workers available.';
        }
        foreach ($rows as $index => $row) {
            $state = empty($row['accepting']) ? 'draining' : 'accepting';
            $lines[] = '';
            $lines[] = "[{$index}] PID {$row['pid']}   State {$state}";
            $lines[] = "    Running {$row['running']}   Success {$row['success']}   Fail {$row['fail']}";
            $lines[] = '    processUpTime ' . Utility::formatTime($row['startUpTime'] ?? null);
        }
        $result->message = implode(PHP_EOL, $lines);
        return $result;
    }

    private function reload(Input $input, Console $console, BridgeClient $runtime): CommandResult
    {
        $signal = $input->option('force') ? SIGKILL : SIGTERM;
        if (!$input->option('rolling')) {
            $reply = $runtime->call('taskReload', ['signal' => $signal]);
            return new CommandResult($reply->isSuccess() ? 0 : 1, $reply->message, $reply->data);
        }
        $completed = [];
        try {
            $initial = $runtime->call('taskStatus');
            if (!$initial->isSuccess()) {
                throw new RuntimeException($initial->message);
            }
            $workers = $initial->data;
            if ($workers === []) {
                throw new RuntimeException('No Task workers available for rolling reload');
            }
            ksort($workers, SORT_NUMERIC);
            foreach ($workers as $index => $worker) {
                // 每个 Worker 的发送、查询和等待共用一个预算。
                $deadline = Deadline::after($input->option('timeout'));
                $reply = $runtime->call('taskReload', [
                    'rolling' => true, 'index' => $index,
                    'pid' => $worker['pid'], 'generation' => $worker['generation'], 'signal' => $signal,
                ], $deadline->remaining(), expectedRunId: $initial->runId);
                if (!$reply->isSuccess()) {
                    throw new RuntimeException($reply->message);
                }
                $console->line("Task Worker {$index}: waiting for PID {$worker['pid']} to restart");
                while (true) {
                    $status = $runtime->call('taskStatus', [], $deadline->remaining(), expectedRunId: $initial->runId);
                    if (!$status->isSuccess()) {
                        throw new RuntimeException($status->message);
                    }
                    $replacement = $status->data[$index] ?? null;
                    $deadline->remaining();
                    if ($replacement && $replacement['generation'] > $worker['generation']
                        && $replacement['pid'] !== $worker['pid'] && $replacement['accepting'] && !$this->pidExists($worker['pid'])) {
                        $completed[$index] = ['oldPid' => $worker['pid'], 'pid' => $replacement['pid'], 'signal' => $signal];
                        $console->line("Task Worker {$index}: PID {$replacement['pid']} ready");
                        break;
                    }
                    usleep((int) (min(.1, $deadline->remaining()) * 1e6));
                }
            }
            return CommandResult::success('Task rolling reload completed', $completed);
        } catch (Throwable $error) {
            if ($error instanceof InterruptedException) {
                throw $error;
            }
            return CommandResult::failure($error->getMessage(), data: $completed);
        }
    }

    protected function pidExists(int $pid): bool
    {
        if (posix_kill($pid, 0)) {
            return true;
        }
        // 读取 POSIX 保存的错误，避免 PHP 错误处理器中的系统调用覆盖 errno。
        $error = posix_get_last_error();
        return match ($error) {
            self::ESRCH => false,
            self::EPERM => true,
            default => throw new RuntimeException("cannot check task PID {$pid}: " . posix_strerror($error)),
        };
    }
}
