<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Internal\Bridge\Reply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\{TaskCommand, TaskReloadAction, TaskShowAction};
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;

final class TaskCommandTest extends TestCase
{
    public function testOrdinaryReloadSubmitsOneRuntimeRequestAndPreservesPartialResults(): void
    {
        $rows = [['pid' => 123, 'code' => 'ok'], ['pid' => 456, 'code' => 'error']];
        $runtime = new RuntimeStub([Reply::failure('some signals failed', $rows)]);
        $app = new Application();
        $app->addCommand(new TaskCommand(['reload' => new TaskReloadAction($runtime)]));
        $result = $app->dispatch(['task', 'reload', '--force=false']);
        self::assertSame([['taskReload', ['signal' => SIGTERM], 3.0]], $runtime->calls);
        self::assertSame(1, $result->exitCode);
        self::assertSame($rows, $result->data);
    }

    public function testTaskShowUsesComponentStatusInsteadOfRegistryHeartbeat(): void
    {
        $rows = [0 => ['pid' => 123, 'accepting' => 0, 'running' => 1, 'success' => 5, 'fail' => 2, 'startUpTime' => 1700000000]];
        $app = new Application();
        $app->addCommand(new TaskCommand(['show' => new TaskShowAction(new RuntimeStub([Reply::success($rows)]))]));
        $result = $app->dispatch(['task', 'show']);
        self::assertSame($rows, $result->data);
        self::assertStringContainsString('State draining', $result->message);
    }

    public function testRollingReloadUsesOriginalRunAndGenerationAndWaitsForReplacement(): void
    {
        $runtime = new RuntimeStub([
            new Reply(data: [0 => ['pid' => 111, 'generation' => 1, 'accepting' => 1]], runId: 'original'),
            Reply::success(),
            Reply::success([0 => ['pid' => 222, 'generation' => 2, 'accepting' => 1]]),
        ]);
        $action = new class($runtime) extends TaskReloadAction {
            protected function pidExists(int $pid): bool { return false; }
        };
        $app = new Application();
        $app->addCommand(new TaskCommand(['reload' => $action]));
        $output = fopen('php://temp', 'w+');
        try {
            $result = $app->dispatch(['task', 'reload', '--rolling', '--timeout=1'], new Console(output: $output));
        } finally { fclose($output); }
        self::assertSame(0, $result->exitCode);
        self::assertSame([0 => ['oldPid' => 111, 'pid' => 222, 'signal' => SIGTERM]], $result->data);
        self::assertSame('original', $runtime->calls[1][1]['runId']);
        self::assertSame(1, $runtime->calls[1][1]['generation']);
        self::assertLessThanOrEqual(1, $runtime->calls[1][2]);
        self::assertLessThanOrEqual($runtime->calls[1][2], $runtime->calls[2][2]);
    }
    public function testRollingFailureKeepsCompletedWorkersAndStopsFurtherRequests(): void
    {
        $runtime = new RuntimeStub([
            new Reply(data: [
                0 => ['pid' => 111, 'generation' => 1, 'accepting' => 1],
                1 => ['pid' => 333, 'generation' => 1, 'accepting' => 1],
            ], runId: 'original'),
            Reply::success(),
            Reply::success([0 => ['pid' => 222, 'generation' => 2, 'accepting' => 1]]),
            Reply::failure('worker has changed'),
        ]);
        $action = new class($runtime) extends TaskReloadAction {
            protected function pidExists(int $pid): bool { return false; }
        };
        $app = new Application();
        $app->addCommand(new TaskCommand(['reload' => $action]));
        $output = fopen('php://temp', 'w+');
        try {
            $result = $app->dispatch(['task', 'reload', '--rolling', '--timeout=1'], new Console(output: $output));
        } finally { fclose($output); }
        self::assertSame(1, $result->exitCode);
        self::assertSame('worker has changed', $result->message);
        self::assertSame([0 => ['oldPid' => 111, 'pid' => 222, 'signal' => SIGTERM]], $result->data);
        self::assertCount(4, $runtime->calls);
    }

}
