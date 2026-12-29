<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use EasySwoole\EasySwoole\Test\Support\TestConsole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'original-run'), BridgeReply::success([])]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill', '--pid=123', '--name=second', '--force']);
        self::assertSame(0, $result->exitCode);
        self::assertSame('processTerminate', $runtime->calls[1][0]);
        self::assertSame('original-run', $runtime->calls[1][3]);
        self::assertSame(SIGKILL, $runtime->calls[1][1]['signal']);
        self::assertSame([
            ['processId' => 'one', 'pid' => 123, 'generation' => 4],
            ['processId' => 'two', 'pid' => 456, 'generation' => 1],
        ], $runtime->calls[1][1]['targets']);
    }

    #[TestWith(['processId', null])]
    #[TestWith(['pid', 0])]
    #[TestWith(['pid', '123'])]
    #[TestWith(['generation', null])]
    public function testInvalidIdentityPreventsTerminationRequest(string $field, mixed $value): void
    {
        $rows = $this->rows();
        $rows[0][$field] = $value;
        $runtime = new RuntimeStub([new BridgeReply(data: $rows, runId: 'original-run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill', '--name=first', '--force']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('invalid process list returned by Bridge', $result->message);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
    }

    public static function confirmations(): iterable
    {
        yield '确认发送' => [['yes'], true];
        yield '取消发送' => [['no'], false];
        yield '非法输入后确认' => [['ys', 'yes'], true];
        yield '非法输入后取消' => [['ys', 'no'], false];
        yield '回车默认取消' => [[''], false];
        yield '输入结束取消' => [[], false];
        yield '非法输入后结束' => [['ys', null], false];
    }

    #[DataProvider('confirmations')]
    public function testInteractiveSelectionOnlySubmitsConfirmedSnapshot(array $answers, bool $confirmed): void
    {
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'selected-run'), BridgeReply::success([])]);
        $fixture = (object)['interactive' => true, 'inputs' => ['2', ...$answers], 'prompts' => []];
        $this->expectOutputRegex('/Select processes to terminate/');
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertCount(1 + max(1, count($answers)), $fixture->prompts);
        self::assertStringContainsString('SIGTERM', $fixture->prompts[1]);
        self::assertStringContainsString('second', $fixture->prompts[1]);
        self::assertCount($confirmed ? 2 : 1, $runtime->calls);
        if ($confirmed) {
            self::assertSame(['processTerminate', [
                'targets' => [['processId' => 'two', 'pid' => 456, 'generation' => 1]],
                'signal' => SIGTERM,
            ], 3.0, 'selected-run'], $runtime->calls[1]);
        } else {
            self::assertSame('process selection cancelled', $result->message);
            self::assertSame([], $result->data);
        }
    }

    public function testNoTargetInNoninteractiveModeDoesNotSubmitChanges(): void
    {
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill'], new Console(allowInteraction: false));
        self::assertSame(1, $result->exitCode);
        self::assertCount(1, $runtime->calls);
    }

    public function testKillReceiptsKeepOneLinePerProcessAndPreserveRawResults(): void
    {
        $rows = $this->rows();
        $rows[0]['processName'] = "\e[32m队列\e[0m\n消费";
        $data = [
            $rows[0] + ['code' => 'ok', 'message' => 'signal sent'],
            ['target' => $rows[1], 'code' => 'error', 'message' => "\e[31msignal\e[0m\nfailed"],
        ];
        $runtime = new RuntimeStub([new BridgeReply(data: $rows, runId: 'run'), BridgeReply::failure('failed', $data)]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill', '--pid=123', '--name=second']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('队列?消费: signal sent' . PHP_EOL . 'two: signal?failed', $result->message);
        self::assertSame($data, $result->data);
    }

    public function testChangedGenerationIsReturnedAsFailureWithPerTargetResult(): void
    {
        $data = [['target' => $this->rows()[0], 'code' => 'error', 'message' => 'process has exited or changed']];
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'run'), BridgeReply::failure('changed', $data)]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime));
        $result = $app->dispatch(['process', 'kill', '--pid=123']);
        self::assertSame(1, $result->exitCode);
        self::assertSame($data, $result->data);
    }
}
