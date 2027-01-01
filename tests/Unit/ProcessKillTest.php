<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Test\Support\ProcessControlStub;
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

    public function testExplicitFiltersRetainOrSemanticsAndSignalLocally(): void
    {
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'original-run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['process', 'kill', '--pid=123', '--name=second', '--force']);
        self::assertSame(0, $result->exitCode);
        self::assertSame([['processInfo', [], 3.0, null]], $runtime->calls);
        self::assertSame([[123, SIGKILL], [456, SIGKILL]], $control->signals);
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
        $app->addCommand(new ProcessCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['process', 'kill', '--name=first', '--force']);

        self::assertSame(1, $result->exitCode);
        self::assertSame([], $control->signals);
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
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'selected-run'), BridgeReply::success($this->rows())]);
        $fixture = (object)['interactive' => true, 'inputs' => ['2', ...$answers], 'prompts' => []];
        $this->expectOutputRegex('/Select processes to terminate/');
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['process', 'kill'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertCount(1 + max(1, count($answers)), $fixture->prompts);
        self::assertStringContainsString('SIGTERM', $fixture->prompts[1]);
        self::assertStringContainsString('second', $fixture->prompts[1]);
        self::assertCount($confirmed ? 2 : 1, $runtime->calls);
        if ($confirmed) {
            self::assertSame(['processInfo', [], 3.0, 'selected-run'], $runtime->calls[1]);
            self::assertSame([[456, SIGTERM]], $control->signals);
        } else {
            self::assertSame([], $control->signals);
            self::assertSame('process selection cancelled', $result->message);
            self::assertSame([], $result->data);
        }
    }

    public function testNoTargetInNoninteractiveModeDoesNotSubmitChanges(): void
    {
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime, $control = new ProcessControlStub()));
        $result = $app->dispatch(['process', 'kill'], new Console(allowInteraction: false));
        self::assertSame(1, $result->exitCode);
        self::assertCount(1, $runtime->calls);
        self::assertSame([], $control->signals);
    }

    public function testKillReceiptsKeepOneLinePerProcessAndPreserveRawResults(): void
    {
        $rows = $this->rows();
        $rows[0]['processName'] = "\e[32m队列\e[0m\n消费";
        $runtime = new RuntimeStub([new BridgeReply(data: $rows, runId: 'run')]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime, new ProcessControlStub([456])));
        $result = $app->dispatch(['process', 'kill', '--pid=123', '--name=second']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('队列?消费: signal sent' . PHP_EOL . 'second: signal failed: ' . posix_strerror(1), $result->message);
        self::assertSame(['ok', 'error'], array_column($result->data, 'code'));
        self::assertSame($rows[0]['processName'], $result->data[0]['processName']);
    }

    #[TestWith(['pid'])]
    #[TestWith(['generation'])]
    public function testChangedIdentityCancelsEntireInteractiveSelection(string $field): void
    {
        $fresh = $this->rows();
        ++$fresh[1][$field];
        $runtime = new RuntimeStub([new BridgeReply(data: $this->rows(), runId: 'run'), BridgeReply::success($fresh)]);
        $app = new Application();
        $app->addCommand(new ProcessCommand($runtime, $control = new ProcessControlStub()));
        $fixture = (object)['interactive' => true, 'inputs' => ['1,2', 'yes'], 'prompts' => []];
        $this->expectOutputRegex('/Select processes/');
        $result = $app->dispatch(['process', 'kill'], new TestConsole($fixture));
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('exited or changed', $result->message);
        self::assertSame([], $control->signals);
    }
}
