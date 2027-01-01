<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use EasySwoole\Bridge\Package;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\Crontab\Exception\Exception as CrontabException;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Server;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BaseServiceTest extends FrameworkTestCase
{
    private function dispatch(BaseService $service, string $action, array $arguments = []): BridgeReply
    {
        $response = new Package();
        $service->exec(Package::request('BaseService', [
            'action' => $action, 'arguments' => $arguments, 'runId' => 'test-run',
        ]), $response);
        self::assertSame('test-run', $response->args['runId']);
        return new BridgeReply(...$response->args);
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
        $config = Config::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_WEB_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => $settings]]);
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('stats')->willReturn(['worker_num' => 1]);
        $service = new BaseService(new ProcessRegistry(), $server, new TaskManager(), new Crontab(), 'test-run');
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
        $config = Config::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => $settings]]);
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('stats')->willReturn(['worker_num' => 1]);
        $service = new BaseService(new ProcessRegistry(), $server, new TaskManager(), new Crontab(), 'test-run');
        $reply = $this->dispatch($service, 'serverStatus');
        self::assertTrue($reply->isSuccess());
        self::assertSame(['base64' => 'qlUA'], $reply->data['env']['package_eof']);
        self::assertSame('Closure', $reply->data['env']['dispatch_func']);
        self::assertSame('Closure', $reply->data['env']['package_length_func']);
        self::assertSame($settings, $config->getConf('MAIN_SERVER.SETTING'));
        self::assertSame($dispatch, $config->getConf('MAIN_SERVER.SETTING.dispatch_func'));
        self::assertSame($reply->data, json_decode(json_encode($reply->data, JSON_THROW_ON_ERROR), true));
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
        $service = new BaseService($registry, $server, new TaskManager(), new Crontab(), 'test-run');
        $reply = $this->dispatch($service, 'serverProcessPids');
        self::assertTrue($reply->isSuccess());
        self::assertSame(['masterPid' => 101, 'managerPid' => 202, 'pids' => [303, 404]], $reply->data);
        $rows['worker']['component'] = $rows['bridge']['component'] = null;
        self::assertSame($rows, $this->dispatch($service, 'processInfo')->data);
    }

    public function testBadInstanceOrExpiredRequestCannotDispatch(): void
    {
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::never())->method('getProcessInfoList');
        $service = new BaseService($registry, $this->createStub(Server::class), new TaskManager(), new Crontab(), 'test-run');
        foreach ([[], ['runId' => 'old'], ['runId' => 'test-run', 'expiresAt' => microtime(true) - 1],
            ['runId' => 'test-run', 'arguments' => 'bad']] as $args) {
            $response = new Package();
            $service->exec(Package::request('BaseService', $args + ['action' => 'processInfo']), $response);
            self::assertSame('error', $response->args['code']);
        }
    }

    public function testNoProcessControlActionsAreExposed(): void
    {
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::never())->method('getProcessInfoList');
        $service = new BaseService($registry, $this->createStub(Server::class), new TaskManager(), new Crontab(), 'test-run');
        foreach (['processTerminate', 'confirmBridgeExit', 'taskReload', 'crontabReload'] as $action) {
            self::assertSame('unknown Bridge action: ' . $action, $this->dispatch($service, $action)->message);
        }
    }

    public function testTaskStatusForwardsComponentRowsWithoutLookingUpProcesses(): void
    {
        $rows = [2 => ['pid' => 22, 'accepting' => 0, 'running' => 1, 'success' => 9, 'fail' => 2, 'startUpTime' => 1700000000]];
        $task = $this->createMock(TaskManager::class);
        $task->expects(self::once())->method('status')->willReturn($rows);
        $task->expects(self::never())->method('getConfig');
        $registry = $this->createMock(ProcessRegistry::class);
        $registry->expects(self::never())->method('getProcessInfo');
        $registry->expects(self::never())->method('getProcessInfoList');
        $service = new BaseService($registry, $this->createStub(Server::class), $task, new Crontab(), 'test-run');
        $reply = $this->dispatch($service, 'taskStatus');
        self::assertTrue($reply->isSuccess());
        self::assertSame($rows, $reply->data);
    }

    public function testCrontabActionsForwardOneJobAndReportRejectedRules(): void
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
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), $cron, 'test-run');
        $one = ['taskName' => 'one'];
        self::assertSame('error', $this->dispatch($service, 'stopCrontabRule', ['targets' => [$one]])->code);
        self::assertSame('error', $this->dispatch($service, 'stopCrontabRule', ['taskName' => 'missing'])->code);
        self::assertTrue($this->dispatch($service, 'stopCrontabRule', $one)->isSuccess());
        self::assertSame(1, $cron->schedulerTable()->get('one', 'needRestJobTimer'));
        self::assertSame(0, $cron->schedulerTable()->get('one', 'taskNextRunTime'));
        self::assertSame(1, $cron->schedulerTable()->get('one', 'isStop'));
        self::assertTrue($this->dispatch($service, 'resumeCrontabRule', $one)->isSuccess());
        self::assertSame(0, $cron->schedulerTable()->get('one', 'isStop'));
        $invalid = $this->dispatch($service, 'setCrontabRule', $one + ['taskRule' => 'invalid']);
        self::assertSame('error', $invalid->code);
        self::assertStringContainsString('invalid', $invalid->message);
        self::assertSame('* * * * *', $cron->schedulerTable()->get('one', 'taskRule'));
    }

    public function testRunNowForwardsSingleJobAndDistinguishesTimeout(): void
    {
        $cron = $this->createMock(Crontab::class);
        $cron->expects(self::exactly(4))->method('rightNow')->willReturnCallback(
            static fn (string $name): Response => match ($name) {
                'missing' => throw new CrontabException('missing job'),
                'timeout' => (new Response())->setStatus(Response::STATUS_PACKAGE_READ_TIMEOUT),
                'failed' => (new Response())->setStatus(Response::STATUS_JOB_EXEC_ERROR)->setMsg('job failed'),
                'done' => (new Response())->setStatus(Response::STATUS_OK),
            }
        );
        $service = new BaseService(new ProcessRegistry(), new Server('127.0.0.1', 0, SWOOLE_BASE), new TaskManager(), $cron, 'test-run');
        foreach (['missing' => 'error', 'timeout' => 'unknown', 'failed' => 'error', 'done' => 'ok'] as $name => $code) {
            $reply = $this->dispatch($service, 'runCrontabJobNow', ['taskName' => $name]);
            self::assertSame($code, $reply->code);
            self::assertNull($reply->data);
        }
    }
}
