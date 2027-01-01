<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Bridge\BridgeStatus;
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
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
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

    /** 独立读取标准帧，避免测试与组件共用编解码实现。 */
    private static function receive(Socket $connection): array
    {
        $length = unpack('N', $connection->recvAll(4, 1))[1];
        $packet = json_decode($connection->recvAll($length, 1), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('BaseService', $packet['command']);
        self::assertGreaterThan(0, $packet['args']['expiresAt']);
        return $packet['args'];
    }

    private static function send(Socket $connection, array $args, string $status = 'SUCCESS'): void
    {
        $payload = json_encode(['status' => $status, 'args' => $args, 'msg' => null], JSON_THROW_ON_ERROR);
        $connection->sendAll(pack('N', strlen($payload)) . $payload, 1);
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

    public function testBusinessArgumentsAndSelectionIdentityAreSeparate(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $arguments = ['runId' => 'business', 'expiresAt' => 42];
        $this->withServer($instance, static function (Socket $connection) use ($instance, $arguments): void {
            $request = self::receive($connection);
            self::assertSame('old', $request['runId']);
            self::assertSame($arguments, $request['arguments']);
            self::send($connection, ['code' => 'error', 'runId' => $instance->runId, 'message' => 'service instance changed']);
        }, static function () use ($client, $arguments): void {
            $reply = $client->call('processInfo', $arguments, expectedRunId: 'old');
            self::assertFalse($reply->isSuccess());
            self::assertSame('service instance changed', $reply->message);
        });
    }

    public function testServerStatusRestoresBinaryDelimiter(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $this->withServer($instance, static function (Socket $connection) use ($instance): void {
            self::receive($connection);
            self::send($connection, ['code' => 'ok', 'runId' => $instance->runId,
                'data' => ['env' => ['package_eof' => ['base64' => 'qlUA']]]]);
        }, static function () use ($client): void {
            self::assertSame("\xAA\x55\0", $client->call('serverStatus')->data['env']['package_eof']);
        });
    }

    public function testInvalidAndUncertainResponsesNeverReportSuccess(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        foreach (['SUCCESS', 'COMMAND_EXEC_ERROR', 'INVALID_PACKAGE'] as $status) {
            $this->withServer($instance, static function (Socket $connection) use ($status): void {
                self::receive($connection);
                self::send($connection, ['code' => 'ok', 'runId' => 'other'], $status);
            }, static function () use ($client): void {
                try {
                    $client->call('processInfo');
                    self::fail('不能接受非本实例或无法确认的结果');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('operation result is unknown', $error->getMessage());
                }
            });
        }
    }

    public function testCustomCommandUsesComponentPackageDirectly(): void
    {
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev');
        $client = new BridgeClient(EASYSWOOLE_TEMP_DIR, 'dev');
        $this->withServer($instance, static function (Socket $connection): void {
            $length = unpack('N', $connection->recvAll(4, 1))[1];
            $request = json_decode($connection->recvAll($length, 1), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['command' => 'app.stats', 'args' => ['runId' => 'business']], $request);
            self::send($connection, ['deferred' => true, 'pid' => getmypid(), 'signal' => SIGKILL]);
        }, static function () use ($client): void {
            $reply = $client->callCommand('app.stats', ['runId' => 'business']);
            self::assertSame(BridgeStatus::SUCCESS, $reply->status);
            self::assertTrue($reply->args['deferred']);
        });
    }

    public function testClientUsesExplicitRootAndReadsNewSocketAndRunIdOnEveryCall(): void
    {
        // 与框架当前项目根目录不同，模拟独立管理程序。
        $client = new BridgeClient($this->directory, 'produce');
        foreach ([new RuntimeInstance($this->directory, 'produce'), new RuntimeInstance($this->directory, 'produce')] as $instance) {
            $this->withServer($instance, static function (Socket $connection) use ($instance): void {
                $request = self::receive($connection);
                self::assertSame($instance->runId, $request['runId']);
                self::assertSame('external.action', $request['action']);
                self::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => ['raw' => '中文']]);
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
        foreach (['produce', 'dev', '0'] as $mode) {
            yield "server $mode" => ['server', 'status', 'serverStatus', ['env' => [], 'runtime' => []], $mode];
            yield "process $mode" => ['process', 'show', 'processInfo', [], $mode];
            yield "task $mode" => ['task', 'show', 'taskStatus', [], $mode];
            yield "crontab $mode" => ['crontab', 'show', 'crontabInfo', [], $mode];
        }
    }

    #[DataProvider('commandGroups')]
    public function testManagementCommandUsesInitializedMode(
        string $group, string $action, string $bridgeAction, array $data, string $mode
    ): void {
        $this->fixture('runtime/dev.php', '<?php return [];');
        $this->fixture("runtime/$mode.php", '<?php return ["TEMP_DIR" => RUNNING_ROOT . "/unused"];');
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
        $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $mode);
        $this->withServer($instance, static function (Socket $connection) use ($bridgeAction, $instance, $data): void {
            $request = self::receive($connection);
            self::assertSame($bridgeAction, $request['action']);
            self::assertSame($instance->runId, $request['runId']);
            self::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => $data]);
        }, static function () use ($group, $action, $mode): void {
            $result = (new CommandRunner())->dispatch([$group, $action, '--mode=' . $mode]);
            restore_error_handler();
            self::assertSame(0, $result->exitCode, $result->message ?? '');
            self::assertSame(EASYSWOOLE_TEMP_DIR, Config::getInstance()->tempDir());
        });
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
                $request = self::receive($connection);
                self::assertSame($force ? 'serverProcessPids' : 'serverStatus', $request['action']);
                self::assertSame($instance->runId, $request['runId']);
                $data = $force ? ['masterPid' => getmypid(), 'managerPid' => 0, 'pids' => []]
                    : ['env' => [], 'runtime' => []];
                self::send($connection, ['code' => 'ok', 'runId' => $instance->runId, 'data' => $data]);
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
            self::receive($connection);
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
            self::receive($connection);
            self::send($connection, [
                'code' => ++$frames === 1 ? 'ok' : 'error', 'message' => 'watch complete',
                'data' => ['env' => [], 'runtime' => []], 'runId' => $instance->runId,
            ]);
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
