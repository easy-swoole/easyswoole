<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Selection\Choice;
use EasySwoole\Command\Result\CommandResult;
use UnexpectedValueException;

/** CLI 只选择与展示，信号由运行侧核对身份后发送。 */
class ProcessControlService
{
    protected Console $console;
    private ?string $runId = null;
    public function __construct(private readonly RuntimeClient $runtime) {}
    protected function isInteractive(): bool { return $this->console->interactive(); }
    protected function readInput(string $prompt): ?string { return $this->console->prompt($prompt); }

    protected function fetchProcessList(CommandResult $result): ?array
    {
        $reply = $this->runtime->call('processInfo');
        if (!$reply->isSuccess()) { $result->exitCode = 1; $result->message = $reply->message; return null; }
        if (!is_array($reply->data)) { throw new UnexpectedValueException('invalid process list returned by Bridge'); }
        foreach ($reply->data as $row) {
            if (!is_array($row) || !is_string($row['processId'] ?? null)
                || !is_int($row['pid'] ?? null) || $row['pid'] <= 0 || !is_int($row['generation'] ?? null)
                || !is_string($row['processName'] ?? null) || !is_string($row['processGroup'] ?? null)) {
                throw new UnexpectedValueException('invalid process list returned by Bridge');
            }
        }
        $this->runId = $reply->runId;
        return $reply->data;
    }

    protected function selectProcesses(array $choices): array
    {
        return $this->console->select('Select processes to terminate:', array_map(
            fn (array $row) => new Choice($row['processId'], $this->processLabel($row), $row, $this->processDetails($row)),
            $choices), multiple: true)->values();
    }

    protected function formatProcessList(array $rows): string
    {
        if (!$rows) { return 'No processes registered.'; }
        $groups = [];
        foreach ($rows as $row) { $groups[$row['processGroup']][] = $row; }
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

    public function listing(): CommandResult
    {
        $result = new CommandResult();
        $rows = $this->fetchProcessList($result);
        if ($rows !== null) { $result->data = $rows; $result->message = $this->formatProcessList($rows); }
        return $result;
    }

    public function terminate(Console $console, ?int $pid = null, ?string $group = null, ?string $name = null, bool $force = false): CommandResult
    {
        $this->console = $console;
        $result = new CommandResult();
        $rows = $this->fetchProcessList($result);
        if ($rows === null) { return $result; }
        if ($pid !== null || $group !== null || $name !== null) {
            // 筛选条件保留既有的 OR 语义。
            $selected = array_values(array_filter($rows, static fn (array $row) =>
                ($pid !== null && $row['pid'] === $pid) || ($group !== null && $row['processGroup'] === $group)
                || ($name !== null && $row['processName'] === $name)));
        } else {
            if (!$rows) { return CommandResult::success('no processes available', []); }
            if (!$this->isInteractive()) {
                return CommandResult::failure('interactive selection requires a terminal; pass --pid, --group or --name');
            }
            $selected = $this->selectProcesses(array_values($rows));
            if (!$selected) { return CommandResult::success('process selection cancelled', []); }
            $targets = implode(', ', array_map($this->processLabel(...), $selected));
            $answer = $this->readInput('Send ' . ($force ? 'SIGKILL' : 'SIGTERM') . " to {$targets}? [y/N]: ");
            if (!in_array(strtolower(trim($answer ?? '')), ['y', 'yes'], true)) {
                return CommandResult::success('process selection cancelled', []);
            }
        }
        if (!$selected) { return CommandResult::success('No processes matched the specified filters.', []); }
        $reply = $this->runtime->call('processTerminate', ['runId' => $this->runId,
            'targets' => array_map(static fn (array $row) => array_intersect_key($row, array_flip(['processId', 'generation', 'pid'])), $selected),
            'signal' => $force ? SIGKILL : SIGTERM]);
        $messages = [];
        foreach ($reply->data ?? [] as $row) {
            $messages[] = ($row['processName'] ?? $row['target']['processId'] ?? '?') . ': ' . $row['message'];
        }
        return new CommandResult($reply->isSuccess() ? 0 : 1, $messages ? implode(PHP_EOL, $messages) : $reply->message, $reply->data);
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
