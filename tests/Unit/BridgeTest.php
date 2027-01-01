<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Package;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BridgeTest extends FilesystemTestCase
{
    private function command(string $name): CommandInterface
    {
        return new class($name) implements CommandInterface {
            public function __construct(private string $name) {}
            public function commandName(): string { return $this->name; }
            public function exec(Package $request, Package $responsePackage): void {}
        };
    }

    public function testBootstrapRegistrationDoesNotInitializeCoreOrProcessResources(): void
    {
        $command = $this->command('app.stats');
        Bridge::getInstance()->getCommandContainer()->set($command);
        self::assertSame($command, Bridge::getInstance()->getCommandContainer()->get('APP.STATS'));
        self::assertFalse(class_exists(Core::class, false));
        self::assertFalse(class_exists(ProcessRegistry::class, false));
        self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
    }

    public function testReservedNameCannotSilentlyReplaceAnApplicationCommand(): void
    {
        $bridge = new Bridge();
        $command = $this->command('BASEservice');
        $bridge->getCommandContainer()->set($command);
        try {
            $bridge->attachRegistry(new ProcessRegistry(), new RuntimeInstance('/tmp', 'dev'));
            self::fail('应拒绝同名命令');
        } catch (LogicException $error) {
            self::assertStringContainsString('reserved', $error->getMessage());
        }
        self::assertSame($command, $bridge->getCommandContainer()->get(BaseService::NAME));
    }

    public function testAssemblyUsesFinalNameAndPublishesRegisteredSocket(): void
    {
        $this->createProjectRoots();
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        $bridge = new Bridge();
        Core::getInstance()->runMode('produce');
        Config::getInstance()->load(['SERVER_NAME' => 'CustomApp']);
        ServerManager::getInstance()->createSwooleServer(0, EASYSWOOLE_SERVER, '127.0.0.1', [], SWOOLE_BASE);
        $registry = new ProcessRegistry();
        $path = $bridge->attachRegistry($registry, new RuntimeInstance('/tmp/', 'produce'));
        self::assertSame('/tmp/CustomApp.produce.Bridge.sock', $path);
        self::assertSame($path, $registry->getProcess('CustomApp.produce.Bridge')->getConfig()->getSocketFile());
        self::assertInstanceOf(BaseService::class, $bridge->getCommandContainer()->get('BaseService'));
    }

    public function testComponentRejectsOversizedSocketPathBeforeRegistration(): void
    {
        Config::getInstance()->load(['SERVER_NAME' => 'CustomApp']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('socketFile');
        (new Bridge())->attachRegistry(new ProcessRegistry(), new RuntimeInstance('/' . str_repeat('中', 40), 'dev'));
    }
}
