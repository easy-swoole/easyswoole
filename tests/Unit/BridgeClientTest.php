<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Terminal;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Internal\Bridge\BridgeProcess;
use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Internal\Deadline;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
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
        return (new BridgeClient($instance->tempDir, $instance->mode))->run(function () use ($instance, $handler, $operation, $requests): mixed {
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
        $this->fixture('runtime/dev.php', '<?php return ["TEMP_DIR" => ' . var_export($this->directory . '/external', true) . '];');
        $this->fixture('runtime/produce.php', '<?php return [];');
        $core = Core::getInstance();
        $core->runMode('produce');
        Config::getInstance()->setConf('TEMP_DIR', '/not-the-running-directory');
        $bridge = Bridge::getInstance();
        $current = $bridge->client();
        $explicit = $bridge->client('dev');
        $core->runMode('test');
        self::assertSame(EASYSWOOLE_TEMP_DIR, $current->tempDir);
        self::assertSame($this->directory . '/external', $explicit->tempDir);
        self::assertSame('produce', $current->mode);
        self::assertSame('dev', $explicit->mode);
        self::assertSame('test', $bridge->client()->mode);
        self::assertNotSame($current, $bridge->client('produce'));
    }

    public function testExplicitModeRejectsNonArrayConfiguration(): void
    {
        $file = $this->fixture('runtime/produce.php', '<?php return false;');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Invalid configuration file: {$file}");
        Bridge::getInstance()->client('produce');
    }

    public function testBusinessRunIdIsPreservedAndExpectedRunIdIsCheckedSeparately(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $calls = 0;
        $bridge->register('app.echo', static function (array $arguments) use (&$calls): BridgeReply {
            $calls++;
            return BridgeReply::success($arguments);
        });
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), function () use ($client, $instance, &$calls): void {
            $arguments = ['runId' => 'business-run', 'version' => 'business-version', 'timeout' => 99,
                'binary' => "\0\xAA\xFF", 'nested' => ['bytes' => "\r\n\0"]];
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
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $data = [['deferred' => true, 'processId' => 'easyswoole.bridge', 'pid' => getmypid(), 'generation' => 1, 'signal' => SIGKILL]];
        $bridge->register('app.status', static fn (array $arguments): BridgeReply => BridgeReply::success($data));
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), static function () use ($client, $data): void {
            self::assertSame($data, $client->call('app.status')->data);
        });
    }

    public function testOnlyAcceptedBuiltInTerminationRunsAfterReply(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $reply = BridgeReply::success([['deferred' => true]], 'termination accepted');
        $bridge->register('processTerminate', static fn (array $arguments): BridgeReply => $reply);
        $service = new class extends BaseService {
            public array $replies = [];
            public function __construct() {}
            public function afterReply(BridgeReply $reply): void { $this->replies[] = $reply; }
        };
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $this->withServer($instance, $this->acceptor($instance, $bridge, $service), static function () use ($client): void {
            self::assertFalse($client->call('processTerminate', expectedRunId: 'expired-run')->isSuccess());
            self::assertSame('termination accepted', $client->call('processTerminate')->message);
        }, requests: 2);
        self::assertSame([$reply], $service->replies);
    }

    public function testRequestExpiringDuringReceiveDoesNotDispatchAction(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $calls = 0;
        $bridge->register('app.change', static function (array $arguments) use (&$calls): BridgeReply {
            ++$calls;
            return BridgeReply::success();
        });
        $accept = $this->acceptor($instance, $bridge, $this->createStub(BaseService::class));
        $payload = serialize([
            'version' => RuntimeInstance::PROTOCOL_VERSION, 'runId' => $instance->runId,
            'action' => 'app.change', 'arguments' => [], 'timeout' => .005,
        ]);
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $client->run(static function () use ($accept, $payload): void {
            [$server, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
            // 先发送长度头，等请求时限耗尽后再补齐正文。
            $peer->sendAll(pack('N', strlen($payload)));
            Coroutine::create(static function () use ($peer, $payload): void {
                Coroutine::sleep(.02);
                $peer->sendAll($payload);
            });
            try {
                $accept($server);
                self::fail('接收期间过期的请求应被拒绝');
            } catch (RuntimeException $error) {
                self::assertSame('operation timed out', $error->getMessage());
            }
        });
        self::assertSame(0, $calls, '请求过期后不应开始执行动作');
    }

    public function testTerminationDoesNotRunWhenReplyCannotBeSentWithinBudget(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $bridge->register('processTerminate', static function (array $arguments): BridgeReply {
            usleep(20000);
            return BridgeReply::success([['deferred' => true]]);
        });
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $accept = $this->acceptor($instance, $bridge, $service);
        $sendError = null;
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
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
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $bridge = new Bridge();
        $bridge->register('app.fail', static fn (array $arguments): BridgeReply => throw new RuntimeException('custom action failed'));
        $service = $this->createMock(BaseService::class);
        $service->expects(self::never())->method('afterReply');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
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
    public function testReusedManagementCommandUsesCurrentInitializedMode(string $group, string $action, string $bridgeAction, array $data): void
    {
        $this->fixture('runtime/dev.php', '<?php return [];');
        $this->fixture('runtime/produce.php', '<?php return ["TEMP_DIR" => RUNNING_ROOT . "/unused"];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {
                    Config::getInstance()->setConf('TEMP_DIR', dirname(RUNNING_ROOT) . '/temp');
                }
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $runner = new CommandRunner();
        foreach (['produce', 'dev'] as $mode) {
            $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $mode);
            $this->withServer($instance, static function (Socket $connection) use ($bridgeAction, $instance, $data): void {
                $request = Protocol::receive($connection, Deadline::after(1));
                self::assertSame($bridgeAction, $request['action']);
                self::assertSame($instance->runId, $request['runId']);
                Protocol::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => $data], Deadline::after(1));
            }, static function () use ($runner, $group, $action, $mode): void {
                $result = $runner->dispatch([$group, $action, '--mode=' . $mode]);
                restore_error_handler();
                self::assertSame(0, $result->exitCode, $result->message ?? '');
                self::assertSame(EASYSWOOLE_TEMP_DIR, Config::getInstance()->tempDir());
            });
        }
    }

    public function testForceStopDoesNotReusePreviousStatusModeClient(): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        // 直接复用同一个命令对象，模拟根目录相同、模式不同的已初始化环境。
        $runner = new Application();
        $runner->addCommand(new ServerCommand(server: $service));
        foreach ([['dev', false], ['produce', true], ['dev', true]] as [$mode, $force]) {
            Core::getInstance()->runMode($mode);
            $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $mode);
            $this->withServer($instance, static function (Socket $connection) use ($instance, $force): void {
                $request = Protocol::receive($connection, Deadline::after(1));
                self::assertSame($force ? 'serverProcessInfo' : 'serverStatus', $request['action']);
                self::assertSame($instance->runId, $request['runId']);
                $data = $force ? ['masterPid' => getmypid(), 'managerPid' => 0, 'processes' => []]
                    : ['env' => [], 'runtime' => []];
                Protocol::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => $data], Deadline::after(1));
            }, static function () use ($runner, $mode, $force): void {
                $result = $runner->dispatch(['server', $force ? 'stop' : 'status', '--mode=' . $mode, ...($force ? ['--force'] : [])]);
                self::assertSame(0, $result->exitCode, $result->message);
            });
        }
        self::assertSame([[getmypid(), SIGKILL], [getmypid(), SIGKILL]], $service->signals);
    }

    public function testDisconnectAfterSendingDoesNotRetryAndReportsUnknownResult(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $received = 0;
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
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

    public function testWatchLoadsConfigurationAndInitializesOnlyOnceAcrossFrames(): void
    {
        $directory = EASYSWOOLE_TEMP_DIR;
        $reads = $this->directory . '/config-reads';
        $this->fixture('runtime/dev.php', '<?php file_put_contents(' . var_export($reads, true)
            . ', "read\\n", FILE_APPEND); return ["TEMP_DIR" => ' . var_export($directory, true) . '];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {
                    file_put_contents(RUNNING_ROOT . '/events', 'initialize', FILE_APPEND);
                }
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $instance = new RuntimeInstance($directory, 'dev');
        $runner = new CommandRunner();
        $frames = 0;
        $handler = static function (Socket $connection) use ($instance, &$frames): void {
            Protocol::receive($connection, Deadline::after(1));
            Protocol::send($connection, [
                'code' => ++$frames === 1 ? 'ok' : 'error', 'message' => 'watch complete',
                'data' => ['env' => [], 'runtime' => []], 'runId' => $instance->runId,
            ], Deadline::after(1));
        };
        $terminal = new class extends Terminal {
            private float $time = 0;
            public function open(): void {}
            public function close(): void {}
            public function dimensions(): array { return [24, 80]; }
            public function frame(string $text): void {}
            public function now(): float { return $this->time; }
            public function wait(float $seconds): bool { $this->time += max(.01, $seconds); return false; }
        };
        $this->withServer($instance, $handler, static function () use ($runner, $terminal): void {
            $result = $runner->dispatch(['server', 'status', '--watch=.01'], new Console(terminal: $terminal));
            restore_error_handler();
            self::assertSame(1, $result->exitCode);
            self::assertSame('watch complete', $result->message);
        }, requests: 2);
        self::assertSame(1, substr_count(file_get_contents($reads), 'read'));
        self::assertSame('initialize', file_get_contents(RUNNING_ROOT . '/events'));
        self::assertSame(2, $frames);
    }
}
