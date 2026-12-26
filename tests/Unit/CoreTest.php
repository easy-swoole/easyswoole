<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\Process\ProcessRegistry as ComponentProcessRegistry;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CoreTest extends FrameworkTestCase
{
    public function testNativeTaskConfigurationIsRejectedBeforeCreatingServiceResources(): void
    {
        Config::getInstance()->setConf('MAIN_SERVER', ['SETTING' => ['task_worker_num' => 0]]);
        $this->expectExceptionMessage('MAIN_SERVER.SETTING.task_worker_num is not supported');
        Core::getInstance()->createServer();
    }

    public function testFrameworkRegistryAndComponentRegistryAreSamePublicType(): void
    {
        self::assertSame(ProcessRegistry::getInstance(), ProcessRegistry::getInstance());
        self::assertInstanceOf(ComponentProcessRegistry::class, ProcessRegistry::getInstance());
        self::assertSame([], ProcessRegistry::getInstance()->getProcessInfoList());
    }
    public function testApplicationCanReplaceAllFrameworkDefaultEvents(): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static array $callbacks = [];
                public static function mainServerCreate($register): void {
                    foreach (['start', 'shutdown', 'workerStart', 'workerStop', 'workerExit', 'managerStart', 'managerStop', 'request'] as $event) {
                        self::$callbacks[$event] = static function (): void {};
                        $register->set($event, self::$callbacks[$event]);
                    }
                }
            }
            PHP);
        $core = Core::getInstance();
        Config::getInstance()->setConf('MAIN_SERVER', [
            'PORT' => 0, 'SERVER_TYPE' => EASYSWOOLE_WEB_SERVER, 'LISTEN_ADDRESS' => '127.0.0.1',
            'SETTING' => ['worker_num' => 1], 'RUN_MODEL' => SWOOLE_PROCESS, 'SOCK_TYPE' => SWOOLE_TCP,
            'TASK' => ['workerNum' => 1],
        ]);
        $core->createServer();
        $register = ServerManager::getInstance()->getEventRegister();
        foreach (EasySwooleEvent::$callbacks as $event => $callback) {
            self::assertSame([$callback], $register->get($event), $event);
        }
        self::assertFalse(class_exists(Dispatcher::class, false));
    }

}
