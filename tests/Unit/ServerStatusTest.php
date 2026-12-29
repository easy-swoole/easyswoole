<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Event\ExceptionEvent;
use EasySwoole\Command\Result\CommandResult as Result;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\Utility;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ServerStatusTest extends TestCase
{
    private function execute(mixed $data, string $status = 'ok'): Result
    {
        $package = new BridgeReply($status, 'Bridge unavailable', $data);
        $command = new ServerCommand(new RuntimeStub([$package]));
        $app = new Application();
        $app->addCommand($command);
        return $app->dispatch(['server', 'status']);
    }

    public function testReadableSectionsRetainAllMetricsAndRawData(): void
    {
        $data = ['env' => ['main server' => 'SWOOLE_WEB', 'listen address' => '127.0.0.1',
            'listen port' => 9501, 'daemonize' => false, 'reload_async' => true,
            'optional' => null, 'settings' => ['host' => 'http://localhost']],
            'runtime' => ['start_time' => 1700000000, 'worker_num' => 2, 'connection_num' => 0,
                'request_count' => 123, 'total_send_bytes' => 456, 'coroutine_num' => 1,
                'new_metric' => 99]];
        $result = $this->execute($data);
        self::assertSame(0, $result->exitCode);
        self::assertSame($data, $result->data);
        self::assertStringContainsString("Server status\n\nEnvironment\n", $result->message);
        self::assertStringContainsString("\n\nRuntime\n", $result->message);
        foreach (['main server', 'listen address', 'listen port', 'daemonize', 'reload_async',
            'optional', 'settings', 'start_time', 'worker_num', 'connection_num', 'request_count',
            'total_send_bytes', 'coroutine_num', 'new_metric'] as $key) {
            self::assertMatchesRegularExpression('/' . preg_quote($key, '/') . ' +: /', $result->message);
        }
        foreach ([' : false', ' : true', ' : -', ' : 0', ' : 99', '{"host":"http://localhost"}', date('Y-m-d H:i:s', 1700000000)] as $value) {
            self::assertStringContainsString($value, $result->message);
        }
        self::assertStringNotContainsString('┌', $result->message);
        self::assertStringNotContainsString('│', $result->message);
        self::assertStringNotContainsString("\033", $result->message);
    }

    public function testStatusCleansOnlyDisplayedKeysAndValues(): void
    {
        $data = ['env' => ["\e[32m服务名\e[0m" => "\e[2K订单\n服务"], 'runtime' => []];
        $result = $this->execute($data);

        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString("\n  服务名 : 订单?服务\n", $result->message);
        self::assertSame($data, $result->data);
    }

    public static function binaryStatusValues(): iterable
    {
        yield '二进制 EOF' => ['package_eof', "\xAA\x55", '0xAA55', true];
        yield '换行 EOF' => ['package_eof', "\r\n", '0x0D0A', true];
        yield '含 NUL 的 EOF' => ['package_eof', "\0END", '0x00454E44', true];
        yield '其他非 UTF-8 配置' => ['binary_option', "\xFF\xFE", '0xFFFE', true];
        yield '其他含 NUL 的字符串' => ['binary_option', "a\0b", '0x610062', true];
        yield '运行数据中的二进制字符串' => ['binary_metric', "\xAA\0", '0xAA00', false];
    }

    #[DataProvider('binaryStatusValues')]
    public function testBinaryIsFormattedOnlyForDisplayAndRawDataIsUnchanged(string $key, string $value, string $hex, bool $environment): void
    {
        $data = ['env' => ['service' => '中文服务'], 'runtime' => ['worker_num' => 1]];
        $data[$environment ? 'env' : 'runtime'][$key] = $value;
        $result = $this->execute($data);
        self::assertSame(0, $result->exitCode);
        self::assertSame($data, $result->data);
        self::assertStringContainsString($key . ' : ' . $hex, $result->message);
        self::assertStringContainsString('中文服务', $result->message);
        self::assertTrue(mb_check_encoding($result->message, 'UTF-8'));
        self::assertStringNotContainsString("\0", $result->message);
    }

    public static function chineseStatusSections(): iterable
    {
        yield '环境配置含中文路径' => [[
            'document_root' => '/srv/站点/public', 'worker_num' => 8,
            'enable_static_handler' => true, 'request_count' => 10,
        ], true];
        yield '运行信息含中文字段和值' => [[
            '服务名' => '测试服务', 'worker_num' => 8,
            '状态' => '运行中', 'request_count' => 10,
        ], false];
        yield '中文字段比英文字段更宽' => [[
            '自定义服务站点目录名称' => '/srv/站点/public', 'worker_num' => 8,
            'mode' => 'dev', 'request_count' => 10,
        ], true];
    }

    #[DataProvider('chineseStatusSections')]
    public function testChineseStatusColumnsAlignByDisplayWidth(array $values, bool $environment): void
    {
        $rows = explode(PHP_EOL, Utility::formatStatusSection($values, $environment));
        self::assertCount(2, $rows);
        $rightKeys = ['worker_num', 'request_count'];
        $rightColumns = [];
        $leftColons = [];
        $rightColons = [];
        foreach ($rows as $index => $row) {
            $right = strpos($row, $rightKeys[$index]);
            self::assertNotFalse($right);
            // 按终端显示列比较，不能用字节偏移判断中文对齐。
            $rightColumns[] = mb_strwidth(substr($row, 0, $right), 'UTF-8');
            $leftColons[] = mb_strwidth(substr($row, 0, strpos($row, ' : ')), 'UTF-8');
            $rightColons[] = mb_strwidth(substr($row, 0, strpos($row, ' : ', $right)), 'UTF-8');
        }
        self::assertSame($rightColumns[0], $rightColumns[1]);
        self::assertSame($leftColons[0], $leftColons[1]);
        self::assertSame($rightColons[0], $rightColons[1]);
        foreach (array_keys($values) as $key) {
            self::assertStringContainsString($key, implode(PHP_EOL, $rows));
        }
        foreach ($values as $value) {
            if (is_string($value)) {
                self::assertStringContainsString($value, implode(PHP_EOL, $rows));
            }
        }
    }

    public static function asciiStatusSections(): iterable
    {
        yield '英文环境和独立路径' => [[
            'main server' => 'SWOOLE_WEB', 'listen address' => '127.0.0.1',
            'listen port' => 9501, 'daemonize' => false, 'optional' => null,
            'pid_file' => '/tmp/dev.pid', 'log_file' => '/tmp/dev.log',
        ], true, implode(PHP_EOL, [
            '  main server    : SWOOLE_WEB    listen address : 127.0.0.1',
            '  listen port    : 9501          daemonize      : false',
            '  optional       : -',
            '  pid_file       : /tmp/dev.pid',
            '  log_file       : /tmp/dev.log'
        ])];
        yield '英文运行指标和末尾单项' => [[
            'worker_num' => 8, 'request_count' => 10, 'max_request' => 1000,
            'reload_async' => true, 'optional' => null,
        ], false, implode(PHP_EOL, [
            '  worker_num    : 8       request_count : 10',
            '  max_request   : 1000    reload_async  : true',
            '  optional      : -'
        ])];
    }

    #[DataProvider('asciiStatusSections')]
    public function testAsciiStatusUsesPairedColumnsAndSeparatePathRows(array $values, bool $environment, string $expected): void
    {
        self::assertSame($expected, Utility::formatStatusSection($values, $environment));
    }

    public function testEmptyRuntimeAndMissingStartTimeAreSupported(): void
    {
        $result = $this->execute(['env' => [], 'runtime' => []]);
        self::assertSame(0, $result->exitCode);
        self::assertSame(2, substr_count($result->message, 'No data available.'));
        $result = $this->execute(['env' => [], 'runtime' => ['worker_num' => 1]]);
        self::assertSame(0, $result->exitCode);
        self::assertStringNotContainsString('start_time', $result->message);
    }

    public function testZeroStartTimeIsShownAsUnknown(): void
    {
        $result = $this->execute(['env' => [], 'runtime' => ['start_time' => 0]]);
        self::assertMatchesRegularExpression('/start_time +: -/', $result->message);
    }

    public function testRuntimeEvenItemsAndLongValuesDoNotOverlap(): void
    {
        $value = str_repeat('x', 100);
        $result = $this->execute(['env' => ['main server' => 'SWOOLE_WEB', 'listen port' => 9501],
            'runtime' => ['first' => $value, 'second' => 2, 'third' => 3, 'fourth' => 4]]);
        $runtime = explode("\n\nRuntime\n", $result->message)[1];
        $rows = explode(PHP_EOL, $runtime);
        self::assertCount(2, $rows);
        self::assertStringContainsString($value . '    second', $rows[0]);
        self::assertSame(strpos($rows[0], 'second'), strpos($rows[1], 'fourth'));
        self::assertMatchesRegularExpression('/main server +: SWOOLE_WEB +listen port +: 9501/', $result->message);
    }

    public function testEnvironmentPairsOrdinaryItemsAndKeepsEachPathOnItsOwnLine(): void
    {
        $paths = [
            'pid_file' => '/var/run/' . str_repeat('a', 100) . '/app.pid',
            'log_file' => '/var/log/app.swoole.log',
            'temp dir' => '/var/tmp/app',
            'log dir' => '/var/log/app',
        ];
        $environment = ['main server' => 'SWOOLE_WEB', 'pid_file' => $paths['pid_file'],
            'listen address' => '127.0.0.1', 'log_file' => $paths['log_file'],
            'listen port' => 9501, 'run mode' => 'dev', 'temp dir' => $paths['temp dir'],
            'log dir' => $paths['log dir'], 'daemonize' => false];
        $result = $this->execute(['env' => $environment, 'runtime' => []]);
        $section = explode("\n\nRuntime\n", explode("\n\nEnvironment\n", $result->message)[1])[0];
        $rows = explode(PHP_EOL, $section);
        self::assertCount(7, $rows);
        self::assertMatchesRegularExpression('/main server +: SWOOLE_WEB +listen address +: 127.0.0.1/', $rows[0]);
        self::assertMatchesRegularExpression('/listen port +: 9501 +run mode +: dev/', $rows[1]);
        self::assertStringContainsString('daemonize', $rows[2]);
        self::assertSame(1, substr_count($rows[2], ' : '));
        foreach (array_keys($paths) as $index => $key) {
            self::assertMatchesRegularExpression('/^  ' . preg_quote($key, '/') . ' +: ' . preg_quote($paths[$key], '/') . '$/', $rows[$index + 3]);
        }
        self::assertSame($environment, $result->data['env']);
        self::assertSame(strpos($rows[0], 'listen address'), strpos($rows[1], 'run mode'));
        self::assertLessThan(80, strlen($rows[0]));
    }

    public function testEnvironmentContainingOnlyPathsStillDisplaysThem(): void
    {
        $result = $this->execute(['env' => ['pid_file' => '/tmp/app.pid', 'log_file' => '/tmp/app.log'], 'runtime' => []]);
        self::assertMatchesRegularExpression('/pid_file +: \/tmp\/app.pid\n  log_file +: \/tmp\/app.log/', $result->message);
        self::assertStringNotContainsString('pid_file : /tmp/app.pid    log_file', $result->message);
    }

    public function testBridgeFailureSetsCommandFailure(): void
    {
        $result = $this->execute(null, 'error');
        self::assertSame(1, $result->exitCode);
        self::assertSame('Bridge unavailable', $result->message);
    }

    public static function malformed(): iterable
    {
        yield [null];
        yield [[]];
        yield [['env' => [], 'runtime' => 'invalid']];
        yield [['env' => null, 'runtime' => []]];
    }

    #[DataProvider('malformed')]
    public function testMalformedResponseIsReported(mixed $data): void
    {
        $result = $this->execute($data);
        self::assertSame(1, $result->exitCode);
        self::assertSame('invalid server status returned by Bridge', $result->message);
    }

    public function testRequestExceptionReachesCommandRunnerObserver(): void
    {
        $error = new RuntimeException('connection error', 0, new LogicException('original cause'));
        $command = new ServerCommand(new RuntimeStub([$error]));
        $runner = new class extends CommandRunner {
            protected function initializeRuntime(?string $mode): void {}
        };
        $runner->registry()->replace($command->definition(), static fn () => $command);
        $events = [];
        $runner->onException(static function (ExceptionEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $result = $runner->dispatch(['server', 'status', '--mode=dev']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('connection error', $result->message);
        self::assertCount(1, $events);
        self::assertSame($error, $events[0]->error);
        self::assertSame('server', $events[0]->command);
        self::assertSame('status', $events[0]->action);
        self::assertSame('dev', $events[0]->input->option('mode'));
    }
}
