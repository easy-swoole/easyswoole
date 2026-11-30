<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Component\Di;
use EasySwoole\EasySwoole\Command\CommandRunner;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};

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

    #[DataProvider('entrypoints')]
    public function testMissingAutoloaderUsesStderrAndExitsWithFailure(string $source): void
    {
        $entrypoint = $this->directory . '/easyswoole.php';
        self::assertTrue(copy(dirname(__DIR__, 2) . '/' . $source, $entrypoint));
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
        mkdir(EASYSWOOLE_ROOT . '/App');
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->fixture('runtime/vendor/autoload.php', "<?php require $autoload;");
        $this->fixture('app/App/LauncherProbe.php', '<?php namespace App; class LauncherProbe {}');
        $this->fixture('app/bootstrap.php', <<<'PHP'
            <?php
            echo (new ReflectionClass(\App\LauncherProbe::class))->getFileName(), PHP_EOL;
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

        // PHPUnit removes the temporary log directory before PHP runs shutdown callbacks.
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        (new Core())->initialize('produce');
        restore_error_handler();

        $config = Config::getInstance();
        $eventFile = (new \ReflectionClass(\EasySwoole\EasySwoole\EasySwooleEvent::class))->getFileName();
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
        self::assertStringContainsString('EasySwooleEvent.php', $result->message);
    }

    public function testMissingConfigReturnsExecutionFailure(): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', '<?php');
        $result = (new CommandRunner())->dispatch(['server', 'status', '--mode=missing']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('missing.php', $result->message);
    }
}
