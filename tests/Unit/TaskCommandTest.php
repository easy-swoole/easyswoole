<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\TaskCommand;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

final class TaskCommandTest extends TestCase
{
    public function testPidProbeUsesPosixWithoutInvokingThePhpErrorHandler(): void
    {
        $action = new class extends TaskCommand {
            public function probe(int $pid): bool { return $this->pidExists($pid); }
        };
        self::assertTrue($action->probe(getmypid()));
        self::assertFalse($action->probe(2147483647));
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings): bool {
            $warnings[] = $message;
            // 模拟原有错误处理器中的系统调用覆盖 errno。
            Process::kill(2147483647, 0);
            return true;
        });
        try {
            // PID 1 存在；无权限时也必须返回存在，且不能触发 Warning 回调。
            self::assertTrue($action->probe(1));
            self::assertSame([], $warnings);
        } finally { restore_error_handler(); }
    }

    public function testRollingReloadWithNoWorkersFailsWithoutSubmittingRestart(): void
    {
        $runtime = new RuntimeStub([new BridgeReply(data: [], runId: 'starting')]);
        $app = new Application();
        $app->addCommand(new TaskCommand($runtime));
        $result = $app->dispatch(['task', 'reload', '--rolling']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('No Task workers available for rolling reload', $result->message);
        self::assertSame([], $result->data);
        self::assertSame([['taskStatus', [], 3.0, null]], $runtime->calls);
    }

    public function testRollingReloadDoesNotCompleteWithAReplyAfterItsBudget(): void
    {
        $runtime = new RuntimeStub([
            new BridgeReply(data: [0 => ['pid' => 111, 'generation' => 1, 'accepting' => 1]], runId: 'original'),
            BridgeReply::success(),
            static function (): BridgeReply {
                usleep(200000);
                return BridgeReply::success([0 => ['pid' => 222, 'generation' => 2, 'accepting' => 1]]);
            },
        ]);
        $action = new class($runtime) extends TaskCommand {
            protected function pidExists(int $pid): bool { return false; }
        };
        $app = new Application();
        $app->addCommand($action);
        $output = fopen('php://temp', 'w+');
        try {
            $result = $app->dispatch(['task', 'reload', '--rolling', '--timeout=.1'], new Console(output: $output));
        } finally { fclose($output); }
        self::assertSame(1, $result->exitCode);
        self::assertSame('operation timed out', $result->message);
        self::assertSame([], $result->data);
        foreach ($runtime->calls as $call) {
            self::assertGreaterThan(0, $call[2]);
        }
    }

    public function testOrdinaryReloadSubmitsOneRuntimeRequestAndPreservesPartialResults(): void
    {
        $rows = [['pid' => 123, 'code' => 'ok'], ['pid' => 456, 'code' => 'error']];
        $runtime = new RuntimeStub([BridgeReply::failure('some signals failed', $rows)]);
        $app = new Application();
        $app->addCommand(new TaskCommand($runtime));
        $result = $app->dispatch(['task', 'reload', '--force=false']);
        self::assertSame([['taskReload', ['signal' => SIGTERM], 3.0, null]], $runtime->calls);
        self::assertSame(1, $result->exitCode);
        self::assertSame($rows, $result->data);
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

    public function testRollingReloadUsesOriginalRunAndGenerationAndWaitsForReplacement(): void
    {
        $runtime = new RuntimeStub([
            new BridgeReply(data: [0 => ['pid' => 111, 'generation' => 1, 'accepting' => 1]], runId: 'original'),
            BridgeReply::success(),
            BridgeReply::success([0 => ['pid' => 222, 'generation' => 2, 'accepting' => 1]]),
        ]);
        $action = new class($runtime) extends TaskCommand {
            protected function pidExists(int $pid): bool { return false; }
        };
        $app = new Application();
        $app->addCommand($action);
        $output = fopen('php://temp', 'w+');
        try {
            $result = $app->dispatch(['task', 'reload', '--rolling', '--timeout=1'], new Console(output: $output));
        } finally { fclose($output); }
        self::assertSame(0, $result->exitCode);
        self::assertSame([0 => ['oldPid' => 111, 'pid' => 222, 'signal' => SIGTERM]], $result->data);
        self::assertSame('original', $runtime->calls[1][3]);
        self::assertSame('original', $runtime->calls[2][3]);
        self::assertArrayNotHasKey('runId', $runtime->calls[1][1]);
        self::assertSame([], $runtime->calls[2][1]);
        self::assertSame(1, $runtime->calls[1][1]['generation']);
        self::assertLessThanOrEqual(1, $runtime->calls[1][2]);
        self::assertLessThanOrEqual($runtime->calls[1][2], $runtime->calls[2][2]);
    }
    public function testRollingFailureKeepsCompletedWorkersAndStopsFurtherRequests(): void
    {
        $runtime = new RuntimeStub([
            new BridgeReply(data: [
                0 => ['pid' => 111, 'generation' => 1, 'accepting' => 1],
                1 => ['pid' => 333, 'generation' => 1, 'accepting' => 1],
            ], runId: 'original'),
            BridgeReply::success(),
            BridgeReply::success([0 => ['pid' => 222, 'generation' => 2, 'accepting' => 1]]),
            BridgeReply::failure('worker has changed'),
        ]);
        $action = new class($runtime) extends TaskCommand {
            protected function pidExists(int $pid): bool { return false; }
        };
        $app = new Application();
        $app->addCommand($action);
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
