<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use EasySwoole\EasySwoole\Utility\DefaultLogger;
use PHPUnit\Framework\Attributes\DataProvider;

final class DefaultLoggerTest extends FilesystemTestCase
{
    public static function prefixes(): iterable
    {
        yield 'with prefix' => ['dev', 'dev.log_'];
        yield 'null prefix' => [null, 'log_'];
        yield 'empty prefix' => ['', 'log_'];
    }

    #[DataProvider('prefixes')]
    public function testMonthlyFileAppendsEntries(?string $prefix, string $stem): void
    {
        $logger = new DefaultLogger($this->directory, $prefix);
        self::assertTrue($logger->log('first', LogLevelEnum::WARNING, 'app'));
        self::assertTrue($logger->log('second'));
        $files = glob($this->directory . '/' . $stem . '*.log');
        self::assertCount(1, $files);
        $contents = file_get_contents($files[0]);
        self::assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]\[WARNING\]\[app\]:first\n/', $contents);
        self::assertStringContainsString('[INFO][debug]:second' . "\n", $contents);
        self::assertSame(2, substr_count($contents, "\n"));
    }

    public function testFileWriteFailureReturnsFalseAndKeepsWarning(): void
    {
        // 用目录占据目标文件路径，确保不同用户权限下都能稳定触发写入失败。
        mkdir($this->directory . '/log_' . date('Ym') . '.log');
        $logger = new DefaultLogger($this->directory, null);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];
            return true;
        });
        try {
            self::assertFalse($logger->log('message'));
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        self::assertSame(E_WARNING, $warnings[0][0]);
        self::assertStringContainsString('file_put_contents', $warnings[0][1]);
    }

    public function testCoroutineWriteWithoutHooksWaitsForFileLockAndReportsFailure(): void
    {
        $script = $this->fixture('coroutine-log.php', <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
            use EasySwoole\EasySwoole\Utility\DefaultLogger;
            use Swoole\Coroutine;
            use Swoole\Runtime;
            use Swoole\Timer;
            use function Swoole\Coroutine\run;

            require $argv[1];
            $directory = $argv[2];
            swoole_async_set(['log_file' => $directory . '/swoole.log']);
            Runtime::enableCoroutine(0);
            $path = $directory . '/dev.log_' . date('Ym') . '.log';
            $handle = fopen($path, 'ab');
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('cannot acquire test file lock');
            }
            $released = false;
            $ticks = 0;
            $result = [];
            run(static function () use ($directory, $handle, &$released, &$ticks, &$result): void {
                Runtime::enableCoroutine(0);
                $timer = Timer::tick(10, static function () use (&$ticks): void {
                    ++$ticks;
                });
                Coroutine::create(static function () use ($handle, &$released): void {
                    Coroutine::sleep(.05);
                    fwrite($handle, "holder\n");
                    flock($handle, LOCK_UN);
                    fclose($handle);
                    $released = true;
                });
                try {
                    $logger = new DefaultLogger($directory, 'dev');
                    $result['success'] = $logger->log('message', LogLevelEnum::WARNING, 'app');
                    $result['waitedForUnlock'] = $released;
                    $result['failure'] = (new DefaultLogger($directory . '/missing', null))->log('failure');
                    $result['hooks'] = Runtime::getHookFlags();
                } finally {
                    Timer::clear($timer);
                }
            });
            $result['ticks'] = $ticks;
            $result['contents'] = file_get_contents($path);
            echo json_encode($result, JSON_THROW_ON_ERROR);
            PHP);
        $process = proc_open([PHP_BINARY, $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $this->directory],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->directory);
        self::assertIsResource($process);
        // 若退回同步阻塞锁，子进程会挂住；父进程限时回收，避免 PHPUnit 一起阻塞。
        $deadline = microtime(true) + 5;
        try {
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
        } finally {
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
        }
        self::assertFalse($status['running'], '日志写入等待文件锁时阻塞了协程调度');
        self::assertSame(0, $exitCode >= 0 ? $exitCode : $status['exitcode'], $output . $error);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $result['hooks']);
        self::assertTrue($result['success']);
        self::assertTrue($result['waitedForUnlock']);
        self::assertFalse($result['failure']);
        self::assertGreaterThan(0, $result['ticks']);
        self::assertMatchesRegularExpression('/^holder\n\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]\[WARNING\]\[app\]:message\n$/', $result['contents']);
    }

    public static function consoleMessages(): iterable
    {
        yield 'ordinary text' => ['ordinary message', 'cli'];
        yield 'percentage' => ['100% complete', 'cli'];
        yield 'format placeholders' => ['literal %s %d %1$s', 'cli'];
        yield 'double percent' => ['literal %% remains unchanged', 'cli'];
        yield 'trailing percent' => ['progress: 50%', 'cli'];
        yield 'category placeholders' => ['message', 'category-%s-%d'];
    }

    #[DataProvider('consoleMessages')]
    public function testConsoleUsesDataAsText(string $message, string $category): void
    {
        $logger = new DefaultLogger($this->directory, null);
        ob_start();
        try {
            self::assertTrue($logger->console($message, LogLevelEnum::NOTICE, $category));
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString("[NOTICE][{$category}]:{$message}", $output);
        self::assertStringEndsWith("\n", $output);
    }
}
