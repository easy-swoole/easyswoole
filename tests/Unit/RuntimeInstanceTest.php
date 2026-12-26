<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use RuntimeException;

final class RuntimeInstanceTest extends FilesystemTestCase
{
    public function testOnlyOneInstanceOwnsRootAndMode(): void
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
