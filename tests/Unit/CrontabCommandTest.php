<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\CrontabCommand;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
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

    public function testInteractiveMultiSelectionRetriesConfirmationAndSubmitsOneBatchWithExpectedState(): void
    {
        $name = "\e[32m订单\e[0m\n同步";
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $tasks = [$name => $state + ['taskRunTimes' => 3], '123' => ['taskRule' => '0 * * * *', 'isStop' => 1]];
        $results = [
            $name => ['code' => 'ok', 'message' => "\e[32mupdated\e[0m\nok"],
            '123' => ['code' => 'ok', 'message' => 'done'],
        ];
        $runtime = new RuntimeStub([new BridgeReply(data: $tasks, runId: 'selected-run'), BridgeReply::success($results)]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'ys', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks to stop.*\[1\] 订单\?同步/s');
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'stop'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertCount(2, $runtime->calls);
        self::assertSame(['stopCrontabRule', ['targets' => [
            ['taskName' => $name, 'expected' => $state],
            ['taskName' => '123', 'expected' => $tasks['123']],
        ]], 3.0, 'selected-run'], $runtime->calls[1]);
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
        $runtime = new RuntimeStub([BridgeReply::success($data), BridgeReply::success(message: $message)]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($runtime));

        $stop = $app->dispatch(['crontab', 'stop', '--taskName=' . $name]);
        $rule = $app->dispatch(['crontab', 'setCrontabRule', '--taskName=' . $name, '--taskRule=* * * * *']);
        self::assertSame($name, $runtime->calls[0][1]['targets'][0]['taskName']);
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
        $reply = new BridgeReply($code === 'ok' ? 'ok' : 'error', 'crontab operations completed', $expected);
        $directRuntime = new RuntimeStub([$reply]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($directRuntime));
        $direct = $app->dispatch(['crontab', $action, '--taskName=one']);

        $selectedRuntime = new RuntimeStub([
            new BridgeReply(data: ['one' => ['taskRule' => '* * * * *', 'isStop' => 0]], runId: 'selected-run'),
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
        self::assertCount(2, $selectedRuntime->calls);
        self::assertSame(['targets' => [['taskName' => 'one']]], $directRuntime->calls[0][1]);
        self::assertSame(['targets' => [[
            'taskName' => 'one', 'expected' => ['taskRule' => '* * * * *', 'isStop' => 0],
        ]]], $selectedRuntime->calls[1][1]);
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
            BridgeReply::failure('crontab operations completed', $results),
        ]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks to run now/');
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'runJobNow'], new TestConsole($fixture));
        self::assertSame(1, $result->exitCode);
        self::assertCount(2, $runtime->calls);
        self::assertSame(14.0, $runtime->calls[1][2]);
        self::assertSame('one: execution result is unknown' . PHP_EOL . 'two: done', $result->message);
        self::assertSame($results, $result->data);
    }

    public function testExplicitActionsForwardTheirArgumentsWithoutSelectingTasks(): void
    {
        $targets = ['targets' => [['taskName' => 'demo']]];
        foreach ([
            ['stop', ['--taskName=demo'], 'stopCrontabRule', $targets, 3.0],
            ['resume', ['--taskName=demo'], 'resumeCrontabRule', $targets, 3.0],
            ['runJobNow', ['--taskName=demo'], 'runCrontabJobNow', $targets, 7.0],
            ['stopAll', [], 'stopAllCrontabRule', [], 3.0],
            ['resumeAll', [], 'resumeAllCrontabRule', [], 3.0],
            ['setCrontabRule', ['--taskName=demo', '--taskRule=*/2 * * * *'],
                'setCrontabRule', ['taskName' => 'demo', 'taskRule' => '*/2 * * * *'], 3.0],
        ] as [$name, $tokens, $bridge, $arguments, $timeout]) {
            $data = isset($arguments['targets']) ? ['demo' => ['code' => 'ok', 'message' => 'done']] : null;
            $runtime = new RuntimeStub([BridgeReply::success($data, 'done')]);
            $app = new Application();
            $app->addCommand(new CrontabCommand($runtime));
            $result = $app->dispatch(['crontab', $name, ...$tokens]);
            self::assertSame(0, $result->exitCode, $name);
            self::assertSame([[$bridge, $arguments, $timeout, null]], $runtime->calls);
            self::assertSame($data ?? 'done', $result->data);
        }
    }

}
