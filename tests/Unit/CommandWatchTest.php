<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Terminal;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\CrontabCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\TaskCommand;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommandWatchTest extends FrameworkTestCase
{
    public static function tables(): iterable
    {
        yield '运行指标在前，环境配置保留二进制展示' => [
            ServerCommand::class, ['server', 'status'], 'serverStatus',
            ['env' => ['package_eof' => "\r\n", 'daemonize' => false], 'runtime' => ['request_count' => 42, 'worker_num' => 2]],
            'Section Key Value', 'Runtime request_count 42', 'Environment package_eof 0x0D0A', 'Environment daemonize false',
        ];
        yield '省略服务前缀，区分零延迟和无采样' => [
            ProcessCommand::class, ['process', 'show'], 'processInfo',
            [
                'first' => ['pid' => 101, 'processName' => 'CustomApp.dev.Worker.0', 'memoryUsage' => 4096,
                    'lastHeartbeatDelayMs' => 0, 'maxHeartbeatDelayMs' => 560],
                'second' => ['pid' => 102, 'processName' => 'CustomApp.dev.Worker.1'],
                'third' => ['pid' => 103, 'processName' => 'CustomApp.dev.TaskWorker.0'],
                'custom' => ['pid' => 104, 'processName' => "\e[32m队列\e[0m\n消费", 'shutdownAt' => 123],
            ],
            'PID Name Reporter Memory Age(ms) Last(ms) Max(ms)', '101 Worker.0 active 4 KB - 0 560',
            '103 TaskWorker.0 active', '104 队列?消费 stopped - - - -',
        ];
        $worker = ['running' => 1, 'success' => 12, 'fail' => 0, 'accepting' => 1];
        yield 'Task 保留 Worker 下标和接单状态' => [
            TaskCommand::class, ['task', 'show'], 'taskStatus',
            [0 => ['pid' => 201] + $worker, 1 => ['pid' => 202] + $worker,
                3 => ['pid' => 203] + $worker, 5 => ['pid' => 204, 'accepting' => 0] + $worker],
            'PID Worker State Running Success Fail Started', '201 0 accepting 1 12 0 -',
            '203 3 accepting', '204 5 draining 1 12 0 -',
        ];
        yield 'Crontab 保留任务名、次数和暂停状态' => [
            CrontabCommand::class, ['crontab', 'show'], 'crontabInfo',
            ["\e[32m订单\e[0m" => ['taskRunTimes' => 3], 'clear' => [], 'fetch' => [], 'archive' => ['isStop' => 1]],
            'Name State Runs Last run Next run', '订单 running 3 - -', 'fetch running', 'archive stopped 0 - -',
        ];
    }

    #[DataProvider('tables')]
    public function testPageDownUsesTheSameSnapshotAndKeepsTheHeader(
        string $class, array $argv, string $action, array $data, string $header, string $first, string $third, string $last
    ): void {
        $runtime = new RuntimeStub([BridgeReply::success($data)]);
        $command = new $class($runtime);
        $runner = new class extends CommandRunner {
            protected function initializeRuntime(?string $mode): void {}
        };
        $runner->registry()->replace($command->definition(), static fn () => $command);
        // 六行终端只能展示两行记录。使用组件的实际刷新循环，只替换键盘和屏幕。
        $terminal = new class extends Terminal {
            public array $frames = [];
            private array $keys = ['pageDown', 'q'];
            public function open(): void {}
            public function close(): void {}
            public function dimensions(): array { return [6, 80]; }
            public function frame(string $text): void { $this->frames[] = preg_replace('/ +/', ' ', $text); }
            public function now(): float { return 0; }
            public function wait(float $seconds): bool { return true; }
            public function key(): ?string { return array_shift($this->keys); }
        };
        $result = $runner->dispatch([...$argv, '--watch'], new Console(terminal: $terminal));

        self::assertSame(0, $result->exitCode, $result->message ?? '');
        self::assertNull($result->message);
        self::assertSame($data, $result->data);
        self::assertSame([[$action, [], 3.0, null]], $runtime->calls);
        self::assertCount(2, $terminal->frames);
        [$before, $after] = $terminal->frames;
        self::assertStringContainsString("\n{$header}\n{$first}", $before);
        self::assertStringNotContainsString($last, $before);
        self::assertStringContainsString("\n{$header}\n{$third}", $after);
        self::assertStringEndsWith($last, $after);
        self::assertStringNotContainsString($first, $after);
    }
}
