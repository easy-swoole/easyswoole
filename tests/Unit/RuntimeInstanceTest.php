<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use RuntimeException;

final class RuntimeInstanceTest extends FilesystemTestCase
{
    public function testOnlyOneInstanceOwnsTempDirectoryAndMode(): void
    {
        $first = new RuntimeInstance($this->directory, 'dev');
        $second = new RuntimeInstance($this->directory, 'dev');
        $first->acquire();
        try {
            $second->acquire();
            self::fail('duplicate instance must be rejected');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('already running', $error->getMessage());
        }
        $first->release();
        $second->acquire();
        $second->release();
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
            $this->fixture('release', 'yes');
            $next = new RuntimeInstance($this->directory, 'dev');
            $next->acquire(1);
            try {
                self::assertFileExists($this->directory . '/released');
            } finally {
                $next->release();
            }
        } finally {
            if (proc_get_status($process)['running']) { proc_terminate($process, SIGKILL); }
            fclose($pipes[1]);
            proc_close($process);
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
        $current->release();
    }
}
