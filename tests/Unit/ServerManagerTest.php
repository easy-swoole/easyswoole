<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use stdClass;
use Swoole\WebSocket\Server as WebSocketServer;

final class ServerManagerTest extends TestCase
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
