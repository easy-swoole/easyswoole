<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\CrontabCommand;
use EasySwoole\EasySwoole\Test\Support\ProcessControlStub;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use RuntimeException;
use EasySwoole\EasySwoole\Test\Support\TestConsole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CrontabCommandTest extends TestCase
{
    public function testShowCleansTaskNameRuleAndErrorOnlyForDisplay(): void
    {
        $tasks = ["\e[32m订单\e[0m" => ['taskRule' => "\e[2K* * * * *", 'lastError' => "\e[31m连接失败\e[0m\n超时"]];
        $app = new Application();
        $app->addCommand(new CrontabCommand(new RuntimeStub([BridgeReply::success($tasks)])));
        $result = $app->dispatch(['crontab', 'show']);

        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString("[1] 订单\n    Rule * * * * *   State running", $result->message);
        self::assertStringContainsString("Last error 连接失败?超时\n", $result->message);
        self::assertSame($tasks, $result->data);
    }

    public function testInteractiveSelectionRefreshesStateAndForwardsEachName(): void
    {
        $name = "\e[32m订单\e[0m\n同步";
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $tasks = [$name => $state + ['taskRunTimes' => 3], '123' => ['taskRule' => '0 * * * *', 'isStop' => 1]];
        $results = [
            $name => ['code' => 'ok', 'message' => "\e[32mupdated\e[0m\nok"],
            '123' => ['code' => 'ok', 'message' => 'done'],
        ];
        $runtime = new RuntimeStub([new BridgeReply(data: $tasks, runId: 'selected-run'),
            BridgeReply::success($tasks), new BridgeReply(...$results[$name]), new BridgeReply(...$results['123'])]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'ys', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks to stop.*\[1\] 订单\?同步/s');
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'stop'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertSame([
            ['crontabInfo', [], 3.0, null],
            ['crontabInfo', [], 3.0, 'selected-run'],
            ['stopCrontabRule', ['taskName' => $name], 3.0, 'selected-run'],
            ['stopCrontabRule', ['taskName' => '123'], 3.0, 'selected-run'],
        ], $runtime->calls);
        self::assertCount(3, $fixture->prompts);
        self::assertStringContainsString('Stop tasks: 订单?同步, 123?', $fixture->prompts[1]);
        self::assertSame($fixture->prompts[1], $fixture->prompts[2]);
        self::assertSame('订单?同步: updated?ok' . PHP_EOL . '123: done', $result->message);
        self::assertSame($results, $result->data);
    }

    public function testExplicitTaskReceiptsKeepRawNamesAndData(): void
    {
        $name = "\e[32m订单\e[0m\n同步";
        $message = "crontab job [{$name}] updated";
        $data = [$name => ['code' => 'ok', 'message' => $message]];
        $runtime = new RuntimeStub([BridgeReply::success(message: $message), BridgeReply::success(message: $message)]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime));

        $stop = $app->dispatch(['crontab', 'stop', '--taskName=' . $name]);
        $rule = $app->dispatch(['crontab', 'setCrontabRule', '--taskName=' . $name, '--taskRule=* * * * *']);
        self::assertSame($name, $runtime->calls[0][1]['taskName']);
        self::assertSame($name, $runtime->calls[1][1]['taskName']);
        self::assertSame('crontab job [订单?同步] updated', $stop->message);
        self::assertSame($stop->message, $rule->message);
        self::assertSame($data, $stop->data);
        self::assertSame($message, $rule->data);
    }

    public static function taskResults(): iterable
    {
        foreach (['stop', 'resume', 'runJobNow'] as $action) {
            foreach (['ok', 'error', 'unknown'] as $code) {
                yield $action . ' ' . $code => [$action, $code];
            }
        }
    }

    #[DataProvider('taskResults')]
    public function testExplicitAndSelectedSingleTaskReturnTheSameResultStructure(string $action, string $code): void
    {
        $message = 'result: ' . $code;
        $expected = ['one' => ['code' => $code, 'message' => $message]];
        $reply = new BridgeReply($code, $message);
        $directRuntime = new RuntimeStub([$reply]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($directRuntime));
        $direct = $app->dispatch(['crontab', $action, '--taskName=one']);

        $selectedRuntime = new RuntimeStub([
            new BridgeReply(data: ['one' => ['taskRule' => '* * * * *', 'isStop' => 0]], runId: 'selected-run'),
            BridgeReply::success(['one' => ['taskRule' => '* * * * *', 'isStop' => 0]]),
            $reply,
        ]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($selectedRuntime));
        $fixture = (object)['interactive' => true, 'inputs' => ['1', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks/');
        $selected = $app->dispatch(['crontab', $action], new TestConsole($fixture));

        self::assertSame($code === 'ok' ? 0 : 1, $direct->exitCode);
        self::assertSame($direct->exitCode, $selected->exitCode);
        self::assertSame($expected, $direct->data);
        self::assertSame($expected, $selected->data);
        self::assertSame($message, $direct->message);
        self::assertSame('one: ' . $message, $selected->message);
        self::assertCount(1, $directRuntime->calls);
        self::assertCount(3, $selectedRuntime->calls);
        self::assertSame(['taskName' => 'one'], $directRuntime->calls[0][1]);
        self::assertSame(['taskName' => 'one'], $selectedRuntime->calls[2][1]);
        self::assertSame('selected-run', $selectedRuntime->calls[2][3]);
    }

    public static function cancelledConfirmations(): iterable
    {
        yield '默认否' => [['']];
        yield '明确取消' => [['no']];
        yield '输入结束' => [[]];
        yield '非法输入后取消' => [['ys', 'no']];
        yield '非法输入后结束' => [['ys', null]];
    }

    #[DataProvider('cancelledConfirmations')]
    public function testCancelledConfirmationDoesNotSubmitTaskChanges(array $answers): void
    {
        $runtime = new RuntimeStub([
            new BridgeReply(data: ['one' => ['taskRule' => '* * * * *', 'isStop' => 0]], runId: 'selected-run'),
        ]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1', ...$answers], 'prompts' => []];
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime));
        $this->expectOutputRegex('/Select crontab tasks/');
        $result = $app->dispatch(['crontab', 'stop'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertSame('task selection cancelled', $result->message);
        self::assertSame([], $result->data);
        self::assertCount(1, $runtime->calls);
        self::assertCount(1 + max(1, count($answers)), $fixture->prompts);
    }

    public function testRunNowBatchKeepsUnknownResultWithoutRetrying(): void
    {
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $results = [
            'one' => ['code' => 'unknown', 'message' => 'execution result is unknown'],
            'two' => ['code' => 'ok', 'message' => 'done'],
        ];
        $runtime = new RuntimeStub([
            new BridgeReply(data: ['one' => $state, 'two' => $state], runId: 'selected-run'),
            BridgeReply::success(['one' => $state, 'two' => $state]),
            new BridgeReply(...$results['one']),
            new BridgeReply(...$results['two']),
        ]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks to run now/');
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'runJobNow'], new TestConsole($fixture));
        self::assertSame(1, $result->exitCode);
        self::assertCount(4, $runtime->calls);
        self::assertSame([3.0, 3.0, 7.0, 7.0], array_column($runtime->calls, 2));
        self::assertSame('one: execution result is unknown' . PHP_EOL . 'two: done', $result->message);
        self::assertSame($results, $result->data);
    }

    public function testExplicitActionsForwardTheirArgumentsWithoutSelectingTasks(): void
    {
        $argumentsForJob = ['taskName' => 'demo'];
        foreach ([
            ['stop', ['--taskName=demo'], 'stopCrontabRule', $argumentsForJob, 3.0],
            ['resume', ['--taskName=demo'], 'resumeCrontabRule', $argumentsForJob, 3.0],
            ['runJobNow', ['--taskName=demo'], 'runCrontabJobNow', $argumentsForJob, 7.0],
            ['stopAll', [], 'stopAllCrontabRule', [], 3.0],
            ['resumeAll', [], 'resumeAllCrontabRule', [], 3.0],
            ['setCrontabRule', ['--taskName=demo', '--taskRule=*/2 * * * *'],
                'setCrontabRule', ['taskName' => 'demo', 'taskRule' => '*/2 * * * *'], 3.0],
        ] as [$name, $tokens, $bridge, $arguments, $timeout]) {
            $data = $arguments === $argumentsForJob ? ['demo' => ['code' => 'ok', 'message' => 'done']] : null;
            $runtime = new RuntimeStub([BridgeReply::success(message: 'done')]);
            $app = new Application();
            $app->addCommand(new CrontabCommand($runtime));
            $result = $app->dispatch(['crontab', $name, ...$tokens]);
            self::assertSame(0, $result->exitCode, $name);
            self::assertSame([[$bridge, $arguments, $timeout, null]], $runtime->calls);
            self::assertSame($data ?? 'done', $result->data);
        }
    }

    public function testChangedRuleOrStateSkipsOnlyAffectedJobs(): void
    {
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $jobs = ['a' => $state, 'b' => $state, 'c' => $state];
        $fresh = $jobs;
        $fresh['a']['taskRule'] = '0 * * * *';
        $fresh['b']['isStop'] = 1;
        $runtime = new RuntimeStub([
            new BridgeReply(data: $jobs, runId: 'run'),
            BridgeReply::success($fresh),
            BridgeReply::success(message: 'done'),
        ]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2,3', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks/');
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'stop'], new TestConsole($fixture));
        self::assertSame(1, $result->exitCode);
        self::assertSame(['error', 'error', 'ok'], array_column($result->data, 'code'));
        self::assertSame([['stopCrontabRule', ['taskName' => 'c'], 3.0, 'run']], array_slice($runtime->calls, 2));
    }

    public function testDisconnectKeepsCompletedResultsAndStopsSubmitting(): void
    {
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $jobs = ['a' => $state, 'b' => $state, 'c' => $state];
        $runtime = new RuntimeStub([
            new BridgeReply(data: $jobs, runId: 'run'),
            BridgeReply::success($jobs),
            BridgeReply::success(message: 'done'),
            new RuntimeException('connection lost'),
        ]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2,3', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks/');
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'runJobNow'], new TestConsole($fixture));
        self::assertSame(1, $result->exitCode);
        self::assertSame(['a' => ['code' => 'ok', 'message' => 'done'],
            'b' => ['code' => 'unknown', 'message' => 'connection lost']], $result->data);
        self::assertCount(4, $runtime->calls);
    }

    public function testReloadUsesRegisteredComponentInsteadOfMatchingGroupNames(): void
    {
        $runtime = new RuntimeStub([BridgeReply::success([
            ['pid' => 101, 'component' => 'crontab'],
            ['pid' => 102, 'component' => null, 'processGroup' => 'demo.Crontab'],
            ['pid' => 103, 'component' => 'task'],
        ])]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime, $control = new ProcessControlStub()));
        self::assertSame(0, $app->dispatch(['crontab', 'reload', '--force'])->exitCode);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
        self::assertSame([[101, SIGKILL]], $control->signals);
    }
}
