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
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use UnexpectedValueException;

/** CLI 根据进程快照选择目标，交互确认后复核身份并在本机发送信号。 */
class ProcessCommand implements CommandInterface
{
    use ControlsProcesses;

    public function definition(): CommandDefinition
    {
        $definition = CommandDefinition::create('process')->description('EasySwoole process manager');
        $definition->action(
            ActionDefinition::create('show')
                ->description('show EasySwoole process list')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', self::watchTable(...))
        );
        $definition->action(
            ActionDefinition::create('kill')
                ->description('Kill processes matching any specified filter (OR) without confirmation.')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::integer('pid', 'kill specified pid')->validate(static fn($v) => $v === null || $v > 0 ? true : 'pid must be a positive integer'))
                ->option(Option::string('group', 'match process group')->validate(static fn($v) => $v === null || trim($v) !== '' ? true : 'group cannot be empty'))
                ->option(Option::string('name', 'match process name')->validate(static fn($v) => $v === null || trim($v) !== '' ? true : 'name cannot be empty'))
                ->option(Option::flag('force', 'use SIGKILL; default SIGTERM'))
        );
        return $definition;
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        $runtime = $this->runtime ?? Bridge::getInstance()->client();
        $snapshot = $runtime->call('processInfo');
        if (!$snapshot->isSuccess()) {
            return CommandResult::failure($snapshot->message);
        }
        if (!is_array($snapshot->data)) {
            throw new UnexpectedValueException('invalid process list returned by Bridge');
        }

        if ($input->action() === 'kill') {
            return $this->kill($input, $console, $runtime, $snapshot);
        }
        if ($input->provided('watch') && $snapshot->data) {
            return CommandResult::success(data: $snapshot->data);
        }
        return CommandResult::success($this->formatProcessList($snapshot->data), $snapshot->data);
    }

    private function kill(Input $input, Console $console, BridgeClient $runtime, BridgeReply $snapshot): CommandResult
    {
        $rows = $snapshot->data;
        foreach ($rows as $row) {
            if (!is_string($row['processId'] ?? null) || !is_int($row['pid'] ?? null)
                || $row['pid'] <= 0 || !is_int($row['generation'] ?? null)) {
                throw new UnexpectedValueException('invalid process list returned by Bridge');
            }
        }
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
            // 确认期间进程可能已换代。整批核对完成后再发信号，允许选中 Bridge 自身。
            $fresh = $runtime->call('processInfo', expectedRunId: $snapshot->runId);
            if (!$fresh->isSuccess()) {
                return CommandResult::failure($fresh->message);
            }
            if (!is_array($fresh->data)) {
                throw new UnexpectedValueException('invalid process list returned by Bridge');
            }
            $current = array_column($fresh->data, null, 'processId');
            foreach ($selected as $target) {
                $row = $current[$target['processId']] ?? null;
                if (($row['pid'] ?? null) !== $target['pid'] || ($row['generation'] ?? null) !== $target['generation']) {
                    return CommandResult::failure('selected process has exited or changed; run process kill again');
                }
            }
        }
        if (!$selected) {
            return CommandResult::success('No processes matched the specified filters.', []);
        }
        return $this->terminateProcesses($selected, $force ? SIGKILL : SIGTERM);
    }

    private function selectProcesses(Console $console, array $choices): array
    {
        return $console->select('Select processes to terminate:', array_map(
            fn (array $row) => new Choice($row['processId'], $this->processLabel($row), $row, $this->processDetails($row)),
            $choices), multiple: true)->values();
    }

    private static function watchTable(array $processes): TableView
    {
        // 仅在实时视图省略当前服务前缀，窄终端也能区分各个 Worker。
        $prefix = Config::getInstance()->getConf('SERVER_NAME') . '.' . Core::getInstance()->runMode() . '.';
        $now = (int) (microtime(true) * 1000);
        $rows = [];
        foreach ($processes as $process) {
            $name = $process['processName'] ?? '?';
            if (str_starts_with($name, $prefix)) {
                $name = substr($name, strlen($prefix));
            }
            $heartbeatAt = $process['lastHeartbeatAt'] ?? null;
            $rows[] = [
                $process['pid'] ?? '-', Text::clean($name, colors: false),
                isset($process['shutdownAt']) ? 'stopped' : 'active',
                Utility::formatMemory($process['memoryUsage'] ?? null),
                $heartbeatAt > 0 ? max(0, $now - $heartbeatAt) : '-',
                $process['lastHeartbeatDelayMs'] ?? '-', $process['maxHeartbeatDelayMs'] ?? '-',
            ];
        }
        return new TableView(['PID', 'Name', 'Reporter', 'Memory', 'Age(ms)', 'Last(ms)', 'Max(ms)'], $rows);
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
        // 同一帧共用当前时间。进程阻塞期间，最近一次已上报的延迟不会更新。
        $now = (int) (microtime(true) * 1000);
        $lines = ['Processes (total: ' . count($rows) . ')'];
        foreach ($groups as $group => $members) {
            $lines[] = "\n" . Text::clean((string) $group, colors: false) . ' (' . count($members) . ')';
            foreach ($members as $row) {
                $lines[] = '  ' . $this->processLabel($row);
                $lines[] = '    ' . $this->processDetails($row);
                $heartbeatAt = $row['lastHeartbeatAt'] ?? null;
                $age = $heartbeatAt > 0 ? max(0, $now - $heartbeatAt) . 'ms' : '-';
                $lines[] = '    Heartbeat ' . Utility::formatMilliseconds($heartbeatAt)
                    . '   Heartbeat age ' . $age
                    . '   Reporter ' . (isset($row['shutdownAt']) ? 'stopped' : 'active');
                $lastDelay = isset($row['lastHeartbeatDelayMs']) ? $row['lastHeartbeatDelayMs'] . 'ms' : '-';
                $maxDelay = isset($row['maxHeartbeatDelayMs']) ? $row['maxHeartbeatDelayMs'] . 'ms' : '-';
                if (isset($row['maxHeartbeatDelayAt'])) {
                    $maxDelay .= ' at ' . Utility::formatMilliseconds($row['maxHeartbeatDelayAt']);
                }
                $lines[] = "    Last delay {$lastDelay}   Max delay {$maxDelay}";
            }
        }
        return implode(PHP_EOL, $lines);
    }

    private function processLabel(array $row): string
    {
        $name = Text::clean($row['processName'] ?? '?', colors: false);
        return $name . '  PID ' . ($row['pid'] ?? '-') . '  Generation ' . ($row['generation'] ?? '-');
    }

    private function processDetails(array $row): string
    {
        return 'Memory ' . Utility::formatMemory($row['memoryUsage'] ?? null)
            . '   Peak ' . Utility::formatMemory($row['memoryPeakUsage'] ?? null)
            . '   processUpTime ' . Utility::formatMilliseconds($row['registeredAt'] ?? null);
    }
}
