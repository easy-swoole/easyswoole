<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Swoole\Process;
use UnexpectedValueException;

final class RuntimeInstanceTest extends FilesystemTestCase
{
    public function testOnlyOneInstanceOwnsTempDirectoryAndMode(): void
    {
        $first = new RuntimeInstance($this->directory, 'dev');
        $second = new RuntimeInstance($this->directory, 'dev');
        $first->acquire();
        self::assertTrue($second->isOccupied());
        try {
            $second->acquire();
            self::fail('duplicate instance must be rejected');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('already running', $error->getMessage());
        }
        $first->release();
        self::assertFalse($second->isOccupied());
        $second->acquire();
        $second->release();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testInstanceLockSurvivesForkButNotExec(): void
    {
        $instance = new RuntimeInstance($this->directory, 'dev');
        $instance->acquire();
        $child = new Process(static function (Process $child): void {
            if ($child->read() === 'exec') {
                // 外部程序就绪后等待退出通知，避免因程序退出而误判锁已释放。
                $child->exec(PHP_BINARY, ['-r', 'echo "ready"; fgets(STDIN);']);
            }
        }, true, SOCK_STREAM);
        self::assertGreaterThan(0, $child->start());
        try {
            $instance->release();
            self::assertTrue($instance->isOccupied(), 'fork 后子进程应继续持锁');
            self::assertFalse($instance->waitForRelease(.02));
            $child->setTimeout(3);
            $child->write('exec');
            self::assertSame('ready', $child->read());
            self::assertFalse($instance->isOccupied(), 'exec 后外部程序不应持有实例锁');
        } finally {
            $child->write("done\n");
            Process::wait();
        }
    }

    public function testOccupancyProbeDoesNotCreateMissingFiles(): void
    {
        $instance = new RuntimeInstance($this->directory, 'dev');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('cannot open instance lock for mode dev');
            $instance->isOccupied();
        } finally {
            self::assertDirectoryDoesNotExist(dirname($instance->path()));
        }
    }

    public function testWaitingForOccupancyTimesOutAndCanBeRetriedAfterRelease(): void
    {
        $old = new RuntimeInstance($this->directory, 'dev');
        $next = new RuntimeInstance($this->directory, 'dev');
        $old->acquire();
        try {
            try {
                $next->acquire(.02);
                self::fail('旧实例仍占用时不能继续启动');
            } catch (RuntimeException $error) {
                self::assertSame('operation timed out', $error->getMessage());
            }
        } finally {
            $old->release();
        }
        $next->acquire(.5);
        $next->release();
    }

    public function testWaitingForMissingLockDoesNotCreateIt(): void
    {
        $instance = new RuntimeInstance($this->directory, 'dev');
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('cannot open instance lock');
            $instance->waitForRelease(.1);
        } finally {
            self::assertDirectoryDoesNotExist(dirname($instance->path()));
        }
    }

    public function testWaitingForAnotherProcessReleasesOccupancy(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $launcher = $this->fixture('old-instance.php', str_replace('AUTOLOAD', $autoload, <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
            require AUTOLOAD;
            $instance = new RuntimeInstance($argv[1], 'dev');
            $instance->acquire();
            file_put_contents($argv[1] . '/ready', 'yes');
            $deadline = microtime(true) + 3;
            while (!is_file($argv[1] . '/release') && microtime(true) < $deadline) { usleep(1000); }
            usleep(100000);
            file_put_contents($argv[1] . '/released', 'yes');
            $instance->release();
            PHP));
        $process = proc_open([PHP_BINARY, $launcher, $this->directory],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        try {
            $deadline = microtime(true) + 3;
            while (!is_file($this->directory . '/ready') && microtime(true) < $deadline) { usleep(1000); }
            self::assertFileExists($this->directory . '/ready');
            $next = new RuntimeInstance($this->directory, 'dev');
            self::assertTrue($next->isOccupied());
            $this->fixture('release', 'yes');
            self::assertTrue($next->waitForRelease(1));
            self::assertFileExists($this->directory . '/released');
            self::assertFalse($next->isOccupied());
            $next->acquire();
            $next->release();
        } finally {
            if (proc_get_status($process)['running']) { proc_terminate($process, SIGKILL); }
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    public function testOnlyStartupWithLockCanDiscardEvenMalformedPreviousDescription(): void
    {
        $old = new RuntimeInstance($this->directory, 'dev');
        $old->acquire();
        $next = new RuntimeInstance($this->directory, 'dev');
        file_put_contents($old->path(), 'broken json');
        try {
            $next->clearPreviousDescription();
            self::fail('未持锁的实例不能删除运行描述');
        } catch (LogicException $error) {
            self::assertSame('broken json', file_get_contents($old->path()));
        } finally {
            $old->release();
        }
        $next->acquire();
        try {
            self::assertFileExists($old->path(), '单独取锁不清理运行描述');
            $next->clearPreviousDescription();
            self::assertFileDoesNotExist($old->path());
            $next->publish(['masterPid' => getmypid(), 'socketPath' => '/tmp/test.sock', 'pidFile' => '/tmp/test.pid']);
            self::assertSame($next->runId, $next->read()['runId']);
        } finally {
            $next->release();
        }
    }

    public function testSerializedProtocolVersionIsPublishedAndOldJsonProtocolIsRejected(): void
    {
        $instance = new RuntimeInstance($this->directory, 'dev');
        $instance->acquire();
        try {
            $instance->publish(['masterPid' => getmypid(), 'socketPath' => '/tmp/test.sock', 'pidFile' => '/tmp/test.pid']);
            $description = $instance->read();
            self::assertSame(3, $description['protocolVersion']);
            $description['protocolVersion'] = 2;
            file_put_contents($instance->path(), json_encode($description, JSON_THROW_ON_ERROR));
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('unsupported runtime information');
            $instance->read();
        } finally {
            $instance->release();
        }
    }

    public function testDescriptionPreservesPidPathAndOldRunCannotRemoveIt(): void
    {
        $old = new RuntimeInstance($this->directory, 'dev');
        $current = new RuntimeInstance($this->directory, 'dev');
        $current->acquire();
        $current->publish(['masterPid' => getmypid(), 'socketPath' => '/tmp/test.sock', 'pidFile' => '/tmp/custom.pid']);
        self::assertSame('/tmp/custom.pid', $current->read()['pidFile']);
        $old->cleanup();
        self::assertFileExists($current->path());
        $current->cleanup();
        self::assertFileDoesNotExist($current->path());
        self::assertFileDoesNotExist(dirname($current->path()) . '/dev.lock');
        self::assertTrue($current->isOccupied());
        $current->release();
    }
}
