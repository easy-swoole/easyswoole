<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\EventRegister;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class EventRegisterTest extends TestCase
{
    public static function events(): iterable
    {
        foreach ((new ReflectionClass(EventRegister::class))->getConstants() as $name => $event) {
            yield $name => [$event];
        }
    }

    #[DataProvider('events')]
    public function testDeclaredEventsAcceptCallbacks(string $event): void
    {
        $register = new EventRegister();
        $callback = static fn () => 'called';
        self::assertSame($register, $register->set($event, $callback));
        self::assertSame([$callback], $register->get($event));
    }

    public function testNativeLifecycleAndWebSocketEventNames(): void
    {
        self::assertSame([
            'beforeShutdown', 'beforeReload', 'afterReload', 'disconnect', 'beforeHandshakeResponse',
        ], [
            EventRegister::onBeforeShutdown, EventRegister::onBeforeReload, EventRegister::onAfterReload,
            EventRegister::onDisconnect, EventRegister::onBeforeHandshakeResponse,
        ]);
        self::assertFalse(defined(EventRegister::class . '::onTimer'));
    }

    public function testUnknownEventsAreRejected(): void
    {
        $register = new EventRegister();
        foreach (['unknown', 'timer'] as $event) {
            self::assertFalse($register->set($event, static fn () => null));
            self::assertFalse($register->add($event, static fn () => null));
        }
        self::assertSame([], $register->all());
    }

    public function testSetReplacesAndAddAppendsInRegistrationOrder(): void
    {
        $register = new EventRegister();
        $first = static fn () => 'first';
        $second = static fn () => 'second';
        $register->set(EventRegister::onRequest, $first);
        $register->add(EventRegister::onRequest, $second);
        self::assertSame([$first, $second], $register->get(EventRegister::onRequest));
        $register->set(EventRegister::onRequest, $second);
        self::assertSame([$second], $register->get(EventRegister::onRequest));
    }
}
