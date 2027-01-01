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
        yield 'zero prefix' => ['0', '0.log_'];
        yield 'null prefix' => [null, 'log_'];
        yield 'empty prefix' => ['', 'log_'];
    }

    #[DataProvider('prefixes')]
    public function testMonthlyFileAppendsEntries(?string $prefix, string $stem): void
    {
        $logger = new DefaultLogger($this->directory, $prefix);
        self::assertTrue($logger->log('first', LogLevelEnum::WARNING, 'app'));
        self::assertTrue($logger->log('second'));
        self::assertTrue($logger->log('third', LogLevelEnum::INFO, '0'));
        $files = glob($this->directory . '/' . $stem . '*.log');
        self::assertCount(1, $files);
        $contents = file_get_contents($files[0]);
        self::assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]\[WARNING\]\[app\]:first\n/', $contents);
        self::assertStringContainsString('[INFO][debug]:second' . "\n", $contents);
        self::assertStringContainsString('[INFO][0]:third' . "\n", $contents);
        self::assertSame(3, substr_count($contents, "\n"));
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

    public static function consoleEnvironments(): iterable
    {
        yield '真实终端保留颜色' => [true, false, true];
        yield '重定向到文件不带颜色' => [false, false, false];
        yield '终端设置 NO_COLOR 不带颜色' => [true, true, false];
    }

    #[DataProvider('consoleEnvironments')]
    public function testConsoleColorFollowsStdout(bool $terminal, bool $noColor, bool $colored): void
    {
        $script = $this->fixture('console-log.php', <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
            use EasySwoole\EasySwoole\ServerManager;
            use EasySwoole\EasySwoole\Utility\DefaultLogger;

            require $argv[1];
            // 仅设置子进程环境，避免宿主终端的配置影响断言。
            putenv('TERM=xterm-256color');
            putenv($argv[2] === '1' ? 'NO_COLOR=' : 'NO_COLOR');
            $logger = new DefaultLogger(__DIR__, null);
            $returns = [];
            foreach ([LogLevelEnum::INFO, LogLevelEnum::NOTICE, LogLevelEnum::WARNING, LogLevelEnum::ERROR] as $level) {
                $returns[] = $logger->console('中文 100% literal %s', $level, 'cli');
            }
            fwrite(STDERR, json_encode([
                'terminal' => stream_isatty(STDOUT),
                'serverManagerLoaded' => class_exists(ServerManager::class, false),
                'returns' => $returns,
            ], JSON_THROW_ON_ERROR));
            PHP);
        $outputFile = $this->directory . '/stdout.log';
        $process = proc_open([PHP_BINARY, $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $noColor ? '1' : '0'],
            [0 => ['file', '/dev/null', 'r'], 1 => $terminal ? ['pty'] : ['file', $outputFile, 'w'], 2 => ['pipe', 'w']],
            $pipes, $this->directory);
        self::assertIsResource($process);
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $output = '';
        $error = '';
        $deadline = microtime(true) + 5;
        try {
            do {
                if ($terminal) {
                    $output .= stream_get_contents($pipes[1]);
                }
                $error .= stream_get_contents($pipes[2]);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
        } finally {
            if ($status['running']) {
                proc_terminate($process, SIGKILL);
            }
            if ($terminal) {
                $output .= stream_get_contents($pipes[1]);
            }
            $error .= stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exitCode = proc_close($process);
        }
        self::assertFalse($status['running'], '控制台日志子进程未及时退出');
        self::assertSame(0, $exitCode >= 0 ? $exitCode : $status['exitcode'], $error);
        $result = json_decode($error, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($terminal, $result['terminal']);
        self::assertFalse($result['serverManagerLoaded']);
        self::assertSame([true, true, true, true], $result['returns']);
        if (!$terminal) {
            $output = file_get_contents($outputFile);
        }
        // 只归一化终端换行和时间，精确检查各级颜色及日志正文。
        $output = str_replace("\r\n", "\n", $output);
        $output = preg_replace('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]/', '[time]', $output);
        $expected = '';
        foreach (['INFO' => '0;32', 'NOTICE' => '0;33', 'WARNING' => '0;31', 'ERROR' => '97;41'] as $level => $color) {
            $line = "[time][{$level}][cli]:中文 100% literal %s";
            $expected .= ($colored ? "\033[{$color}m{$line}\033[0m" : $line) . "\n";
        }
        self::assertSame($expected, $output);
    }

    public static function consoleMessages(): iterable
    {
        yield 'ordinary text' => ['ordinary message', 'cli'];
        yield 'percentage' => ['100% complete', 'cli'];
        yield 'format placeholders' => ['literal %s %d %1$s', 'cli'];
        yield 'double percent' => ['literal %% remains unchanged', 'cli'];
        yield 'trailing percent' => ['progress: 50%', 'cli'];
        yield 'category placeholders' => ['message', 'category-%s-%d'];
        yield '数字零分类' => ['message', '0'];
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
