<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Crontab\JobInterface;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\Task\Config;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use Swoole\Server;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BaseServiceTest extends FrameworkTestCase
{
    public function testChangedProcessGenerationIsRejectedBeforeSignalling(): void
    {
        $registry = new ProcessRegistry();
        $registry->registerCurrent('test.worker', 'test.worker', 'test');
        $server = new Server('127.0.0.1', 0, SWOOLE_BASE);
        $service = new class($registry, $server, new TaskManager(), new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $service->dispatch('processTerminate', ['targets' => [['processId' => 'test.worker', 'pid' => getmypid(), 'generation' => 2]]]);
        self::assertFalse($reply->isSuccess());
        self::assertSame([], $service->signals);
        self::assertSame('process has exited or changed', $reply->data[0]['message']);
        self::assertFalse($service->dispatch('__construct')->isSuccess());
    }

    public function testBatchCrontabActionsUsePublicMethodsAndKeepPerTargetResults(): void
    {
        $cron = new Crontab();
        $job = new class implements JobInterface {
            public function jobName(): string { return 'one'; }
            public function crontabRule(): string { return '* * * * *'; }
            public function run(): mixed { return null; }
            public function onException(Throwable $error): void {}
        };
        $cron->register($job);
        $cron->schedulerTable()->set('one', ['taskName' => 'one', 'taskRule' => '* * * * *']);
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), $cron);
        $reply = $service->dispatch('stopCrontabRule', ['taskNames' => ['one', 'missing']]);
        self::assertFalse($reply->isSuccess());
        self::assertSame('ok', $reply->data['one']['code']);
        self::assertSame('error', $reply->data['missing']['code']);
        self::assertSame(1, $cron->schedulerTable()->get('one', 'needRestJobTimer'));
        self::assertSame(0, $cron->schedulerTable()->get('one', 'taskNextRunTime'));
    }

    public function testBridgeTerminationIsDeferredUntilReplyAndRechecksGeneration(): void
    {
        $target = ['processId' => 'easyswoole.bridge', 'pid' => getmypid(), 'generation' => 1];
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::exactly(3))->method('getProcessInfo')->with('easyswoole.bridge')
            ->willReturnOnConsecutiveCalls($target, $target, array_replace($target, ['generation' => 2]));
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $service->dispatch('processTerminate', ['targets' => [$target]]);
        self::assertTrue($reply->isSuccess());
        self::assertSame([], $service->signals);
        $service->afterReply($reply);
        self::assertSame([[getmypid(), SIGTERM]], $service->signals);

        $service->afterReply($reply);
        self::assertCount(1, $service->signals);
    }

    public function testBatchReloadCannotInterruptAnOngoingRollingStep(): void
    {
        $config = new Config();
        $config->setServerName('test');
        $task = $this->createStub(TaskManager::class);
        $task->method('getConfig')->willReturn($config);
        $task->method('status')->willReturn([0 => ['pid' => 1001, 'accepting' => 1], 1 => ['pid' => 1002, 'accepting' => 1]]);
        $registry = $this->createStub(ProcessRegistry::class);
        $registry->method('getProcessInfo')->willReturn(['processId' => 'test.TaskWorker.0', 'pid' => 1001, 'generation' => 1]);
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab()) extends BaseService {
            public int $signals = 0;
            protected function signal(int $pid, int $signal): bool { $this->signals++; return true; }
        };
        self::assertTrue($service->dispatch('taskReload', ['rolling' => true, 'index' => 0, 'pid' => 1001, 'generation' => 1])->isSuccess());
        $reply = $service->dispatch('taskReload');
        self::assertFalse($reply->isSuccess());
        self::assertStringContainsString('still in progress', $reply->message);
        self::assertSame(1, $service->signals);
    }

}
