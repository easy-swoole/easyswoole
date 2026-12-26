<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Internal\Bridge\Reply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\{CrontabCommand, CrontabStopAction, CrontabResumeAction, CrontabRunJobNowAction, CrontabStopAllAction, CrontabResumeAllAction, CrontabSetCrontabRuleAction};
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;

final class CrontabCommandTest extends TestCase
{
    public function testInteractiveMultiSelectionSubmitsOneBatchWithExpectedState(): void
    {
        $tasks = ['one' => ['taskRule' => '* * * * *', 'isStop' => 0], 'two' => ['taskRule' => '0 * * * *', 'isStop' => 1]];
        $runtime = new RuntimeStub([new Reply(data: $tasks, runId: 'selected-run'),
            Reply::success(['one' => ['code' => 'ok', 'message' => 'done'], 'two' => ['code' => 'ok', 'message' => 'done']])]);
        $action = new class($runtime) extends CrontabStopAction {
            protected function isInteractive(): bool { return true; }
            protected function readInput(string $prompt): ?string { return 'yes'; }
            protected function selectTasks(array $choices, string $verb): array { return $choices; }
        };
        $app = new Application(); $app->addCommand(new CrontabCommand(['stop' => $action]));
        $result = $app->dispatch(['crontab', 'stop']);
        self::assertSame(0, $result->exitCode);
        self::assertCount(2, $runtime->calls);
        self::assertSame(['one', 'two'], $runtime->calls[1][1]['taskNames']);
        self::assertSame($tasks, $runtime->calls[1][1]['expected']);
        self::assertSame('selected-run', $runtime->calls[1][1]['runId']);
    }

    public function testRunNowTimeoutIsUnknownAndIsNotAutomaticallyRetried(): void
    {
        $runtime = new RuntimeStub([new Reply('unknown', 'execution result is unknown')]);
        $app = new Application(); $app->addCommand(new CrontabCommand(['runJobNow' => new CrontabRunJobNowAction($runtime)]));
        $result = $app->dispatch(['crontab', 'runJobNow', '--taskName=one']);
        self::assertSame(1, $result->exitCode);
        self::assertCount(1, $runtime->calls);
        self::assertSame(7.0, $runtime->calls[0][2]);
        self::assertStringContainsString('unknown', $result->message);
    }
    public function testExplicitActionsForwardTheirArgumentsWithoutSelectingTasks(): void
    {
        foreach ([
            ['stop', CrontabStopAction::class, ['--taskName=demo'], 'stopCrontabRule', ['taskName' => 'demo'], 3.0],
            ['resume', CrontabResumeAction::class, ['--taskName=demo'], 'resumeCrontabRule', ['taskName' => 'demo'], 3.0],
            ['runJobNow', CrontabRunJobNowAction::class, ['--taskName=demo'], 'runCrontabJobNow', ['taskName' => 'demo'], 7.0],
            ['stopAll', CrontabStopAllAction::class, [], 'stopAllCrontabRule', [], 3.0],
            ['resumeAll', CrontabResumeAllAction::class, [], 'resumeAllCrontabRule', [], 3.0],
            ['setCrontabRule', CrontabSetCrontabRuleAction::class, ['--taskName=demo', '--taskRule=*/2 * * * *'],
                'setCrontabRule', ['taskName' => 'demo', 'taskRule' => '*/2 * * * *'], 3.0],
        ] as [$name, $class, $tokens, $bridge, $arguments, $timeout]) {
            $runtime = new RuntimeStub([Reply::success(message: 'done')]);
            $app = new Application();
            $app->addCommand(new CrontabCommand([$name => new $class($runtime)]));
            $result = $app->dispatch(['crontab', $name, ...$tokens]);
            self::assertSame(0, $result->exitCode, $name);
            self::assertSame([[$bridge, $arguments, $timeout]], $runtime->calls);
            self::assertSame('done', $result->data);
        }
    }

}
