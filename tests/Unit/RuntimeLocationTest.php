<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RuntimeLocationTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
    }

    public static function configLocations(): iterable
    {
        yield '应用根回退' => [['app'], 'app'];
        yield '运行根优先' => [['runtime'], 'runtime'];
        yield '两边都有时读取运行根' => [['app', 'runtime'], 'runtime'];
    }

    #[DataProvider('configLocations')]
    public function testModeConfigResolvesExternalDirectoryWithoutInitializingApplication(array $locations, string $expected): void
    {
        foreach ($locations as $location) {
            $directory = $this->directory . '/external-' . $location;
            $this->fixture($location . '/produce.php', '<?php return ["TEMP_DIR" => ' . var_export($directory . '/', true) . '];');
        }
        foreach (['app', 'runtime'] as $location) {
            $this->fixture($location . '/EasySwooleEvent.php', '<?php throw new RuntimeException("事件不应加载");');
        }
        Config::getInstance()->load(['TEMP_DIR' => '/existing/application', 'keep' => true]);
        $config = new Config();
        self::assertTrue($config->loadMode('produce'));
        self::assertSame($this->directory . '/external-' . $expected, $config->tempDir());
        self::assertSame(['TEMP_DIR' => '/existing/application', 'keep' => true], Config::getInstance()->toArray());
        self::assertDirectoryDoesNotExist($config->tempDir());
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Log');
        self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
        self::assertFalse(class_exists(Core::class, false));
        self::assertFalse(class_exists(ProcessRegistry::class, false));
    }

    public function testDefaultTempDirectoryDoesNotRequireWriteAccessOrAnEventFile(): void
    {
        $this->fixture('runtime/dev.php', '<?php return [];');
        chmod(RUNNING_ROOT, 0555);
        try {
            $config = new Config();
            self::assertTrue($config->loadMode('dev'));
            self::assertSame(RUNNING_ROOT . '/Temp', $config->tempDir());
            self::assertDirectoryDoesNotExist($config->tempDir());
        } finally {
            chmod(RUNNING_ROOT, 0700);
        }
    }

    public static function managementCommands(): iterable
    {
        yield 'server status' => [['server', 'status']];
        yield 'server stop' => [['server', 'stop']];
        yield 'server reload' => [['server', 'reload']];
        yield 'server restart' => [['server', 'restart']];
        yield 'process show' => [['process', 'show']];
        yield 'task show' => [['task', 'show']];
        yield 'crontab show' => [['crontab', 'show']];
    }

    #[DataProvider('managementCommands')]
    public function testManagementReadsConfigButDoesNotCreateMissingRuntimeDirectories(array $arguments): void
    {
        $directory = $this->directory . '/external';
        $this->fixture('runtime/dev.php', '<?php return ["TEMP_DIR" => ' . var_export($directory, true) . '];');
        $this->fixture('runtime/EasySwooleEvent.php', '<?php throw new RuntimeException("事件不应加载");');
        $result = (new CommandRunner())->dispatch($arguments);
        self::assertSame(1, $result->exitCode);
        self::assertSame('runtime information is unavailable for mode dev', $result->message);
        self::assertDirectoryDoesNotExist($directory);
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Log');
        self::assertFalse(class_exists(Core::class, false));
        self::assertFalse(class_exists(ProcessRegistry::class, false));
        self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
        self::assertSame([], Config::getInstance()->toArray());
    }

    public function testHelpAndInvalidInputDoNotReadModeConfiguration(): void
    {
        $this->fixture('runtime/dev.php', '<?php throw new RuntimeException("配置不应加载");');
        $runner = new CommandRunner();
        foreach ([[], ['server'], ['server', 'stop', '--help'], ['process', 'show', '--help']] as $arguments) {
            self::assertSame(0, $runner->dispatch($arguments)->exitCode);
        }
        self::assertSame(2, $runner->dispatch(['server', 'stop', '--timeout=0'])->exitCode);
        self::assertFalse(class_exists(Core::class, false));
        self::assertSame([], Config::getInstance()->toArray());
    }
}
