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
    public function testInteractiveMultiSelectionRetriesConfirmationAndSubmitsOneBatchWithExpectedState(): void
    {
        $tasks = ['one' => ['taskRule' => '* * * * *', 'isStop' => 0], 'two' => ['taskRule' => '0 * * * *', 'isStop' => 1]];
        $runtime = new RuntimeStub([new BridgeReply(data: $tasks, runId: 'selected-run'),
            BridgeReply::success(['one' => ['code' => 'ok', 'message' => 'done'], 'two' => ['code' => 'ok', 'message' => 'done']])]);
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'ys', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select crontab tasks to stop/');
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'stop'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertCount(2, $runtime->calls);
        self::assertSame(['one', 'two'], $runtime->calls[1][1]['taskNames']);
        self::assertSame($tasks, $runtime->calls[1][1]['expected']);
        self::assertSame('selected-run', $runtime->calls[1][3]);
        self::assertCount(3, $fixture->prompts);
        self::assertSame($fixture->prompts[1], $fixture->prompts[2]);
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
        $directRuntime = new RuntimeStub([new BridgeReply($code, $message)]);
        $app = new Application();
        $app->addCommand(new CrontabCommand($directRuntime));
        $direct = $app->dispatch(['crontab', $action, '--taskName=one']);

        $selectedRuntime = new RuntimeStub([
            new BridgeReply(data: ['one' => ['taskRule' => '* * * * *', 'isStop' => 0]], runId: 'selected-run'),
            new BridgeReply($code === 'ok' ? 'ok' : 'error', 'operations completed', $expected),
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

    public function testRunNowTimeoutIsUnknownAndIsNotAutomaticallyRetried(): void
    {
        $runtime = new RuntimeStub([new BridgeReply('unknown', 'execution result is unknown')]);
        $app = new Application(); $app->addCommand(new CrontabCommand($runtime));
        $result = $app->dispatch(['crontab', 'runJobNow', '--taskName=one']);
        self::assertSame(1, $result->exitCode);
        self::assertCount(1, $runtime->calls);
        self::assertSame(7.0, $runtime->calls[0][2]);
        self::assertStringContainsString('unknown', $result->message);
        self::assertSame(['one' => ['code' => 'unknown', 'message' => 'execution result is unknown']], $result->data);
    }
    public function testExplicitActionsForwardTheirArgumentsWithoutSelectingTasks(): void
    {
        foreach ([
            ['stop', ['--taskName=demo'], 'stopCrontabRule', ['taskName' => 'demo'], 3.0],
            ['resume', ['--taskName=demo'], 'resumeCrontabRule', ['taskName' => 'demo'], 3.0],
            ['runJobNow', ['--taskName=demo'], 'runCrontabJobNow', ['taskName' => 'demo'], 7.0],
            ['stopAll', [], 'stopAllCrontabRule', [], 3.0],
            ['resumeAll', [], 'resumeAllCrontabRule', [], 3.0],
            ['setCrontabRule', ['--taskName=demo', '--taskRule=*/2 * * * *'],
                'setCrontabRule', ['taskName' => 'demo', 'taskRule' => '*/2 * * * *'], 3.0],
        ] as [$name, $tokens, $bridge, $arguments, $timeout]) {
            $runtime = new RuntimeStub([BridgeReply::success(message: 'done')]);
            $app = new Application();
            $app->addCommand(new CrontabCommand($runtime));
            $result = $app->dispatch(['crontab', $name, ...$tokens]);
            self::assertSame(0, $result->exitCode, $name);
            self::assertSame([[$bridge, $arguments, $timeout, null]], $runtime->calls);
            self::assertSame(in_array($name, ['stop', 'resume', 'runJobNow'], true)
                ? ['demo' => ['code' => 'ok', 'message' => 'done']] : 'done', $result->data);
        }
    }

}
