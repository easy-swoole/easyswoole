<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;

final class ServerManagerTest extends FilesystemTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnknownServerTypeThrowsWithoutRequiringTrigger(): void
    {
        define('EASYSWOOLE_SERVER', 1);
        define('EASYSWOOLE_WEB_SERVER', 2);
        define('EASYSWOOLE_WEB_SOCKET_SERVER', 3);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown server type :999');
        (new ServerManager())->createSwooleServer(0, 999, '127.0.0.1');
    }

    public function testInitialStateAndUnknownSubServer(): void
    {
        $manager = new ServerManager();
        self::assertFalse($manager->isStart());
        self::assertFalse($manager->isDaemonize());
        self::assertInstanceOf(EventRegister::class, $manager->getEventRegister());
        self::assertSame($manager->getEventRegister(), $manager->getEventRegister());
        self::assertNull($manager->getEventRegister('unknown'));
        self::assertNull($manager->getSwooleServer('unknown'));
    }

    #[TestWith([true, null])]
    #[TestWith([false, 'Failed to start Swoole server'])]
    #[TestWith([null, 'native start failed'])]
    public function testNativeStartResetsStateAndReleasesInstanceLock(?bool $result, ?string $expectedError): void
    {
        $manager = new ServerManager();
        $instance = new RuntimeInstance($this->directory, 'dev');
        $instance->acquire();
        $manager->setRuntimeInstance($instance);
        $server = $this->createMock(Server::class);
        $server->expects(self::once())->method('start')->willReturnCallback(static function () use ($manager, $instance, $result): bool {
            self::assertTrue($manager->isStart());
            self::assertTrue($instance->isOccupied());
            return $result ?? throw new RuntimeException('native start failed');
        });
        (new ReflectionProperty(ServerManager::class, 'swooleServer'))->setValue($manager, $server);
        if ($expectedError !== null) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($expectedError);
        }
        try {
            $manager->start();
        } finally {
            self::assertFalse($manager->isStart());
            self::assertFalse($instance->isOccupied());
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeclaredEventsBindToNativeServerAndPreserveCallbackOrder(): void
    {
        // 生命周期事件无法通过端口 getCallback 读取，原生 on 接受后才记录最终回调。
        $server = new class('127.0.0.1', 0, SWOOLE_PROCESS) extends WebSocketServer {
            public array $callbacks = [];
            public function on(string $event_name, callable $callback): bool
            {
                $accepted = parent::on($event_name, $callback);
                if ($accepted) {
                    $this->callbacks[$event_name] = $callback;
                }
                return $accepted;
            }
            public function start(): bool { return true; }
        };
        $manager = new ServerManager();
        (new ReflectionProperty(ServerManager::class, 'swooleServer'))->setValue($manager, $server);
        $register = $manager->getEventRegister();
        $events = (new ReflectionClass(EventRegister::class))->getConstants();
        $calls = [];
        foreach ($events as $event) {
            $register->set($event, static function (): void { self::fail('被 set 替换的回调不应执行'); });
            $register->add($event, static function (): void { self::fail('set 应替换整个回调列表'); });
            $register->set($event, static function (...$arguments) use ($event, &$calls): bool {
                $calls[] = [$event, 'first', $arguments];
                return false;
            });
            $register->add($event, static function (...$arguments) use ($event, &$calls): void {
                $calls[] = [$event, 'second', $arguments];
            });
        }
        $manager->start();
        $payload = new stdClass();
        $expected = [];
        foreach ($events as $event) {
            $callback = $server->callbacks[$event] ?? null;
            self::assertIsCallable($callback, $event);
            $callback($server, $payload, 7);
            $expected[] = [$event, 'first', [$server, $payload, 7]];
            $expected[] = [$event, 'second', [$server, $payload, 7]];
        }
        self::assertSame($expected, $calls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([[]])]
    #[TestWith([['open_http_protocol' => true]])]
    public function testOccupiedPortThrowsBeforeRegisteringListener(array $setting): void
    {
        define('EASYSWOOLE_SERVER', 1);
        $manager = new ServerManager();
        $manager->createSwooleServer(0, EASYSWOOLE_SERVER, '127.0.0.1', ['log_file' => $this->directory . '/swoole.log']);

        // 持有系统分配的端口，确保附属监听发生真实的地址冲突。
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        try {
            $manager->addServer('rpc', $port, SWOOLE_TCP, '127.0.0.1', $setting);
        } catch (RuntimeException $error) {
            self::assertGreaterThan(0, $error->getCode());
            self::assertSame(
                "Failed to listen on 127.0.0.1:{$port} for server 'rpc': " . swoole_strerror($error->getCode()),
                $error->getMessage()
            );
            self::assertNull($manager->getSwooleServer('rpc'));
            self::assertNull($manager->getEventRegister('rpc'));
            return;
        } finally {
            fclose($socket);
        }
        self::fail('附属监听失败时应立即抛出异常');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNamedListenersKeepTheirOwnPortsAndEventRegisters(): void
    {
        $server = new class('127.0.0.1', 0, SWOOLE_PROCESS) extends Server {
            public function start(): bool { return true; }
        };
        $manager = new ServerManager();
        (new ReflectionProperty(ServerManager::class, 'swooleServer'))->setValue($manager, $server);
        $main = $manager->getEventRegister();
        $rpc = $manager->addServer('rpc', 0, SWOOLE_TCP, '127.0.0.1');
        $rpcPort = $manager->getSwooleServer('rpc');
        $metrics = $manager->addServer('metrics', 0, SWOOLE_TCP, '127.0.0.1');
        $metricsPort = $manager->getSwooleServer('metrics');

        self::assertSame($server, $manager->getSwooleServer());
        self::assertSame($main, $manager->getEventRegister());
        self::assertSame($rpc, $manager->getEventRegister('rpc'));
        self::assertSame($metrics, $manager->getEventRegister('metrics'));
        self::assertSame($rpcPort, $manager->getSwooleServer('rpc'));
        self::assertNotSame($rpcPort, $metricsPort);

        // 两个附属端口监听同一事件，按相反顺序触发，确认回调没有串到其他端口。
        $calls = [];
        $rpc->set(EventRegister::onReceive, static function () use (&$calls): void { $calls[] = 'rpc'; });
        $metrics->set(EventRegister::onReceive, static function () use (&$calls): void { $calls[] = 'metrics'; });
        $manager->start();
        $metricsPort->getCallback(EventRegister::onReceive)();
        $rpcPort->getCallback(EventRegister::onReceive)();
        self::assertSame(['metrics', 'rpc'], $calls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAdditionalWebSocketListenerBindsItsOwnCallbacks(): void
    {
        $server = new class('127.0.0.1', 0, SWOOLE_PROCESS) extends WebSocketServer {
            public function start(): bool { return true; }
        };
        $manager = new ServerManager();
        (new ReflectionProperty(ServerManager::class, 'swooleServer'))->setValue($manager, $server);
        $listener = $manager->addServer('websocket', 0, SWOOLE_TCP, '127.0.0.1', ['open_websocket_protocol' => true]);
        $calls = [];
        foreach ([EventRegister::onDisconnect, EventRegister::onBeforeHandshakeResponse] as $event) {
            $manager->getEventRegister()->set($event, static function (): void {
                self::fail('附属监听不应调用主监听的同名回调');
            });
            $listener->set($event, static function (): void { self::fail('被替换的附属监听回调不应执行'); });
            $listener->set($event, static function (...$arguments) use ($event, &$calls): void {
                $calls[] = [$event, 'first', $arguments];
            });
            $listener->add($event, static function (...$arguments) use ($event, &$calls): void {
                $calls[] = [$event, 'second', $arguments];
            });
        }
        $manager->start();
        $port = $manager->getSwooleServer('websocket');
        $payload = new stdClass();
        $expected = [];
        foreach ([EventRegister::onDisconnect, EventRegister::onBeforeHandshakeResponse] as $event) {
            $callback = $port->getCallback($event);
            self::assertIsCallable($callback, $event);
            $callback($server, $payload);
            $expected[] = [$event, 'first', [$server, $payload]];
            $expected[] = [$event, 'second', [$server, $payload]];
        }
        self::assertSame($expected, $calls);
    }
}
