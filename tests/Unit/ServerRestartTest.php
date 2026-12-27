<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Console\Console;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ServerRestartTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        $this->fixture('runtime/dev.php', '<?php return [];');
    }

    public static function restartOptions(): iterable
    {
        yield '默认 dev 和守护模式覆盖配置中的 false' => [[], 'dev', false, true, false, 15.0];
        yield '生产模式必须显式指定' => [['--mode=produce'], 'produce', false, true, false, 15.0];
        yield '显式前台模式覆盖配置中的 true' => [['--d=false'], 'dev', true, false, false, 15.0];
        yield '强制停止沿用原有选项' => [['--force'], 'dev', false, true, true, 15.0];
        yield '显式增加退出预算' => [['--timeout=60'], 'dev', false, true, false, 60.0];
    }

    #[DataProvider('restartOptions')]
    public function testRestartStopsBeforeLoadingNewApplicationAndUsesRequestedMode(
        array $options, string $mode, bool $configuredDaemon, bool $expectedDaemon, bool $force, float $expectedTimeout
    ): void {
        $config = ['SERVER_NAME' => 'RestartTest', 'MAIN_SERVER' => [
            'SERVER_TYPE' => 2, 'LISTEN_ADDRESS' => '127.0.0.1', 'PORT' => 9501,
            'SETTING' => ['daemonize' => $configuredDaemon],
        ], 'LOG' => ['displayConsole' => false]];
        $this->fixture('runtime/' . $mode . '.php', '<?php '
            . 'file_put_contents(RUNNING_ROOT . "/order", "config\n", FILE_APPEND); return '
            . var_export($config, true) . ';');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            file_put_contents(RUNNING_ROOT . '/order', "event-loaded\n", FILE_APPEND);
            class EasySwooleEvent {
                public static function initialize(): void {
                    file_put_contents(RUNNING_ROOT . '/order', "initialize\n", FILE_APPEND);
                }
            }
            PHP);
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', $mode);
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class($instance) extends ServerControlService {
            public array $calls = [];
            public function __construct(private RuntimeInstance $instance) {}
            public function stop(string $pidFile, bool $force = false, float $timeout = 15): int
            {
                $this->calls[] = [$pidFile, $force, $timeout, class_exists(Core::class, false)];
                file_put_contents(RUNNING_ROOT . '/order', "stop\n", FILE_APPEND);
                $this->instance->release();
                return 123;
            }
        };
        $console = new class extends Console {
            public array $messages = [];
            public function line(string $text = '', bool $error = false): void
            {
                $this->messages[] = $text;
                if (count($this->messages) === 2) {
                    file_put_contents(RUNNING_ROOT . '/order', "start\n", FILE_APPEND);
                    // 环境输出已进入原有 start，不在单元测试中真正启动服务。
                    throw new RuntimeException('stop before creating server');
                }
            }
        };
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $runner = new CommandRunner();
        $runner->registry()->replace(ServerCommand::createDefinition(), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'restart', ...$options], $console);
            self::assertSame('stop before creating server', $result->message);
            self::assertSame(1, $result->exitCode);
            self::assertSame("config\nstop\nevent-loaded\nconfig\ninitialize\nstart\n", file_get_contents(RUNNING_ROOT . '/order'));
            self::assertSame($mode, Core::getInstance()->runMode());
            self::assertSame($expectedDaemon, Config::getInstance()->getConf('MAIN_SERVER.SETTING.daemonize'));
            self::assertCount(1, $server->calls);
            self::assertSame([$pidFile, $force], array_slice($server->calls[0], 0, 2));
            self::assertGreaterThan(0, $server->calls[0][2]);
            self::assertLessThanOrEqual($expectedTimeout, $server->calls[0][2]);
            self::assertEqualsWithDelta($expectedTimeout, $server->calls[0][2], .5);
            self::assertFalse($server->calls[0][3], '停止旧服务前不能构造 Core 或载入应用事件');
            self::assertStringContainsString('server stopped for pid 123; restarting', $console->messages[0]);
            // 重启等待阶段的临时占用已释放，正常 createServer 仍可重新获取。
            $probe = new RuntimeInstance(RUNNING_ROOT . '/Temp', $mode);
            $probe->acquire();
            $probe->release();
        } finally {
            restore_error_handler();
            $instance->release();
        }
    }

    public static function stopTimeouts(): iterable
    {
        yield '默认十五秒' => [[], 15.0, false];
        yield '显式六十秒' => [['--timeout=60'], 60.0, false];
        yield '小数预算和强制停止' => [['--timeout=.25', '--force'], .25, true];
    }

    #[DataProvider('stopTimeouts')]
    public function testStopForwardsTimeoutWithoutInitializingApplication(array $options, float $timeout, bool $force): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class extends ServerControlService {
            public array $calls = [];
            public function stop(string $pidFile, bool $force = false, float $timeout = 15): int
            {
                $this->calls[] = [$pidFile, $force, $timeout];
                return 123;
            }
        };
        $runner = new CommandRunner();
        $runner->registry()->replace(ServerCommand::createDefinition(), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'stop', ...$options]);
            self::assertSame(0, $result->exitCode);
            self::assertSame([[$pidFile, $force, $timeout]], $server->calls);
            self::assertFalse(class_exists(Core::class, false));
        } finally {
            $instance->release();
        }
    }

    public function testRestartDoesNotResetBudgetAfterStoppingMaster(): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class($instance) extends ServerControlService {
            public float $budget = 0;
            public function __construct(private RuntimeInstance $instance) {}
            public function stop(string $pidFile, bool $force = false, float $timeout = 15): int
            {
                $this->budget = $timeout;
                if ($timeout > .01) {
                    throw new RuntimeException('requested timeout was not forwarded');
                }
                // 停止阶段耗尽预算后才释放最后一个句柄，不能因此重新计时并继续启动。
                usleep(30000);
                $this->instance->release();
                return 123;
            }
        };
        $runner = new CommandRunner();
        $runner->registry()->replace(ServerCommand::createDefinition(), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'restart', '--timeout=.01']);
            self::assertSame(1, $result->exitCode);
            self::assertSame('operation timed out', $result->message);
            self::assertGreaterThan(0, $server->budget);
            self::assertLessThanOrEqual(.01, $server->budget);
            self::assertFalse(class_exists(Core::class, false));
        } finally {
            $instance->release();
        }
    }

    public function testStopFailureDoesNotInitializeOrStartNewApplication(): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class extends ServerControlService {
            public function stop(string $pidFile, bool $force = false, float $timeout = 15): int
            {
                throw new RuntimeException('stop timed out');
            }
        };
        $runner = new CommandRunner();
        $runner->registry()->replace(ServerCommand::createDefinition(), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'restart']);
            self::assertSame(1, $result->exitCode);
            self::assertSame('stop timed out', $result->message);
            self::assertFalse(class_exists(Core::class, false));
            self::assertFileExists($pidFile);
        } finally {
            $instance->release();
        }
    }

    public function testMissingRuntimeDoesNotTurnRestartIntoStart(): void
    {
        $result = (new CommandRunner())->dispatch(['server', 'restart']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('runtime information is unavailable for mode dev', $result->message);
        self::assertFalse(class_exists(Core::class, false));
    }
}
