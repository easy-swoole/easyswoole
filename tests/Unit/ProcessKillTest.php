<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Internal\Bridge\Reply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\{ProcessCommand, ProcessKillAction};
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;

final class ProcessKillTest extends TestCase
{
    private function rows(): array
    {
        return [
            ['processId' => 'one', 'pid' => 123, 'generation' => 4, 'processName' => 'first', 'processGroup' => 'tasks'],
            ['processId' => 'two', 'pid' => 456, 'generation' => 1, 'processName' => 'second', 'processGroup' => 'workers'],
        ];
    }

    public function testExplicitFiltersRetainOrSemanticsAndSendSnapshotIdentity(): void
    {
        $runtime = new RuntimeStub([new Reply(data: $this->rows(), runId: 'original-run'), Reply::success([])]);
        $app = new Application();
        $app->addCommand(new ProcessCommand(['kill' => new ProcessKillAction($runtime)]));
        $result = $app->dispatch(['process', 'kill', '--pid=123', '--name=second', '--force']);
        self::assertSame(0, $result->exitCode);
        self::assertSame('processTerminate', $runtime->calls[1][0]);
        self::assertSame('original-run', $runtime->calls[1][1]['runId']);
        self::assertSame(SIGKILL, $runtime->calls[1][1]['signal']);
        self::assertSame([
            ['processId' => 'one', 'pid' => 123, 'generation' => 4],
            ['processId' => 'two', 'pid' => 456, 'generation' => 1],
        ], $runtime->calls[1][1]['targets']);
    }

    public function testNoTargetInNoninteractiveModeDoesNotSubmitChanges(): void
    {
        $runtime = new RuntimeStub([new Reply(data: $this->rows(), runId: 'run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand(['kill' => new ProcessKillAction($runtime)]));
        $result = $app->dispatch(['process', 'kill'], new Console(allowInteraction: false));
        self::assertSame(1, $result->exitCode);
        self::assertCount(1, $runtime->calls);
    }

    public function testChangedGenerationIsReturnedAsFailureWithPerTargetResult(): void
    {
        $data = [['target' => $this->rows()[0], 'code' => 'error', 'message' => 'process has exited or changed']];
        $runtime = new RuntimeStub([new Reply(data: $this->rows(), runId: 'run'), Reply::failure('changed', $data)]);
        $app = new Application();
        $app->addCommand(new ProcessCommand(['kill' => new ProcessKillAction($runtime)]));
        $result = $app->dispatch(['process', 'kill', '--pid=123']);
        self::assertSame(1, $result->exitCode);
        self::assertSame($data, $result->data);
    }
}
