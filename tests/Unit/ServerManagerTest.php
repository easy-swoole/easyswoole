<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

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
}
