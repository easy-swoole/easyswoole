<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use ReflectionClass;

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

    public function testMissingEventReturnsExecutionFailure(): void
    {
        $result = (new CommandRunner())->dispatch(['server', 'status']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('runtime information is unavailable', $result->message);
    }

    public function testMissingConfigReturnsExecutionFailure(): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        $result = (new CommandRunner())->dispatch(['server', 'status', '--mode=missing']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('runtime information is unavailable for mode missing', $result->message);
    }

}
