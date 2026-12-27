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
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use UnexpectedValueException;

/** 进程组命令负责展示与目标选择，运行侧核对身份并发送信号。 */
class ProcessCommand implements CommandInterface
{
    private ?Input $runtimeInput = null;

    public function __construct(private ?BridgeClient $runtime = null) {}

    public static function createDefinition(): CommandDefinition
    {
        $definition = CommandDefinition::create('process')->description('EasySwoole process manager')->metadata('runtime', false);
        $definition->action(
            ActionDefinition::create('show')
                ->description('show EasySwoole process list')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', true)
        );
        $definition->action(
            ActionDefinition::create('kill')
                ->description('kill EasySwoole process')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::integer('pid', 'kill specified pid')->validate(static fn($v) => $v === null || $v > 0 ? true : 'pid must be a positive integer'))
                ->option(Option::string('group', 'match process group')->validate(static fn($v) => $v === null || trim($v) !== '' ? true : 'group cannot be empty'))
                ->option(Option::string('name', 'match process name')->validate(static fn($v) => $v === null || trim($v) !== '' ? true : 'name cannot be empty'))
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
            'kill' => $this->kill($input, $console, $runtime),
        };
    }

    private function processList(BridgeClient $runtime): BridgeReply
    {
        $reply = $runtime->call('processInfo');
        if (!$reply->isSuccess()) {
            return $reply;
        }
        if (!is_array($reply->data)) {
            throw new UnexpectedValueException('invalid process list returned by Bridge');
        }
        foreach ($reply->data as $row) {
            if (!is_array($row) || !is_string($row['processId'] ?? null)
                || !is_int($row['pid'] ?? null) || $row['pid'] <= 0 || !is_int($row['generation'] ?? null)
                || !is_string($row['processName'] ?? null) || !is_string($row['processGroup'] ?? null)) {
                throw new UnexpectedValueException('invalid process list returned by Bridge');
            }
        }
        return $reply;
    }

    private function show(BridgeClient $runtime): CommandResult
    {
        $reply = $this->processList($runtime);
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message);
        }
        return CommandResult::success($this->formatProcessList($reply->data), $reply->data);
    }

    private function kill(Input $input, Console $console, BridgeClient $runtime): CommandResult
    {
        $snapshot = $this->processList($runtime);
        if (!$snapshot->isSuccess()) {
            return CommandResult::failure($snapshot->message);
        }
        $rows = $snapshot->data;
        $pid = $input->option('pid');
        $group = $input->option('group');
        $name = $input->option('name');
        $force = $input->option('force');
        if ($pid !== null || $group !== null || $name !== null) {
            // 筛选条件保留既有的 OR 语义。
            $selected = array_values(array_filter($rows, static fn (array $row) =>
                ($pid !== null && $row['pid'] === $pid) || ($group !== null && $row['processGroup'] === $group)
                || ($name !== null && $row['processName'] === $name)));
        } else {
            if (!$rows) {
                return CommandResult::success('no processes available', []);
            }
            if (!$console->interactive()) {
                return CommandResult::failure('interactive selection requires a terminal; pass --pid, --group or --name');
            }
            $selected = $this->selectProcesses($console, array_values($rows));
            if (!$selected) {
                return CommandResult::success('process selection cancelled', []);
            }
            $targets = implode(', ', array_map($this->processLabel(...), $selected));
            if (!$console->confirm('Send ' . ($force ? 'SIGKILL' : 'SIGTERM') . " to {$targets}?")) {
                return CommandResult::success('process selection cancelled', []);
            }
        }
        if (!$selected) {
            return CommandResult::success('No processes matched the specified filters.', []);
        }
        $reply = $runtime->call('processTerminate', ['targets' => array_map(static fn (array $row) => array_intersect_key($row, array_flip(['processId', 'generation', 'pid'])), $selected),
            'signal' => $force ? SIGKILL : SIGTERM], expectedRunId: $snapshot->runId);
        $messages = [];
        foreach ($reply->data ?? [] as $row) {
            $messages[] = ($row['processName'] ?? $row['target']['processId'] ?? '?') . ': ' . $row['message'];
        }
        return new CommandResult($reply->isSuccess() ? 0 : 1, $messages ? implode(PHP_EOL, $messages) : $reply->message, $reply->data);
    }

    private function selectProcesses(Console $console, array $choices): array
    {
        return $console->select('Select processes to terminate:', array_map(
            fn (array $row) => new Choice($row['processId'], $this->processLabel($row), $row, $this->processDetails($row)),
            $choices), multiple: true)->values();
    }

    private function formatProcessList(array $rows): string
    {
        if (!$rows) {
            return 'No processes registered.';
        }
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['processGroup']][] = $row;
        }
        $lines = ['Processes (total: ' . count($rows) . ')'];
        foreach ($groups as $group => $members) {
            $lines[] = "\n" . preg_replace('/[\x00-\x1f\x7f]/', '?', $group) . ' (' . count($members) . ')';
            foreach ($members as $row) {
                $lines[] = '  ' . $this->processLabel($row);
                $lines[] = '    ' . $this->processDetails($row);
                $lines[] = '    Heartbeat ' . Utility::formatMilliseconds($row['lastHeartbeatAt'] ?? null)
                    . '   Delay ' . ($row['lastHeartbeatDelayMs'] ?? '-') . 'ms'
                    . '   Max delay ' . ($row['maxHeartbeatDelayMs'] ?? '-') . 'ms'
                    . '   Reporter ' . (isset($row['shutdownAt']) ? 'stopped' : 'active');
            }
        }
        return implode(PHP_EOL, $lines);
    }

    private function processLabel(array $row): string
    {
        $name = preg_replace('/[\x00-\x1f\x7f]/', '?', $row['processName'] ?? '?');
        return $name . '  PID ' . ($row['pid'] ?? '-') . '  Generation ' . ($row['generation'] ?? '-');
    }

    private function processDetails(array $row): string
    {
        return 'Memory ' . Utility::formatMemory($row['memoryUsage'] ?? null)
            . '   Peak ' . Utility::formatMemory($row['memoryPeakUsage'] ?? null)
            . '   processUpTime ' . Utility::formatMilliseconds($row['registeredAt'] ?? null);
    }
}
