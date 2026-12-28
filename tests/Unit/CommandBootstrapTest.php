<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use ReflectionClass;
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommandBootstrapTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
    }

    public static function entrypoints(): iterable
    {
        yield 'Composer 入口' => ['bin/easyswoole.php'];
        yield '项目入口模板' => ['src/Resource/easyswoole'];
    }

    public function testEntryClearsCachesOnceBeforeLoadingApplicationFiles(): void
    {
        $this->createComposerProxy();
        mkdir($this->directory . '/App/HttpController', 0700, true);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        // 在独立进程中记录清理顺序，测试不依赖本机的 APC 或 OPcache 配置。
        $this->fixture('vendor/autoload.php', str_replace('AUTOLOAD_FILE', $autoload, <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole\Internal;
            function function_exists(string $name): bool {
                return \function_exists(__NAMESPACE__ . '\\' . $name) || \function_exists($name);
            }
            function apc_clear_cache(): void { file_put_contents('order', 'apc ', FILE_APPEND); }
            function opcache_reset(): void { file_put_contents('order', 'opcache ', FILE_APPEND); }
            return require AUTOLOAD_FILE;
            PHP));
        $this->fixture('bootstrap.php', '<?php file_put_contents("order", "bootstrap ", FILE_APPEND);');
        $this->fixture('EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            file_put_contents('order', 'event ', FILE_APPEND);
            class EasySwooleEvent {
                public static function initialize(): void {}
            }
            PHP);
        $this->fixture('dev.php', '<?php return [];');
        $this->fixture('direct.php', <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Core;
            require __DIR__ . '/vendor/autoload.php';
            Core::getInstance()->initialize();
            PHP);

        foreach ([
            [['vendor/bin/easyswoole.php', '--help'], 'apc opcache bootstrap'],
            [['vendor/bin/easyswoole.php', 'http', 'check'], 'apc opcache bootstrap event'],
            [['direct.php'], 'apc opcache event'],
        ] as [$arguments, $expected]) {
            $order = $this->fixture('order', '');
            $process = proc_open([PHP_BINARY, ...$arguments],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->directory);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process), $output);
            self::assertSame($expected, trim(file_get_contents($order)), implode(' ', $arguments));
        }
    }

    public function testDirectCoreWithoutPharKeepsOrdinaryRoots(): void
    {
        $this->fixture('EasySwooleEvent.php', '<?php');
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        // 当前 PHP 内置 Phar，子进程禁用其类方法并模拟扩展未加载。
        $launcher = $this->fixture('without-phar.php', str_replace('AUTOLOAD_FILE', $autoload, <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            function extension_loaded(string $extension): bool {
                return $extension !== 'phar' && \extension_loaded($extension);
            }
            require AUTOLOAD_FILE;
            new Core();
            echo json_encode([IN_PHAR, EASYSWOOLE_ROOT, RUNNING_ROOT], JSON_THROW_ON_ERROR);
            PHP));
        $process = proc_open([PHP_BINARY, '-d', 'disable_classes=Phar', $launcher],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->directory);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertSame([false, realpath($this->directory), realpath($this->directory)],
            json_decode($output, true, flags: JSON_THROW_ON_ERROR));
    }

    public static function pharEntrypoints(): iterable
    {
        yield '包内入口' => [true];
        yield '磁盘入口引用包内自动加载' => [false];
    }

    #[DataProvider('pharEntrypoints')]
    public function testPharEntrypointsKeepArchiveAndRuntimeRoots(bool $packedEntry): void
    {
        $framework = dirname(__DIR__, 2);
        $directory = realpath($this->directory);
        $archivePath = $directory . '/service.phar';
        $autoload = var_export($framework . '/vendor/autoload.php', true);
        $files = [
            'bin/easyswoole.php' => file_get_contents($framework . '/bin/easyswoole.php'),
            'src/Core.php' => file_get_contents($framework . '/src/Core.php'),
            'vendor/autoload.php' => str_replace('AUTOLOAD_FILE', $autoload, <<<'PHP'
                <?php
                use EasySwoole\EasySwoole\Core;
                $loader = require AUTOLOAD_FILE;
                $loader->addClassMap([Core::class => dirname(__DIR__) . '/src/Core.php']);
                return $loader;
                PHP),
            'App/ArchiveProbe.php' => '<?php namespace App; class ArchiveProbe {}',
            'EasySwooleEvent.php' => '<?php namespace EasySwoole\EasySwoole; class EasySwooleEvent {}',
            'bootstrap.php' => <<<'PHP'
                <?php
                use App\ArchiveProbe;
                use EasySwoole\EasySwoole\Core;
                use EasySwoole\EasySwoole\EasySwooleEvent;
                $core = new Core();
                echo json_encode([
                    'app' => EASYSWOOLE_ROOT, 'runtime' => RUNNING_ROOT, 'inPhar' => IN_PHAR,
                    'event' => (new ReflectionClass(EasySwooleEvent::class))->getFileName(),
                    'controller' => (new ReflectionClass(ArchiveProbe::class))->getFileName(),
                    'mode' => $core->runMode(),
                ], JSON_THROW_ON_ERROR), PHP_EOL;
                PHP,
        ];
        $manifest = $this->fixture('phar-files.json', json_encode($files, JSON_THROW_ON_ERROR));
        $builder = $this->fixture('build-phar.php', <<<'PHP'
            <?php
            $archive = new Phar($argv[1]);
            foreach (json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR) as $name => $content) {
                $archive[$name] = $content;
            }
            $archive->setStub("<?php require 'phar://' . __FILE__ . '/bin/easyswoole.php'; __HALT_COMPILER();");
            PHP);
        $process = proc_open([PHP_BINARY, '-d', 'phar.readonly=0', $builder, $archivePath, $manifest],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertFileExists($archivePath);

        $entry = $archivePath;
        if (!$packedEntry) {
            $binary = var_export($framework . '/bin/easyswoole.php', true);
            $pharAutoload = var_export('phar://' . $archivePath . '/vendor/autoload.php', true);
            $runtime = var_export($directory, true);
            $entry = $this->fixture('disk-entry.php', "<?php\n"
                . "define('RUNNING_ROOT', {$runtime});\n"
                . "\$GLOBALS['_composer_autoload_path'] = {$pharAutoload};\n"
                . "require {$binary};\n");
        }
        $process = proc_open([PHP_BINARY, $entry, 'server', '--help'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, sys_get_temp_dir());
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        $state = json_decode(explode("\n", $output, 2)[0], true, flags: JSON_THROW_ON_ERROR);
        $archiveRoot = 'phar://' . $archivePath;
        self::assertSame([
            'app' => $archiveRoot, 'runtime' => $directory, 'inPhar' => $packedEntry,
            'event' => $archiveRoot . '/EasySwooleEvent.php', 'controller' => $archiveRoot . '/App/ArchiveProbe.php',
            'mode' => 'dev',
        ], $state);
        self::assertStringContainsString('start', $output);
    }

    public function testMissingAutoloaderUsesStderrAndExitsWithFailure(): void
    {
        $entrypoint = $this->directory . '/easyswoole.php';
        self::assertTrue(copy(dirname(__DIR__, 2) . '/bin/easyswoole.php', $entrypoint));
        $process = proc_open(
            [PHP_BINARY, $entrypoint, '--help'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->directory,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringContainsString('autoload.php', $stderr);
    }

    #[DataProvider('entrypoints')]
    public function testLauncherCanSupplyIndependentRootsWithoutAUriScheme(string $source): void
    {
        $entry = $this->directory . '/entry.php';
        copy(dirname(__DIR__, 2) . '/' . $source, $entry);
        mkdir(RUNNING_ROOT . '/vendor');
        $this->createComposerProxy();
        mkdir(EASYSWOOLE_ROOT . '/App');
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->fixture('runtime/vendor/autoload.php', "<?php require $autoload;");
        $this->fixture('app/App/LauncherProbe.php', '<?php namespace App; class LauncherProbe {}');
        $this->fixture('app/bootstrap.php', <<<'PHP'
            <?php
            use App\LauncherProbe;

            echo (new ReflectionClass(LauncherProbe::class))->getFileName(), PHP_EOL;
            PHP);
        $launcher = $this->fixture('launcher.php', <<<'PHP'
            <?php
            define('EASYSWOOLE_ROOT', __DIR__ . '/app');
            define('RUNNING_ROOT', __DIR__ . '/runtime');
            require __DIR__ . '/entry.php';
            PHP);
        $process = proc_open([PHP_BINARY, $launcher, '--help'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertStringContainsString(realpath(EASYSWOOLE_ROOT . '/App/LauncherProbe.php') . PHP_EOL, $output);
    }

    #[DataProvider('entrypoints')]
    public function testEntriesResolveProjectAndForwardArgumentsFromAnotherWorkingDirectory(string $source): void
    {
        mkdir($this->directory . '/vendor');
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->fixture('vendor/autoload.php', "<?php return require {$autoload};");
        $this->createComposerProxy();
        copy(dirname(__DIR__, 2) . '/src/Resource/easyswoole', $this->directory . '/easyswoole.php');
        $this->fixture('bootstrap.php', '<?php echo EASYSWOOLE_ROOT, PHP_EOL, RUNNING_ROOT, PHP_EOL;');
        $entry = $source === 'bin/easyswoole.php'
            ? $this->directory . '/vendor/bin/easyswoole.php' : $this->directory . '/easyswoole.php';

        foreach ([['--help', 0], ['--unknown', 2]] as [$option, $expectedExit]) {
            $process = proc_open([PHP_BINARY, $entry, 'server', $option],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, sys_get_temp_dir());
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame($expectedExit, proc_close($process), $output);
            self::assertStringStartsWith(realpath($this->directory) . PHP_EOL . realpath($this->directory) . PHP_EOL, $output);
            if ($option === '--help') { self::assertStringContainsString('start', $output); }
        }
    }

    /** 模拟 Composer 在消费项目生成的代理，测试使用仓库内已安装的依赖。 */
    private function createComposerProxy(): void
    {
        mkdir($this->directory . '/vendor/bin', 0700, true);
        $binary = var_export(dirname(__DIR__, 2) . '/bin/easyswoole.php', true);
        $this->fixture('vendor/bin/easyswoole.php', "<?php\n"
            . "\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';\n"
            . "require {$binary};\n");
    }

    public static function projectFiles(): iterable
    {
        yield '仅应用根有文件' => [['app'], ['app'], 'app', 'app'];
        yield '仅运行根有文件' => [['runtime'], ['runtime'], 'runtime', 'runtime'];
        yield '两边都有文件时运行根优先' => [['app', 'runtime'], ['app', 'runtime'], 'runtime', 'runtime'];
        yield '事件在包内、配置在磁盘' => [['app'], ['runtime'], 'app', 'runtime'];
    }

    #[DataProvider('projectFiles')]
    public function testInitializeResolvesProjectFilesAndWritablePaths(
        array $eventRoots, array $configRoots, string $expectedEventRoot, string $expectedConfigRoot
    ): void {
        $event = <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {}
            }
            PHP;
        foreach ($eventRoots as $root) {
            $this->fixture($root . '/EasySwooleEvent.php', $event);
        }
        foreach ($configRoots as $root) {
            $this->fixture($root . '/produce.php', '<?php return ["source" => __FILE__];');
        }

        // PHPUnit 在 PHP 退出回调执行前清理临时日志目录。
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        (new Core())->initialize('produce');
        restore_error_handler();

        self::assertFalse(class_exists(Utility::class, false), '直接初始化 Core 不应加载命令展示类');
        $config = Config::getInstance();
        $eventFile = (new ReflectionClass(EasySwooleEvent::class))->getFileName();
        self::assertSame(realpath($this->directory . '/' . $expectedEventRoot . '/EasySwooleEvent.php'), $eventFile);
        self::assertSame(realpath($this->directory . '/' . $expectedConfigRoot . '/produce.php'), $config->getConf('source'));
        self::assertDirectoryExists(RUNNING_ROOT . '/Temp');
        self::assertDirectoryExists(RUNNING_ROOT . '/Log');
        self::assertDirectoryDoesNotExist(EASYSWOOLE_ROOT . '/Temp');
        self::assertDirectoryDoesNotExist(EASYSWOOLE_ROOT . '/Log');
        self::assertSame(RUNNING_ROOT . '/Temp/produce.pid', $config->getConf('MAIN_SERVER.SETTING.pid_file'));
        self::assertSame(RUNNING_ROOT . '/Log/produce.swoole.log', $config->getConf('MAIN_SERVER.SETTING.log_file'));
    }

    public static function startupDaemonModes(): iterable
    {
        foreach (['未配置' => null, '配置前台' => false, '配置守护' => true] as $name => $configured) {
            yield $name . '，未传参数' => [$configured, [], $configured];
            yield $name . '，传 --d' => [$configured, ['--d'], true];
            yield $name . '，传 --d=true' => [$configured, ['--d=true'], true];
            yield $name . '，传 --d=false' => [$configured, ['--d=false'], false];
        }
    }

    #[DataProvider('startupDaemonModes')]
    public function testServerStartOnlyOverridesDaemonizeWhenProvided(?bool $configured, array $arguments, ?bool $expected): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        define('EASYSWOOLE_TEMP_DIR', RUNNING_ROOT . '/Temp');
        define('EASYSWOOLE_LOG_DIR', RUNNING_ROOT . '/Log');
        Core::getInstance();
        $settings = ['user' => 'runtime-user'];
        if ($configured !== null) {
            $settings['daemonize'] = $configured;
        }
        $config = Config::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_WEB_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => $settings]]);
        $console = new class extends Console {
            public function line(string $text = '', bool $error = false): void
            {
                // 启动参数已写入配置，在创建服务前停止，避免单元测试真正守护化。
                throw new RuntimeException('stop before creating server');
            }
        };
        $app = new Application();
        $app->addCommand(new ServerCommand());
        $result = $app->dispatch(['server', 'start', ...$arguments], $console);
        self::assertSame(1, $result->exitCode);
        self::assertSame('stop before creating server', $result->message);
        $expectedSettings = ['user' => 'runtime-user'];
        if ($expected !== null) {
            $expectedSettings['daemonize'] = $expected;
        }
        self::assertSame($expectedSettings, $config->getConf('MAIN_SERVER.SETTING'));
    }

    public static function startupUsers(): iterable
    {
        yield '默认使用有效用户' => [null, ['name' => 'runtime-user'], 'runtime-user'];
        yield '保留显式配置' => ['configured-user', false, 'configured-user'];
        yield '有效 UID 无对应用户' => [null, false, null];
    }

    #[DataProvider('startupUsers')]
    public function testServerStartWritesEffectiveUserAndPreservesExplicitUser(
        ?string $configuredUser, array|false $account, ?string $expectedUser
    ): void {
        $identity = (object)['uid' => 12345, 'account' => $account, 'calls' => []];
        $GLOBALS['serverStartIdentity'] = $identity;
        $functions = $this->fixture('identity.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;
            function posix_geteuid(): int {
                $identity = $GLOBALS['serverStartIdentity'];
                $identity->calls[] = ['geteuid'];
                return $identity->uid;
            }
            function posix_getpwuid(int $uid): array|false {
                $identity = $GLOBALS['serverStartIdentity'];
                $identity->calls[] = ['getpwuid', $uid];
                return $identity->account;
            }
            namespace EasySwoole\EasySwoole\Internal;
            function posix_geteuid(): int {
                return $GLOBALS['serverStartIdentity']->uid;
            }
            PHP);
        require $functions;
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        define('EASYSWOOLE_TEMP_DIR', RUNNING_ROOT . '/Temp');
        define('EASYSWOOLE_LOG_DIR', RUNNING_ROOT . '/Log');
        Core::getInstance()->runMode('produce');
        $config = Config::getInstance();
        $config->load(['MAIN_SERVER' => ['SERVER_TYPE' => EASYSWOOLE_WEB_SERVER,
            'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501, 'SETTING' => []]]);
        if ($configuredUser !== null) {
            $config->setConf('MAIN_SERVER.SETTING.user', $configuredUser);
        }
        $console = new class extends Console {
            public array $messages = [];
            public function line(string $text = '', bool $error = false): void
            {
                $this->messages[] = $text;
                // 已取得启动输出；不在单元测试中实际创建和启动服务。
                throw new RuntimeException('stop before creating server');
            }
        };
        $app = new Application();
        $app->addCommand(new ServerCommand());
        try {
            $result = $app->dispatch(['server', 'start'], $console);
            self::assertSame(1, $result->exitCode);
            self::assertSame($expectedUser, $config->getConf('MAIN_SERVER.SETTING.user'));
            self::assertSame($configuredUser === null ? [['geteuid'], ['getpwuid', 12345]] : [], $identity->calls);
            self::assertSame('stop before creating server', $result->message);
            self::assertCount(1, $console->messages);
            self::assertMatchesRegularExpression('/main server +: SWOOLE_WEB\s/', $console->messages[0]);
            self::assertMatchesRegularExpression('/run mode +: produce\s/', $console->messages[0]);
            self::assertMatchesRegularExpression('/user +: ' . preg_quote($expectedUser ?? '12345', '/') . '(?:\s|$)/', $console->messages[0]);
            if ($expectedUser === null) {
                self::assertArrayNotHasKey('user', $config->getConf('MAIN_SERVER.SETTING'));
            }
            self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/.easyswoole');
        } finally {
            unset($GLOBALS['serverStartIdentity']);
        }
    }

    public function testReloadReceiptStatesNativeWorkerScopeAndRetainsSigusr1(): void
    {
        $this->fixture('runtime/produce.php', '<?php return [];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {
                    Config::getInstance()->setConf('TEMP_DIR', RUNNING_ROOT . '/current');
                }
            }
            PHP);
        // BASE 模式中 PID 文件指向的进程可能与发布描述的进程不同。
        $pid = getmypid() + 1;
        $pidFile = $this->fixture('runtime/custom.pid', (string) $pid);
        $instance = new RuntimeInstance(RUNNING_ROOT . '/current', 'produce');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                return true;
            }
        };
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $app = new CommandRunner();
        $registry = $app->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $app->dispatch(['server', 'reload', '--mode=produce']);
            self::assertSame(0, $result->exitCode);
            self::assertStringContainsString('reload signal sent to PID ' . $pid, $result->message);
            self::assertStringContainsString('for native Swoole Workers only at ', $result->message);
            self::assertSame([[$pid, 0], [$pid, SIGUSR1]], $server->signals);
            self::assertFileExists($pidFile);
            self::assertNull($result->data);
            self::assertSame('produce', Core::getInstance()->runMode());
        } finally {
            restore_error_handler();
            $instance->cleanup();
            $instance->release();
        }
    }

    public function testMissingEventReturnsExecutionFailure(): void
    {
        $this->fixture('runtime/dev.php', '<?php return [];');
        $result = (new CommandRunner())->dispatch(['server', 'status']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('EasySwooleEvent.php file miss', $result->message);
    }

    public static function commandsWithMissingModeConfig(): iterable
    {
        yield '启动命令' => [['server', 'start']];
        yield '管理命令' => [['server', 'status']];
    }

    #[DataProvider('commandsWithMissingModeConfig')]
    public function testMissingConfigReturnsExecutionFailure(array $arguments): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        $result = (new CommandRunner())->dispatch([...$arguments, '--mode=missing']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('can not load config file missing.php', $result->message);
    }

}
