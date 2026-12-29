<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Config as FrameworkConfig;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\Task\Config;
use LogicException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swoole\Server;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BaseServiceTest extends FrameworkTestCase
{
    private function dispatch(BaseService $service, string $action, array $arguments = []): BridgeReply
    {
        $bridge = new Bridge();
        $service->register($bridge);
        return $bridge->dispatch($action, $arguments);
    }

    public static function statusUsers(): iterable
    {
        yield '未配置用户名时展示运行侧 UID' => [null, '23456'];
        yield '保留显式用户名' => ['configured-user', 'configured-user'];
        yield '空用户名时展示运行侧 UID' => ['', '23456'];
    }

    #[DataProvider('statusUsers')]
    public function testServerStatusDisplaysIdentityWithoutChangingConfiguration(?string $user, string $expectedUser): void
    {
        $functions = $this->fixture('status-identity.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole\Internal;
            function posix_geteuid(): int {
                return 23456;
            }
            PHP);
        require $functions;
        Core::getInstance()->runMode('produce');
        define('EASYSWOOLE_LOG_DIR', $this->directory . '/log');
        $settings = $user === null ? [] : ['user' => $user];
        $config = FrameworkConfig::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_WEB_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => $settings]]);
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('stats')->willReturn(['worker_num' => 1]);
        $service = new BaseService(new ProcessRegistry(), $server, new TaskManager(), new Crontab());
        $reply = $this->dispatch($service, 'serverStatus');
        self::assertTrue($reply->isSuccess());
        self::assertFalse(class_exists(Utility::class, false), 'Bridge 查询环境不应加载命令展示类');
        self::assertSame('SWOOLE_WEB', $reply->data['env']['main server']);
        self::assertSame('produce', $reply->data['env']['run mode']);
        self::assertSame($expectedUser, $reply->data['env']['user']);

        $app = new Application();
        $app->addCommand(new ServerCommand(new RuntimeStub([$reply])));
        $result = $app->dispatch(['server', 'status']);
        self::assertSame(0, $result->exitCode);
        self::assertSame($expectedUser, $result->data['env']['user']);
        self::assertMatchesRegularExpression('/user +: ' . preg_quote($expectedUser, '/') . '(?:\s|$)/', $result->message);
        self::assertSame($settings, $config->getConf('MAIN_SERVER.SETTING'));
    }

    public function testStatusKeepsBinarySettingsAndDescribesClosuresWithoutMutatingConfiguration(): void
    {
        Core::getInstance();
        define('EASYSWOOLE_LOG_DIR', $this->directory . '/log');
        $dispatch = static fn (): int => 0;
        $length = static fn (): int => 8;
        $settings = ['package_eof' => "\xAA\x55\0", 'dispatch_func' => $dispatch, 'package_length_func' => $length];
        $config = FrameworkConfig::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => $settings]]);
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('stats')->willReturn(['worker_num' => 1]);
        $service = new BaseService(new ProcessRegistry(), $server, new TaskManager(), new Crontab());
        $reply = $this->dispatch($service, 'serverStatus');
        self::assertTrue($reply->isSuccess());
        self::assertSame("\xAA\x55\0", $reply->data['env']['package_eof']);
        self::assertSame('Closure', $reply->data['env']['dispatch_func']);
        self::assertSame('Closure', $reply->data['env']['package_length_func']);
        self::assertSame($settings, $config->getConf('MAIN_SERVER.SETTING'));
        self::assertSame($dispatch, $config->getConf('MAIN_SERVER.SETTING.dispatch_func'));
        self::assertSame($reply->data, unserialize(serialize($reply->data), ['allowed_classes' => false]));

        $app = new Application();
        $app->addCommand(new ServerCommand(new RuntimeStub([$reply])));
        $result = $app->dispatch(['server', 'status']);
        self::assertSame(0, $result->exitCode);
        self::assertSame($reply->data, $result->data);
        self::assertMatchesRegularExpression('/package_eof +: 0xAA5500/', $result->message);
        self::assertMatchesRegularExpression('/dispatch_func +: Closure/', $result->message);
        self::assertSame($settings, $config->getConf('MAIN_SERVER.SETTING'));
    }

    public function testServerProcessPidsReturnsOnlyPidsAndLeavesProcessInfoIntact(): void
    {
        $rows = [
            'worker' => ['processId' => 'worker', 'pid' => 303, 'generation' => 2],
            'bridge' => ['processId' => 'bridge', 'pid' => 404, 'memoryUsage' => 1024],
        ];
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::exactly(2))->method('getProcessInfoList')->willReturn($rows);
        $registry->expects(self::never())->method('registerCurrent');
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('getMasterPid')->willReturn(101);
        $server->expects(self::once())->method('getManagerPid')->willReturn(202);
        $service = new class($registry, $server, new TaskManager(), new Crontab()) extends BaseService {
            protected function signal(int $pid, int $signal): bool { TestCase::fail('快照查询不能发送信号'); }
        };
        $reply = $this->dispatch($service, 'serverProcessPids');
        self::assertTrue($reply->isSuccess());
        self::assertSame(['masterPid' => 101, 'managerPid' => 202, 'pids' => [303, 404]], $reply->data);
        self::assertSame($rows, $this->dispatch($service, 'processInfo')->data);
    }

    public function testCustomActionConflictingWithBuiltInFailsDuringAssembly(): void
    {
        $bridge = new Bridge();
        $bridge->register('processInfo', static fn (array $arguments): BridgeReply => BridgeReply::success('original'));
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), new Crontab());
        try {
            $service->register($bridge);
            self::fail('组装时应报告内置动作名称冲突');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Bridge action already registered: processInfo', $error->getMessage());
        }
        self::assertSame('original', $bridge->dispatch('processInfo')->data);
    }

    public function testChangedProcessGenerationIsRejectedBeforeSignalling(): void
    {
        $registry = new ProcessRegistry();
        $registry->registerCurrent('test.worker', 'test.worker', 'test');
        $server = new Server('127.0.0.1', 0, SWOOLE_BASE);
        $service = new class($registry, $server, new TaskManager(), new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $this->dispatch($service, 'processTerminate', ['targets' => [['processId' => 'test.worker', 'pid' => getmypid(), 'generation' => 2]]]);
        self::assertFalse($reply->isSuccess());
        self::assertSame([], $service->signals);
        self::assertSame('process has exited or changed', $reply->data[0]['message']);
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
        $state = ['taskRule' => '* * * * *', 'isStop' => 0];
        $reply = $this->dispatch($service, 'stopCrontabRule', ['targets' => [
            ['taskName' => 'missing'],
            ['taskName' => 'one', 'expected' => $state],
        ]]);
        self::assertFalse($reply->isSuccess());
        self::assertSame('ok', $reply->data['one']['code']);
        self::assertSame('error', $reply->data['missing']['code']);
        self::assertSame(1, $cron->schedulerTable()->get('one', 'needRestJobTimer'));
        self::assertSame(0, $cron->schedulerTable()->get('one', 'taskNextRunTime'));

        // 暂停状态或规则改变后，旧选择不能恢复任务。
        foreach ([$state, ['taskRule' => '0 * * * *', 'isStop' => 1]] as $expected) {
            $reply = $this->dispatch($service, 'resumeCrontabRule', ['targets' => [
                ['taskName' => 'one', 'expected' => $expected],
            ]]);
            self::assertFalse($reply->isSuccess());
            self::assertSame(['one' => ['code' => 'error', 'message' => 'selected task has changed']], $reply->data);
            self::assertSame(1, $cron->schedulerTable()->get('one', 'isStop'));
        }
        $reply = $this->dispatch($service, 'resumeCrontabRule', ['targets' => [['taskName' => 'one']]]);
        self::assertTrue($reply->isSuccess());
        self::assertSame(['one' => ['code' => 'ok', 'message' => 'crontab job [one] updated']], $reply->data);
        self::assertSame(0, $cron->schedulerTable()->get('one', 'isStop'));
    }

    public function testRunNowKeepsPerTargetFailuresAndContinuesAfterTimeout(): void
    {
        $cron = $this->createMock(Crontab::class);
        $cron->expects(self::exactly(4))->method('rightNow')->willReturnCallback(
            static fn (string $name): Response => match ($name) {
                'missing' => throw new LogicException('missing job'),
                'timeout' => (new Response())->setStatus(Response::STATUS_PACKAGE_READ_TIMEOUT),
                'failed' => (new Response())->setStatus(Response::STATUS_JOB_EXEC_ERROR)->setMsg('job failed'),
                'done' => (new Response())->setStatus(Response::STATUS_OK),
            }
        );
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), $cron);
        $reply = $this->dispatch($service, 'runCrontabJobNow', ['targets' => [
            ['taskName' => 'missing'], ['taskName' => 'timeout'], ['taskName' => 'failed'], ['taskName' => 'done'],
        ]]);
        self::assertSame('error', $reply->code);
        self::assertSame([
            'missing' => ['code' => 'error', 'message' => 'missing job'],
            'timeout' => ['code' => 'unknown', 'message' => 'crontab reply timed out; execution result is unknown'],
            'failed' => ['code' => 'error', 'message' => 'job failed'],
            'done' => ['code' => 'ok', 'message' => 'crontab job [done] completed'],
        ], $reply->data);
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
        $reply = $this->dispatch($service, 'processTerminate', ['targets' => [$target]]);
        self::assertTrue($reply->isSuccess());
        self::assertSame([], $service->signals);
        $service->afterReply($reply);
        self::assertSame([[getmypid(), SIGTERM]], $service->signals);

        $service->afterReply($reply);
        self::assertCount(1, $service->signals);
    }

    public function testTaskReloadSignalsOnlyItsRegistryGroup(): void
    {
        $config = new Config();
        $config->setServerName('test');
        $task = $this->createMock(TaskManager::class);
        $task->method('getConfig')->willReturn($config);
        $task->expects(self::never())->method('status');
        $rows = [
            ['processId' => 'test.TaskWorker.0', 'processGroup' => 'test.TaskWorker', 'pid' => 1001, 'generation' => 1],
            ['processId' => 'test.TaskWorker.1', 'processGroup' => 'test.TaskWorker', 'pid' => 1002, 'generation' => 2],
            ['processId' => 'other.worker', 'processGroup' => 'other', 'pid' => 1003, 'generation' => 1],
        ];
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::once())->method('getProcessInfoList')->willReturn($rows);
        $registry->expects(self::exactly(2))->method('getProcessInfo')->willReturnCallback(
            static fn (string $id) => array_column($rows, null, 'processId')[$id] ?? null);
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $this->dispatch($service, 'taskReload', ['signal' => SIGKILL]);
        self::assertTrue($reply->isSuccess());
        self::assertCount(2, $reply->data);
        self::assertSame([[1001, SIGKILL], [1002, SIGKILL]], $service->signals);
    }

    public function testRollingTaskReloadQueriesOnlyTheSelectedWorker(): void
    {
        $config = new Config();
        $config->setServerName('test');
        $task = $this->createMock(TaskManager::class);
        $task->method('getConfig')->willReturn($config);
        $task->expects(self::never())->method('status');
        $target = ['processId' => 'test.TaskWorker.1', 'processGroup' => 'test.TaskWorker', 'pid' => 1002, 'generation' => 4];
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::never())->method('getProcessInfoList');
        // 先查询组归属，再由通用终止流程核对请求中的 PID 和代次。
        $registry->expects(self::exactly(2))->method('getProcessInfo')->with('test.TaskWorker.1')->willReturn($target);
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                return true;
            }
        };
        $reply = $this->dispatch($service, 'taskReload', [
            'rolling' => true, 'index' => 1, 'pid' => 1002, 'generation' => 4, 'signal' => SIGKILL,
        ]);
        self::assertTrue($reply->isSuccess());
        self::assertSame([[1002, SIGKILL]], $service->signals);
        self::assertCount(1, $reply->data);
        self::assertSame('test.TaskWorker.1', $reply->data[0]['processId']);
    }

    public static function unavailableRollingTargets(): iterable
    {
        yield '目标不存在' => [null];
        yield '同名进程属于其他组' => [[
            'processId' => 'test.TaskWorker.0', 'processGroup' => 'other', 'pid' => 1001, 'generation' => 1,
        ]];
    }

    #[DataProvider('unavailableRollingTargets')]
    public function testRollingTaskReloadKeepsMissingAndWrongGroupTargetsUnchanged(?array $target): void
    {
        $config = new Config();
        $config->setServerName('test');
        $task = $this->createMock(TaskManager::class);
        $task->method('getConfig')->willReturn($config);
        $task->expects(self::never())->method('status');
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::never())->method('getProcessInfoList');
        $registry->expects(self::once())->method('getProcessInfo')->with('test.TaskWorker.0')->willReturn($target);
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab()) extends BaseService {
            protected function signal(int $pid, int $signal): bool
            {
                throw new LogicException('缺失或组归属不匹配的目标不应收到信号');
            }
        };
        $reply = $this->dispatch($service, 'taskReload', ['rolling' => true, 'index' => 0, 'pid' => 1001, 'generation' => 1]);
        self::assertFalse($reply->isSuccess());
        self::assertSame('No Task processes found for the requested target', $reply->message);
        self::assertSame([], $reply->data);
    }

    public static function staleTaskIdentities(): iterable
    {
        yield 'PID 已变更' => [2147483647, 1];
        yield '代次已变更' => [null, 2];
    }

    #[DataProvider('staleTaskIdentities')]
    public function testSingleTaskReloadRejectsChangedIdentity(?int $pid, int $generation): void
    {
        $config = new Config();
        $config->setServerName('test');
        $task = $this->createMock(TaskManager::class);
        $task->method('getConfig')->willReturn($config);
        $task->expects(self::never())->method('status');
        $registry = new ProcessRegistry();
        $registry->registerCurrent('test.TaskWorker.0', 'task', 'test.TaskWorker');
        $service = new class($registry, new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab()) extends BaseService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $this->dispatch($service, 'taskReload', [
            'rolling' => true, 'index' => 0, 'pid' => $pid ?? getmypid(), 'generation' => $generation,
        ]);
        self::assertFalse($reply->isSuccess());
        self::assertSame([], $service->signals);
        self::assertSame('process has exited or changed', $reply->data[0]['message']);
    }

    public function testTaskReloadWithoutRegisteredTargetsReturnsFailure(): void
    {
        $task = $this->createMock(TaskManager::class);
        $task->method('getConfig')->willReturn(new Config());
        $task->expects(self::never())->method('status');
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), $task, new Crontab());
        $reply = $this->dispatch($service, 'taskReload');
        self::assertFalse($reply->isSuccess());
        self::assertSame([], $reply->data);
    }
}
