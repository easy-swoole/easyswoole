<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\TaskCommand;
use EasySwoole\EasySwoole\Test\Support\ProcessControlStub;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;

final class TaskCommandTest extends TestCase
{
    public function testReloadWithNoRegisteredTaskWorkersFailsWithoutSignalling(): void
    {
        $runtime = new RuntimeStub([BridgeReply::success([['pid' => 123, 'component' => 'crontab']])]);
        $app = new Application();
        $app->addCommand(new TaskCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['task', 'reload']);
        self::assertSame(1, $result->exitCode);
        self::assertSame([], $result->data);
        self::assertSame([], $control->signals);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
    }

    public function testReloadOnlySignalsRegisteredTaskWorkersAndPreservesFailures(): void
    {
        $rows = [
            ['pid' => 123, 'component' => 'task'],
            ['pid' => 456, 'component' => 'task'],
            ['pid' => 789, 'component' => null, 'processGroup' => 'demo.TaskWorker'],
        ];
        $runtime = new RuntimeStub([BridgeReply::success($rows)]);
        $app = new Application();
        $app->addCommand(new TaskCommand($runtime, $control = new ProcessControlStub([456])));
        $result = $app->dispatch(['task', 'reload']);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
        self::assertSame([[123, SIGTERM], [456, SIGTERM]], $control->signals);
        self::assertSame(1, $result->exitCode);
        self::assertSame(['ok', 'error'], array_column($result->data, 'code'));
    }

    public function testForceReloadSignalsAllTaskWorkersFromOneSnapshot(): void
    {
        $runtime = new RuntimeStub([BridgeReply::success([
            ['pid' => 123, 'component' => 'task'],
            ['pid' => 456, 'component' => 'task'],
        ])]);
        $app = new Application();
        $app->addCommand(new TaskCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['task', 'reload', '--force']);
        self::assertSame(0, $result->exitCode);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
        self::assertSame([[123, SIGKILL], [456, SIGKILL]], $control->signals);
    }

    public function testTaskShowUsesComponentStatusInsteadOfRegistryHeartbeat(): void
    {
        $rows = [0 => ['pid' => 123, 'accepting' => 0, 'running' => 1, 'success' => 5, 'fail' => 2, 'startUpTime' => 1700000000]];
        $app = new Application();
        $app->addCommand(new TaskCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['task', 'show']);
        self::assertSame($rows, $result->data);
        self::assertStringContainsString('State draining', $result->message);
    }

    public function testTaskShowRendersCountersWithoutConvertingTheSnapshot(): void
    {
        $rows = [2 => ['pid' => 123, 'accepting' => 1, 'running' => 0, 'success' => '12', 'fail' => '0']];
        $app = new Application();
        $app->addCommand(new TaskCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['task', 'show']);

        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('[2] PID 123   State accepting', $result->message);
        self::assertStringContainsString('Running 0   Success 12   Fail 0', $result->message);
        self::assertSame($rows, $result->data);
    }

    public function testTaskShowRejectsNonArrayStatus(): void
    {
        $app = new Application();
        $app->addCommand(new TaskCommand(new RuntimeStub([BridgeReply::success('invalid')])));
        $result = $app->dispatch(['task', 'show']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('invalid Task status', $result->message);
    }
}
