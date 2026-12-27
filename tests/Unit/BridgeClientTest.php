<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Internal\Bridge\BridgeProcess;
use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Internal\Deadline;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionMethod;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BridgeClientTest extends FrameworkTestCase
{
    /** 使用实际 Unix Socket，服务端错误传回测试协程，结束后回收监听与文件。 */
    private function withServer(RuntimeInstance $instance, callable $handler, callable $operation, int $requests = 1): mixed
    {
        return (new BridgeClient($instance->root, $instance->mode))->run(function () use ($instance, $handler, $operation, $requests): mixed {
            $path = '/tmp/es-bridge-' . bin2hex(random_bytes(8)) . '.sock';
            $listener = new Socket(AF_UNIX, SOCK_STREAM);
            self::assertTrue($listener->bind($path));
            self::assertTrue($listener->listen());
            $instance->acquire();
            try {
                $instance->publish(['masterPid' => getmypid(), 'socketPath' => $path, 'pidFile' => $this->directory . '/server.pid']);
            } finally {
                $instance->release();
            }
            $done = new Channel(1);
            Coroutine::create(static function () use ($listener, $handler, $requests, $done): void {
                $error = null;
                try {
                    for ($index = 0; $index < $requests; $index++) {
                        $connection = $listener->accept(2);
                        if ($connection === false) {
                            throw new RuntimeException('test Bridge did not receive the expected connection');
                        }
                        try {
                            $handler($connection);
                        } finally {
                            $connection->close();
                        }
                    }
                } catch (Throwable $exception) {
                    $error = $exception;
                }
                $done->push([$error]);
            });
            try {
                return $operation();
            } finally {
                $result = $done->pop(3);
                $listener->close();
                unlink($path);
                self::assertIsArray($result, '测试服务端应结束处理');
                if ($result[0] !== null) {
                    throw $result[0];
                }
            }
        });
    }

    private function acceptor(RuntimeInstance $instance, Bridge $bridge, BaseService $service): callable
    {
        $process = new BridgeProcess($instance, $service, $bridge);
        return (new ReflectionMethod(BridgeProcess::class, 'onAccept'))->getClosure($process);
    }

    public function testFactoryUsesCurrentCoreModeAndExplicitModeWithoutMutatingExistingClients(): void
    {
        $core = Core::getInstance();
        $core->runMode('produce');
        $bridge = Bridge::getInstance();
        $current = $bridge->client();
        $explicit = $bridge->client('dev');
        $core->runMode('test');
        self::assertSame(RUNNING_ROOT, $current->root);
        self::assertSame('produce', $current->mode);
        self::assertSame('dev', $explicit->mode);
        self::assertSame('test', $bridge->client()->mode);
        self::assertNotSame($current, $bridge->client('produce'));
    }

    public function testBusinessRunIdIsPreservedAndExpectedRunIdIsCheckedSeparately(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $bridge = new Bridge();
        $calls = 0;
        $bridge->register('app.echo', static function (array $arguments) use (&$calls): BridgeReply {
            $calls++;
            return BridgeReply::success($arguments);
        });
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), function () use ($client, $instance, &$calls): void {
            $arguments = ['runId' => 'business-run', 'version' => 'business-version', 'timeout' => 99];
            $reply = $client->call('app.echo', $arguments);
            self::assertTrue($reply->isSuccess());
            self::assertSame($arguments, $reply->data);
            self::assertSame($instance->runId, $reply->runId);
            self::assertTrue($client->call('app.echo', $arguments, expectedRunId: $instance->runId)->isSuccess());
            $rejected = $client->call('app.echo', $arguments, expectedRunId: 'expired-run');
            self::assertFalse($rejected->isSuccess());
            self::assertSame('service instance changed or protocol version is unsupported', $rejected->message);
            self::assertSame(2, $calls);
        }, requests: 3);
    }

    public function testCustomControlLookingDataDoesNotTriggerBuiltInTermination(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $bridge = new Bridge();
        $data = [['deferred' => true, 'processId' => 'easyswoole.bridge', 'pid' => getmypid(), 'generation' => 1, 'signal' => SIGKILL]];
        $bridge->register('app.status', static fn (array $arguments): BridgeReply => BridgeReply::success($data));
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), static function () use ($client, $data): void {
            self::assertSame($data, $client->call('app.status')->data);
        });
    }

    public function testOnlyAcceptedBuiltInTerminationRunsAfterReply(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $bridge = new Bridge();
        $reply = BridgeReply::success([['deferred' => true]], 'termination accepted');
        $bridge->register('processTerminate', static fn (array $arguments): BridgeReply => $reply);
        $service = new class extends BaseService {
            public array $replies = [];
            public function __construct() {}
            public function afterReply(BridgeReply $reply): void { $this->replies[] = $reply; }
        };
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), static function () use ($client): void {
            self::assertFalse($client->call('processTerminate', expectedRunId: 'expired-run')->isSuccess());
            self::assertSame('termination accepted', $client->call('processTerminate')->message);
        }, requests: 2);
        self::assertSame([$reply], $service->replies);
    }

    public function testTerminationDoesNotRunWhenReplyCannotBeSentWithinBudget(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $bridge = new Bridge();
        $bridge->register('processTerminate', static function (array $arguments): BridgeReply {
            usleep(20000);
            return BridgeReply::success([['deferred' => true]]);
        });
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $accept = $this->acceptor($instance, $bridge, $service);
        $sendError = null;
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, static function (Socket $connection) use ($accept, &$sendError): void {
            try {
                $accept($connection);
            } catch (RuntimeException $error) {
                $sendError = $error;
            }
        }, static function () use ($client): void {
            try {
                $client->call('processTerminate', timeout: .005);
                self::fail('超时回复不应被当作成功');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('operation result is unknown', $error->getMessage());
            }
        });
        self::assertInstanceOf(RuntimeException::class, $sendError);
        self::assertSame('operation timed out', $sendError->getMessage());
    }

    public function testUnknownActionsAndHandlerExceptionsUseFailureReplies(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $bridge = new Bridge();
        $bridge->register('app.fail', static fn (array $arguments): BridgeReply => throw new RuntimeException('custom action failed'));
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), static function () use ($client): void {
            $unknown = $client->call('__construct');
            self::assertFalse($unknown->isSuccess());
            self::assertSame('unknown Bridge action: __construct', $unknown->message);
            $failure = $client->call('app.fail');
            self::assertFalse($failure->isSuccess());
            self::assertSame('custom action failed', $failure->message);
        }, requests: 2);
    }

    public function testClientUsesExplicitRootAndReadsNewSocketAndRunIdOnEveryCall(): void
    {
        // 与框架当前项目根目录不同，模拟独立管理程序。
        $client = new BridgeClient($this->directory, 'produce');
        foreach ([new RuntimeInstance($this->directory, 'produce'), new RuntimeInstance($this->directory, 'produce')] as $instance) {
            $this->withServer($instance, static function (Socket $connection) use ($instance): void {
                $request = Protocol::receive($connection, Deadline::after(1));
                self::assertSame($instance->runId, $request['runId']);
                self::assertSame('external.action', $request['action']);
                Protocol::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => ['raw' => '中文']], Deadline::after(1));
            }, static function () use ($client, $instance): void {
                $reply = $client->call('external.action');
                self::assertSame($instance->runId, $reply->runId);
                self::assertSame(['raw' => '中文'], $reply->data);
            });
        }
        self::assertFalse(class_exists(Core::class, false), '独立客户端不应加载 Core 或注册业务动作');
    }

    public static function commandGroups(): iterable
    {
        yield 'server' => ['server', 'status', 'serverStatus', ['env' => [], 'runtime' => []]];
        yield 'process' => ['process', 'show', 'processInfo', []];
        yield 'task' => ['task', 'show', 'taskStatus', []];
        yield 'crontab' => ['crontab', 'show', 'crontabInfo', []];
    }

    #[DataProvider('commandGroups')]
    public function testRepeatedCommandDispatchSelectsEachRequestedMode(string $group, string $action, string $bridgeAction, array $data): void
    {
        $runner = CommandRunner::getInstance();
        foreach (['dev', 'produce', 'dev'] as $mode) {
            $instance = new RuntimeInstance(RUNNING_ROOT, $mode);
            $this->withServer($instance, static function (Socket $connection) use ($bridgeAction, $instance, $data): void {
                $request = Protocol::receive($connection, Deadline::after(1));
                self::assertSame($bridgeAction, $request['action']);
                self::assertSame($instance->runId, $request['runId']);
                Protocol::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => $data], Deadline::after(1));
            }, static function () use ($runner, $group, $action, $mode): void {
                $result = $runner->dispatch([$group, $action, '--mode=' . $mode]);
                self::assertSame(0, $result->exitCode, $result->message ?? '');
            });
        }
        self::assertFalse(class_exists(Core::class, false), '查询命令不应初始化 Core');
    }

    public function testDisconnectAfterSendingDoesNotRetryAndReportsUnknownResult(): void
    {
        $instance = new RuntimeInstance(RUNNING_ROOT, 'dev');
        $received = 0;
        $client = new BridgeClient(RUNNING_ROOT, 'dev');
        $this->withServer($instance, static function (Socket $connection) use (&$received): void {
            Protocol::receive($connection, Deadline::after(1));
            $received++;
        }, static function () use ($client): void {
            try {
                $client->call('app.change');
                self::fail('发送后断连应报告结果未知');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('operation result is unknown', $error->getMessage());
            }
        });
        self::assertSame(1, $received);
    }

    public function testRunCreatesOrReusesCoroutineAndPropagatesErrors(): void
    {
        $client = new BridgeClient(sys_get_temp_dir(), 'dev');
        $cid = $client->run(fn () => Coroutine::getCid());
        self::assertGreaterThanOrEqual(0, $cid);
        self::assertTrue($client->run(fn () => $client->run(fn () => Coroutine::getCid()) === Coroutine::getCid()));
        $this->expectExceptionMessage('callback failed');
        $client->run(static fn () => throw new RuntimeException('callback failed'));
    }
}
