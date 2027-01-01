<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\View\TableView;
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

/** 展示 Task 组件状态，按进程登记快照批量重载 Worker。 */
class TaskCommand implements CommandInterface
{
    use ControlsProcesses;

    public function definition(): CommandDefinition
    {
        $definition = CommandDefinition::create('task')->description('EasySwoole Task worker manager');
        $definition->action(
            ActionDefinition::create('show')
                ->description('show custom Task worker status')
                ->option(Option::string('mode', 'run mode, such as --mode=dev'))
                ->option(Option::number('watch', 'refresh interval in seconds', implicit: 2)->validate(static fn($v) => $v === null || $v > 0 ? true : 'watch must be positive'))
                ->metadata('watch', self::watchTable(...))
        );
        $definition->action(
            ActionDefinition::create('reload')->description('signal all registered Task workers without waiting for restart')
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
            'reload' => $this->reloadComponent($runtime, 'task', $input->option('force') ? SIGKILL : SIGTERM),
        };
    }

    private function show(BridgeClient $runtime, bool $watch): CommandResult
    {
        $reply = $runtime->call('taskStatus');
        if (!$reply->isSuccess()) {
            return CommandResult::failure($reply->message ?? 'cannot query Task status');
        }
        $rows = $reply->data;
        if (!is_array($rows)) {
            throw new UnexpectedValueException('invalid Task status');
        }
        if ($watch && $rows) {
            return CommandResult::success(data: $rows);
        }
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
        return CommandResult::success(implode(PHP_EOL, $lines), $rows);
    }

    private static function watchTable(array $workers): TableView
    {
        $rows = [];
        foreach ($workers as $index => $worker) {
            $rows[] = [
                $worker['pid'], $index, empty($worker['accepting']) ? 'draining' : 'accepting',
                $worker['running'], $worker['success'], $worker['fail'], Utility::formatTime($worker['startUpTime'] ?? null),
            ];
        }
        return new TableView(['PID', 'Worker', 'State', 'Running', 'Success', 'Fail', 'Started'], $rows);
    }
}
