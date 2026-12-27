<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Support;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

abstract class FilesystemTestCase extends TestCase
{
    protected string $directory;

    protected function setUp(): void
    {
        // 使用较短的独立目录，避免系统临时目录前缀占满 Unix Socket 的路径预算。
        $this->directory = '/tmp/easyswoole-unit-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function createProjectRoots(): void
    {
        define('EASYSWOOLE_ROOT', $this->directory . '/app');
        define('RUNNING_ROOT', $this->directory . '/runtime');
        mkdir(EASYSWOOLE_ROOT, 0700);
        mkdir(RUNNING_ROOT, 0700);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    protected function fixture(string $name, string $content): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    }
}
