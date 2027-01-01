<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Text;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\ProcessControlService;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use UnexpectedValueException;

/** 三组命令共用快照筛选与逐项信号结果，实际发信号不再依赖 Bridge。 */
trait ControlsProcesses
{
    public function __construct(
        private ?BridgeClient $runtime = null,
        private ProcessControlService $processes = new ProcessControlService(),
    ) {}

    private function reloadComponent(BridgeClient $runtime, string $component, int $signal): CommandResult
    {
        $snapshot = $runtime->call('processInfo');
        if (!$snapshot->isSuccess()) {
            return CommandResult::failure($snapshot->message);
        }
        if (!is_array($snapshot->data)) {
            throw new UnexpectedValueException('invalid process list returned by Bridge');
        }
        $targets = array_filter($snapshot->data, static fn (array $row) => ($row['component'] ?? null) === $component);
        return $targets
            ? $this->terminateProcesses($targets, $signal)
            : CommandResult::failure("No {$component} processes found", data: []);
    }

    private function terminateProcesses(array $targets, int $signal): CommandResult
    {
        $results = $this->processes->terminate($targets, $signal);
        $messages = [];
        $failed = false;
        foreach ($results as $row) {
            $failed = $failed || $row['code'] !== 'ok';
            $name = $row['processName'] ?? $row['processId'] ?? $row['pid'];
            $messages[] = Text::clean($name . ': ' . $row['message'], colors: false);
        }
        return new CommandResult($failed ? 1 : 0, implode(PHP_EOL, $messages), $results);
    }
}
