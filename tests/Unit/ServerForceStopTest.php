<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Console\Console;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ServerForceStopTest extends FilesystemTestCase
{
    private RuntimeInstance $instance;
    private string $pidFile;
    private array $snapshot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        $this->fixture('runtime/dev.php', '<?php return [];');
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
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $this->pidFile = $this->fixture('runtime/custom.pid', (string) getmypid());
        $this->instance = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $this->instance->acquire();
        $this->instance->publish(['masterPid' => getmypid(), 'pidFile' => $this->pidFile, 'socketPath' => '/tmp/unused.sock']);
        $this->snapshot = ['masterPid' => getmypid(), 'managerPid' => 34567, 'pids' => [34568, 34569]];
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        $this->instance->release();
        parent::tearDown();
    }

    private function runner(BridgeClient $runtime, ServerControlService $server): CommandRunner
    {
        $runner = new CommandRunner();
        $registry = $runner->registry();
        $registry->replace($registry->definition('server'), static fn () => new ServerCommand($runtime, $server));
        return $runner;
    }

    public function testForceStopFetchesSnapshotBeforeSendingSignalsAndKeepsRuntimeFiles(): void
    {
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $runtime = new RuntimeStub([function () use ($server): BridgeReply {
            self::assertSame([], $server->signals);
            self::assertSame("event-loaded\ninitialize\n", file_get_contents(RUNNING_ROOT . '/order'));
            return BridgeReply::success($this->snapshot);
        }]);
        $result = $this->runner($runtime, $server)->dispatch(['server', 'stop', '--force', '--timeout=.5']);
        self::assertSame(0, $result->exitCode);
        self::assertSame([[34567, SIGKILL], [34568, SIGKILL], [34569, SIGKILL], [getmypid(), SIGKILL]], $server->signals);
        self::assertSame([34567, 34568, 34569, getmypid()], array_column($result->data, 'pid'));
        self::assertStringContainsString('process exit is not confirmed', $result->message);
        foreach ($result->data as $row) {
            self::assertStringContainsString("PID {$row['pid']}: SIGKILL sent", $result->message);
        }
        self::assertCount(1, $runtime->calls);
        self::assertSame('serverProcessPids', $runtime->calls[0][0]);
        self::assertSame([], $runtime->calls[0][1]);
        self::assertGreaterThan(0, $runtime->calls[0][2]);
        self::assertLessThanOrEqual(.5, $runtime->calls[0][2]);
        self::assertSame($this->instance->runId, $runtime->calls[0][3]);
        self::assertSame((string) getmypid(), file_get_contents($this->pidFile));
        self::assertSame($this->instance->runId, $this->instance->read()['runId']);
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }

    #[TestWith(['stop', ['managerPid' => '34567']])]
    #[TestWith(['stop', ['pids' => [34568, '34568']]])]
    #[TestWith(['restart', ['pids' => [34568, null]]])]
    #[TestWith(['restart', ['masterPid' => 123.0]])]
    #[TestWith(['stop', ['pids' => null], 'invalid PID list in server process snapshot'])]
    public function testInvalidPidRejectsWholeSnapshotBeforeAnySignal(
        string $action, array $invalid, string $message = 'invalid PID in server process snapshot'
    ): void {
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = $pid; return true; }
        };
        $runtime = new RuntimeStub([BridgeReply::success($invalid + $this->snapshot)]);
        $result = $this->runner($runtime, $server)->dispatch(['server', $action, '--force', '--timeout=1']);
        self::assertSame([], $server->signals);
        self::assertSame(1, $result->exitCode);
        self::assertSame($message, $result->message);
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }

    #[TestWith(['stop', false])]
    #[TestWith(['stop', true])]
    #[TestWith(['restart', false])]
    #[TestWith(['restart', true])]
    public function testSnapshotFailureDoesNotFallBackToKillingMaster(string $action, bool $connectionFailure): void
    {
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $reply = $connectionFailure ? new RuntimeException('cannot connect to Bridge') : BridgeReply::failure('snapshot unavailable');
        $result = $this->runner(new RuntimeStub([$reply]), $server)->dispatch(['server', $action, '--force']);
        self::assertSame(1, $result->exitCode);
        self::assertSame($reply instanceof RuntimeException ? $reply->getMessage() : $reply->message, $result->message);
        self::assertSame([], $server->signals);
        self::assertFileExists($this->pidFile);
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }

    public static function forceActions(): iterable
    {
        yield '停止' => ['stop'];
        yield '重启' => ['restart'];
    }

    #[DataProvider('forceActions')]
    public function testPartialFailureKeepsEveryResultAndDoesNotStartNewService(string $action): void
    {
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return $pid !== 34568; }
            protected function signalError(): int { return 1; }
        };
        $result = $this->runner(new RuntimeStub([BridgeReply::success($this->snapshot)]), $server)
            ->dispatch(['server', $action, '--force']);
        self::assertSame(1, $result->exitCode);
        self::assertSame(['ok', 'error', 'ok', 'ok'], array_column($result->data, 'code'));
        self::assertSame([34567, 34568, 34569, getmypid()], array_column($result->data, 'pid'));
        self::assertCount(4, $server->signals);
        self::assertStringContainsString('PID 34568: cannot send SIGKILL: ' . posix_strerror(1), $result->message);
        self::assertFalse(defined('EASYSWOOLE_RUNNING'));
    }

    public function testForcedRestartWaitsForInstanceLockInsteadOfTreatingSignalsAsExit(): void
    {
        $server = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $output = fopen('php://memory', 'w+');
        try {
            $result = $this->runner(new RuntimeStub([BridgeReply::success($this->snapshot)]), $server)
                ->dispatch(['server', 'restart', '--force', '--timeout=.02'], new Console(output: $output));
            self::assertSame(1, $result->exitCode);
            self::assertStringContainsString('instance lock is still held after sending SIGKILL', $result->message);
            self::assertStringContainsString('lsof ' . escapeshellarg($this->instance->lockPath), $result->message);
            self::assertStringNotContainsString('has exited', $result->message);
            self::assertCount(4, $server->signals);
            self::assertFalse(defined('EASYSWOOLE_RUNNING'));
            rewind($output);
            self::assertStringContainsString('process exit is not confirmed', stream_get_contents($output));
        } finally {
            fclose($output);
        }
    }

    public function testForcedRestartStartsOnlyAfterSnapshotSignalsAndInstanceRelease(): void
    {
        $this->fixture('runtime/dev.php', '<?php return ["SERVER_NAME"=>"ForceTest", "MAIN_SERVER"=>["SERVER_TYPE"=>2, "LISTEN_ADDRESS"=>"127.0.0.1", "PORT"=>9501, "SETTING"=>[]], "LOG"=>["displayConsole"=>false]];');
        $server = new class($this->instance) extends ServerControlService {
            public function __construct(private RuntimeInstance $instance) {}
            protected function signal(int $pid, int $signal): bool { return true; }
            public function forceStop(array $snapshot): array
            {
                file_put_contents(RUNNING_ROOT . '/order', "kill\n", FILE_APPEND);
                $results = parent::forceStop($snapshot);
                $this->instance->release();
                return $results;
            }
        };
        $runtime = new RuntimeStub([function (): BridgeReply {
            file_put_contents(RUNNING_ROOT . '/order', "snapshot\n", FILE_APPEND);
            return BridgeReply::success($this->snapshot);
        }]);
        $console = new class extends Console {
            public array $messages = [];
            public function line(string $text = '', bool $error = false): void
            {
                $this->messages[] = $text;
                if (str_contains($text, 'Environment')) {
                    file_put_contents(RUNNING_ROOT . '/order', "start\n", FILE_APPEND);
                    throw new RuntimeException('stop before creating server');
                }
            }
        };
        $result = $this->runner($runtime, $server)->dispatch(['server', 'restart', '--force'], $console);
        self::assertSame('stop before creating server', $result->message);
        self::assertSame("event-loaded\ninitialize\nsnapshot\nkill\nstart\n", file_get_contents(RUNNING_ROOT . '/order'));
        self::assertCount(3, $console->messages);
        self::assertStringContainsString('process exit is not confirmed', $console->messages[0]);
        self::assertStringContainsString('server stopped for pid ' . getmypid() . '; restarting', $console->messages[1]);
        $probe = new RuntimeInstance(RUNNING_ROOT . '/Temp', 'dev');
        $probe->acquire();
        $probe->release();
    }

    public function testForcedRestartDoesNotResetTimeBudgetAfterSendingSignals(): void
    {
        $server = new class($this->instance) extends ServerControlService {
            public function __construct(private RuntimeInstance $instance) {}
            protected function signal(int $pid, int $signal): bool { return true; }
            public function forceStop(array $snapshot): array
            {
                $results = parent::forceStop($snapshot);
                usleep(30000);
                $this->instance->release();
                return $results;
            }
        };
        $output = fopen('php://memory', 'w+');
        try {
            $result = $this->runner(new RuntimeStub([BridgeReply::success($this->snapshot)]), $server)
                ->dispatch(['server', 'restart', '--force', '--timeout=.01'], new Console(output: $output));
            self::assertSame(1, $result->exitCode);
            self::assertSame('operation timed out', $result->message);
            self::assertFalse(defined('EASYSWOOLE_RUNNING'));
        } finally {
            fclose($output);
        }
    }
}
