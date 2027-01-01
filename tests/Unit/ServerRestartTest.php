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
use PHPUnit\Framework\Attributes\TestWith;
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
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {}
            }
            PHP);
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
    }

    protected function tearDown(): void
    {
        if (defined('EASYSWOOLE_TEMP_DIR')) {
            restore_error_handler();
        }
        parent::tearDown();
    }

    public static function restartOptions(): iterable
    {
        yield '默认 dev 和守护模式覆盖配置中的 false' => [[], 'dev', false, true, 15.0];
        yield '生产模式必须显式指定' => [['--mode=produce'], 'produce', false, true, 15.0];
        yield '字符串 0 不能回退到 dev' => [['--mode=0'], '0', false, true, 15.0];
        yield '显式前台模式覆盖配置中的 true' => [['--d=false'], 'dev', true, false, 15.0];
        yield '显式增加退出预算' => [['--timeout=60'], 'dev', false, true, 60.0];
    }

    #[DataProvider('restartOptions')]
    public function testRestartInitializesOnceBeforeStoppingAndUsesRequestedMode(
        array $options, string $mode, bool $configuredDaemon, bool $expectedDaemon, float $expectedTimeout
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
                    Config::getInstance()->setConf('TEMP_DIR', RUNNING_ROOT . '/active');
                }
            }
            PHP);
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/active', $mode);
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class($instance) extends ServerControlService {
            public array $calls = [];
            public function __construct(private RuntimeInstance $instance) {}
            public function stop(string $pidFile, float $timeout = 15): array
            {
                $this->calls[] = [$pidFile, $timeout];
                file_put_contents(RUNNING_ROOT . '/order', "stop\n", FILE_APPEND);
                $this->instance->release();
                return ['pid' => 123, 'stopped' => true];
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
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'restart', ...$options], $console);
            self::assertSame('stop before creating server', $result->message);
            self::assertSame(1, $result->exitCode);
            self::assertSame("event-loaded\nconfig\ninitialize\nstop\nstart\n", file_get_contents(RUNNING_ROOT . '/order'));
            self::assertSame($mode, Core::getInstance()->runMode());
            self::assertSame($expectedDaemon, Config::getInstance()->getConf('MAIN_SERVER.SETTING.daemonize'));
            self::assertCount(1, $server->calls);
            self::assertSame($pidFile, $server->calls[0][0]);
            self::assertGreaterThan(0, $server->calls[0][1]);
            self::assertLessThanOrEqual($expectedTimeout, $server->calls[0][1]);
            self::assertEqualsWithDelta($expectedTimeout, $server->calls[0][1], .5);
            self::assertSame($instance->tempDir, EASYSWOOLE_TEMP_DIR);
            self::assertStringContainsString('server stopped for pid 123; restarting', $console->messages[0]);
            // 等待阶段只读探测，正常 createServer 仍可获取独占锁。
            $probe = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $mode);
            $probe->acquire();
            $probe->release();
        } finally {
            $instance->release();
        }
    }

    #[TestWith([true], '模式配置文件为空')]
    #[TestWith([false], '应用初始化抛出异常')]
    public function testInitializationFailureLeavesOldServiceRunning(bool $emptyModeFile): void
    {
        $expectedError = 'application initialization failed';
        if ($emptyModeFile) {
            $file = $this->fixture('runtime/dev.php', '');
            $expectedError = "Invalid configuration file: {$file}";
        }
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            use RuntimeException;
            class EasySwooleEvent {
                public static function initialize(): void {
                    throw new RuntimeException('application initialization failed');
                }
            }
            PHP);
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $this->fixture('runtime/dev.pid', '123'), 'socketPath' => '/tmp/unused.sock']);
        $server = $this->createMock(ServerControlService::class);
        $server->expects(self::never())->method('stop');
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'restart']);
            self::assertSame(1, $result->exitCode);
            self::assertSame($expectedError, $result->message);
            self::assertTrue($instance->isOccupied());
            self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
            self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Log');
        } finally {
            $instance->release();
        }
    }

    public static function stopTimeouts(): iterable
    {
        yield '默认十五秒' => [[], 15.0];
        yield '显式六十秒' => [['--timeout=60'], 60.0];
        yield '小数退出预算' => [['--timeout=.25'], .25];
    }

    #[DataProvider('stopTimeouts')]
    public function testStopForwardsTimeoutAfterInitialization(array $options, float $timeout): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class($instance) extends ServerControlService {
            public array $calls = [];
            public function __construct(private RuntimeInstance $instance) {}
            public function stop(string $pidFile, float $timeout = 15): array
            {
                $this->calls[] = [$pidFile, $timeout];
                $this->instance->release();
                return ['pid' => 123, 'stopped' => true];
            }
        };
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', 'stop', ...$options]);
            self::assertSame(0, $result->exitCode);
            self::assertCount(1, $server->calls);
            self::assertSame($pidFile, $server->calls[0][0]);
            self::assertEqualsWithDelta($timeout, $server->calls[0][1], .05);
            self::assertLessThanOrEqual($timeout, $server->calls[0][1]);
            self::assertSame($instance->tempDir, EASYSWOOLE_TEMP_DIR);
        } finally {
            $instance->release();
        }
    }

    #[TestWith(['stop'])]
    #[TestWith(['restart'])]
    public function testStopWaitsForLockAfterPidExitAndReportsTimeoutWithoutForce(string $action): void
    {
        $mode = "test env's";
        $this->fixture("runtime/{$mode}.php", '<?php return [];');
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', $mode);
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = $signal;
                return count($this->signals) <= 2;
            }
            protected function signalError(): int { return 3; }
        };
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', $action, "--mode={$mode}", '--timeout=.03']);
            self::assertSame(1, $result->exitCode);
            self::assertSame([0, SIGTERM, 0], $server->signals);
            self::assertStringContainsString('PID 123 has exited, but the instance lock is still held', $result->message);
            self::assertStringContainsString('lsof ' . escapeshellarg($instance->lockPath), $result->message);
            self::assertStringNotContainsString('--force', $result->message);
            self::assertTrue($instance->isOccupied());
            self::assertSame($instance->runId, $instance->read()['runId']);
            self::assertSame('123', file_get_contents($pidFile));
            self::assertFalse(defined('EASYSWOOLE_RUNNING'));
        } finally {
            $instance->release();
        }
    }

    #[TestWith(['stop'])]
    #[TestWith(['restart'])]
    public function testStopDoesNotResetBudgetAfterPidExit(string $action): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class($instance) extends ServerControlService {
            public float $budget = 0;
            public function __construct(private RuntimeInstance $instance) {}
            public function stop(string $pidFile, float $timeout = 15): array
            {
                $this->budget = $timeout;
                if ($timeout > .01) {
                    throw new RuntimeException('requested timeout was not forwarded');
                }
                // 停止阶段耗尽预算后才释放最后一个句柄，不能因此重新计时并继续启动。
                usleep(30000);
                $this->instance->release();
                return ['pid' => 123, 'stopped' => true];
            }
        };
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        try {
            $result = $runner->dispatch(['server', $action, '--timeout=.01']);
            self::assertSame(1, $result->exitCode);
            self::assertSame('operation timed out', $result->message);
            self::assertGreaterThan(0, $server->budget);
            self::assertLessThanOrEqual(.01, $server->budget);
            self::assertFalse(defined('EASYSWOOLE_RUNNING'));
        } finally {
            $instance->release();
        }
    }

    #[TestWith(['stop', null, ''])]
    #[TestWith(['stop', 'produce', ' --mode=produce'])]
    #[TestWith(['stop', 'test env', " --mode='test env'"])]
    #[TestWith(['restart', null, ''])]
    #[TestWith(['restart', 'dev', ' --mode=dev'])]
    #[TestWith(['restart', 'produce', ' --mode=produce'])]
    public function testStopTimeoutSuggestsForceOnlyForRequestedMode(string $action, ?string $mode, string $suffix): void
    {
        $options = [];
        if ($mode !== null) {
            $this->fixture("runtime/{$mode}.php", '<?php return [];');
            $options[] = "--mode={$mode}";
        }
        $pidFile = $this->fixture('runtime/custom.pid', '123');
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', $mode ?? 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $server = new class extends ServerControlService {
            private float $time = 0;
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = $signal;
                return true;
            }
            protected function now(): float { return $this->time; }
            protected function pause(float $seconds): void { $this->time += 16; }
        };
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        $exceptionSeen = false;
        $runner->onException(static function () use (&$exceptionSeen): void {
            $exceptionSeen = true;
        });
        try {
            $result = $runner->dispatch(['server', $action, ...$options]);
            self::assertSame(1, $result->exitCode);
            self::assertSame(
                "Timed out waiting for PID 123 to exit.\nThe server may still be shutting down.\n"
                . "To force stop via Bridge, run:\nphp easyswoole.php server stop --force{$suffix}",
                $result->message
            );
            self::assertFalse($exceptionSeen);
            self::assertContains(SIGTERM, $server->signals);
            self::assertNotContains(SIGKILL, $server->signals);
            self::assertFalse(defined('EASYSWOOLE_RUNNING'));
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
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }

    public static function localActions(): iterable
    {
        yield ['stop'];
        yield ['reload'];
        yield ['restart'];
    }

    #[DataProvider('localActions')]
    public function testReleasedInstanceBlocksLocalSignalsEvenWhenPidStillExists(string $action): void
    {
        $pidFile = $this->fixture('runtime/custom.pid', (string) getmypid());
        $instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $instance->acquire();
        $instance->publish(['masterPid' => getmypid(), 'pidFile' => $pidFile, 'socketPath' => '/tmp/unused.sock']);
        $instance->release();

        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                return false;
            }
        };
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand(server: $server));
        $result = $runner->dispatch(['server', $action]);
        self::assertSame(1, $result->exitCode);
        self::assertSame('no running server for mode dev', $result->message);
        self::assertSame([], $server->signals);
        self::assertSame((string) getmypid(), file_get_contents($pidFile));
        self::assertSame($instance->runId, $instance->read()['runId']);
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }
}
