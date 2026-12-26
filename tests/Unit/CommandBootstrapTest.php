<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use App\HttpController\ConventionProbe;
use Composer\Autoload\ClassLoader;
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
    public static function controllerDeclarations(): iterable
    {
        yield '有效声明' => ['public function index(): void {}', 0];
        yield '无效的静态 API' => ['public static function index(): void {}', 1];
    }

    #[DataProvider('controllerDeclarations')]
    public function testHttpCheckUsesConventionWithoutLoadingApplication(string $method, int $exitCode): void
    {
        mkdir(EASYSWOOLE_ROOT . '/App/HttpController', 0700, true);
        $this->fixture('app/App/HttpController/ConventionProbe.php', '<?php namespace App\HttpController;'
            . ' use EasySwoole\HttpAnnotation\AnnotationController;'
            . ' use EasySwoole\HttpAnnotation\Attributes\Api;'
            . ' class ConventionProbe extends AnnotationController {'
            . ' #[Api] ' . $method . ' }');
        $loader = new ClassLoader();
        $loader->setPsr4('App\\', EASYSWOOLE_ROOT . '/App');
        $loader->register(true);
        try {
            $result = (new CommandRunner())->dispatch(['http', 'check', '--mode=missing']);
            self::assertSame($exitCode, $result->exitCode, $result->message);
            // 确认控制器实际参与检查，避免空扫描被误认为通过。
            self::assertTrue(class_exists(ConventionProbe::class, false));
            self::assertFalse(class_exists(EasySwooleEvent::class, false));
            self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Temp');
            self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Log');
            if ($exitCode === 0) {
                self::assertSame(EASYSWOOLE_ROOT . '/App/HttpController', $result->data['path']);
            } else {
                self::assertStringContainsString('Invalid Api method', $result->message);
            }
        } finally { $loader->unregister(); }
    }

}
