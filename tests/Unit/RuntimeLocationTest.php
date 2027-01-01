<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use InvalidArgumentException;
use LogicException;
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

    public function testPresetModeIsRetainedAndBecomesReadOnlyOnInitialization(): void
    {
        $this->fixture('runtime/0.php', '<?php return [];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {}
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $core = Core::getInstance();
        self::assertSame('dev', $core->runMode());
        self::assertSame('00', $core->runMode('00'));
        self::assertSame('0', $core->runMode('0'));
        $core->initialize();
        restore_error_handler();

        self::assertSame('0', $core->runMode(null));
        self::assertSame(EASYSWOOLE_TEMP_DIR . '/0.pid', Config::getInstance()->getConf('MAIN_SERVER.SETTING.pid_file'));
        self::assertSame(EASYSWOOLE_LOG_DIR . '/0.swoole.log', Config::getInstance()->getConf('MAIN_SERVER.SETTING.log_file'));
        foreach (['dev', '0'] as $mode) {
            try {
                $core->runMode($mode);
                self::fail('初始化后应拒绝任何模式写入');
            } catch (LogicException $error) {
                self::assertSame('Run mode cannot be changed after initialization begins.', $error->getMessage());
            }
            self::assertSame('0', $core->runMode());
        }
        $this->expectException(LogicException::class);
        $core->initialize();
    }

    public static function modeChangeStages(): iterable
    {
        yield '加载配置文件' => [true];
        yield '应用初始化事件' => [false];
    }

    #[DataProvider('modeChangeStages')]
    public function testModeIsFixedBeforeLoadingConfigAndStaysFixedOnFailure(bool $duringConfig): void
    {
        $this->fixture('runtime/produce.php', $duringConfig ? <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Core;
            Core::getInstance()->runMode('dev');
            return [];
            PHP : '<?php return [];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static bool $called = false;
                public static function initialize(): void {
                    self::$called = true;
                    Core::getInstance()->runMode('dev');
                }
            }
            PHP);
        $core = Core::getInstance();
        try {
            $core->initialize('produce');
            self::fail('初始化期间不允许切换模式');
        } catch (LogicException $error) {
            self::assertSame('Run mode cannot be changed after initialization begins.', $error->getMessage());
        }
        self::assertSame(!$duringConfig, EasySwooleEvent::$called);
        self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
        self::assertSame('produce', $core->runMode());
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Core initialization has already started.');
        $core->initialize('dev');
    }

    public function testSecondRuntimeCommandCannotLoadAnotherMode(): void
    {
        $this->fixture('runtime/produce.php', '<?php return [];');
        $this->fixture('runtime/dev.php', '<?php throw new RuntimeException("Unexpected configuration load");');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {}
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $runner = new CommandRunner();
        $first = $runner->dispatch(['server', 'status', '--mode=produce']);
        restore_error_handler();
        self::assertSame('runtime information is unavailable for mode produce', $first->message);
        $second = $runner->dispatch(['server', 'status', '--mode=dev']);
        self::assertSame(1, $second->exitCode);
        self::assertSame('Core initialization has already started.', $second->message);
        self::assertSame('produce', Core::getInstance()->runMode());
        self::assertSame(0, $runner->dispatch(['server', 'status', '--help'])->exitCode);
    }

    public static function invalidModes(): iterable
    {
        yield '纯空白' => [" \t "];
        yield '目录路径' => ['../dev'];
        yield '空字节' => ["de\0v"];
    }

    #[DataProvider('invalidModes')]
    public function testConfigRejectsInvalidModeBeforeLookingUpFile(string $mode): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid run mode');
        (new Config())->loadMode($mode);
    }

    #[DataProvider('invalidModes')]
    public function testRuntimeInstanceRejectsInvalidMode(string $mode): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid run mode');
        new RuntimeInstance($this->directory, $mode);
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
            self::assertSame(RUNNING_ROOT . '/Log', $config->logDir());
            self::assertDirectoryDoesNotExist($config->tempDir());
            self::assertDirectoryDoesNotExist($config->logDir());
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
    public function testManagementUsesFinalDirectoriesWithoutCreatingServiceComponents(array $arguments): void
    {
        $this->fixture('runtime/produce.php', <<<'PHP'
            <?php
            file_put_contents(RUNNING_ROOT . '/reads', 'read', FILE_APPEND);
            return ['TEMP_DIR' => RUNNING_ROOT . '/original/', 'LOG' => ['dir' => RUNNING_ROOT . '/logs/']];
            PHP);
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static array $initializations = [];
                public static function initialize(): void {
                    $config = Config::getInstance();
                    self::$initializations[] = [$config->tempDir(), $config->logDir(),
                        defined('EASYSWOOLE_TEMP_DIR'), defined('EASYSWOOLE_LOG_DIR')];
                    $directory = dirname(RUNNING_ROOT) . '/' . Core::getInstance()->runMode();
                    $config->setConf('TEMP_DIR', $directory . '/');
                    $config->setConf('LOG.dir', $directory . '/logs/');
                }
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $result = (new CommandRunner())->dispatch([...$arguments, '--mode=produce']);
        restore_error_handler();
        self::assertSame(1, $result->exitCode);
        self::assertSame('runtime information is unavailable for mode produce', $result->message);
        self::assertSame('read', file_get_contents(RUNNING_ROOT . '/reads'));
        self::assertSame([[RUNNING_ROOT . '/original', RUNNING_ROOT . '/logs', false, false]], EasySwooleEvent::$initializations);
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/original');
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/logs');
        $directory = $this->directory . '/produce';
        $config = Config::getInstance();
        self::assertSame($directory, EASYSWOOLE_TEMP_DIR);
        self::assertSame($directory . '/logs', EASYSWOOLE_LOG_DIR);
        self::assertSame(EASYSWOOLE_TEMP_DIR, $config->getConf('TEMP_DIR'));
        self::assertSame(EASYSWOOLE_LOG_DIR, $config->getConf('LOG.dir'));
        self::assertSame($directory . '/produce.pid', $config->getConf('MAIN_SERVER.SETTING.pid_file'));
        self::assertSame($directory . '/logs/produce.swoole.log', $config->getConf('MAIN_SERVER.SETTING.log_file'));
        self::assertDirectoryExists(EASYSWOOLE_LOG_DIR);
        self::assertDirectoryDoesNotExist($directory . '/.easyswoole');
        self::assertSame([], glob(EASYSWOOLE_LOG_DIR . '/*'), '缺少运行描述时只返回命令失败，不重复记录 PHP 警告');
        self::assertFalse(class_exists(ProcessRegistry::class, false));
        self::assertFalse(class_exists(TaskManager::class, false));
        self::assertFalse(class_exists(Crontab::class, false));
    }

    public function testHelpAndInvalidInputDoNotReadModeConfiguration(): void
    {
        $this->fixture('runtime/dev.php', '<?php throw new RuntimeException("配置不应加载");');
        $runner = new CommandRunner();
        foreach ([[], ['server'], ['server', 'stop', '--help'], ['process', 'show', '--help']] as $arguments) {
            self::assertSame(0, $runner->dispatch($arguments)->exitCode);
        }
        self::assertSame(2, $runner->dispatch(['server', 'stop', '--timeout=0'])->exitCode);
        self::assertSame(2, $runner->dispatch(['server', 'status', '--mode=../dev'])->exitCode);
        self::assertSame(0, $runner->dispatch(['server', 'status', '--mode=../dev', '--help'])->exitCode);
        self::assertFalse(class_exists(Core::class, false));
        self::assertSame([], Config::getInstance()->toArray());
    }
}
