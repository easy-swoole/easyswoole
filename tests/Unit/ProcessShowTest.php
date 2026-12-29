<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\Command\Application;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Test\Support\RuntimeStub;
use PHPUnit\Framework\TestCase;

final class ProcessShowTest extends TestCase
{
    public function testRegistryMillisecondsAndMissingSamplesAreRenderedWithoutChangingData(): void
    {
        $rows = [['processId' => 'worker', 'pid' => 123, 'generation' => 2, 'processName' => 'worker.0',
            'processGroup' => 'workers', 'registeredAt' => 1700000000123, 'memoryUsage' => 4096,
            'lastHeartbeatAt' => null, 'lastHeartbeatDelayMs' => null, 'maxHeartbeatDelayMs' => null,
            'maxHeartbeatDelayAt' => null]];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);
        self::assertSame($rows, $result->data);
        self::assertStringContainsString(date('Y-m-d H:i:s', 1700000000), $result->message);
        self::assertStringContainsString('Heartbeat -   Heartbeat age -   Reporter active', $result->message);
        self::assertStringEndsWith('Last delay -   Max delay -', $result->message);
        self::assertStringContainsString('Memory 4 KB', $result->message);
    }

    public function testHeartbeatAgeIsIndependentOfLastAndMaximumDelay(): void
    {
        $heartbeatAt = (int) (microtime(true) * 1000) - 3250;
        $maxDelayAt = $heartbeatAt - 60000;
        $rows = [['processId' => 'worker', 'pid' => 123, 'generation' => 1, 'processName' => 'worker.0',
            'processGroup' => 'workers', 'lastHeartbeatAt' => $heartbeatAt, 'lastHeartbeatDelayMs' => 0,
            'maxHeartbeatDelayMs' => 500, 'maxHeartbeatDelayAt' => $maxDelayAt]];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);

        self::assertSame($rows, $result->data);
        self::assertStringContainsString('Heartbeat ' . date('Y-m-d H:i:s', intdiv($heartbeatAt, 1000)), $result->message);
        self::assertSame(1, preg_match('/Heartbeat age (\d+)ms/', $result->message, $matches));
        self::assertGreaterThanOrEqual(3250, (int) $matches[1]);
        self::assertLessThanOrEqual((int) (microtime(true) * 1000) - $heartbeatAt, (int) $matches[1]);
        self::assertStringContainsString('Last delay 0ms   Max delay 500ms at ' . date('Y-m-d H:i:s', intdiv($maxDelayAt, 1000)), $result->message);
    }

    public function testShowDoesNotRequireTerminationIdentity(): void
    {
        $rows = [['pid' => 123, 'processName' => 'worker.0', 'processGroup' => 'workers']];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);

        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('worker.0  PID 123  Generation -', $result->message);
        self::assertSame($rows, $result->data);
    }

    public function testShowRejectsNonArrayProcessList(): void
    {
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success('invalid')])));
        $result = $app->dispatch(['process', 'show']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('invalid process list returned by Bridge', $result->message);
    }

    public function testUnavailableBridgeResultIsPreserved(): void
    {
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::failure('offline')])));
        $result = $app->dispatch(['process', 'show']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('offline', $result->message);
    }

    public function testNumericAndNamedGroupsAreDisplayedWithoutChangingData(): void
    {
        $rows = [
            ['processName' => 'worker.0', 'processGroup' => '1001'],
            ['processName' => 'consumer', 'processGroup' => 'queue'],
            ['processName' => 'worker.1', 'processGroup' => '1001'],
        ];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);

        self::assertSame(0, $result->exitCode, $result->message);
        self::assertStringContainsString('1001 (2)', $result->message);
        self::assertStringContainsString('queue (1)', $result->message);
        self::assertSame($rows, $result->data);
    }

    public function testProcessNamesAndGroupsCannotInjectTerminalControls(): void
    {
        $rows = [['processId' => 'worker', 'pid' => 123, 'generation' => 2,
            'processName' => "bad\e[31m\nname", 'processGroup' => "\e[2Kgroup\tname"]];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);
        self::assertStringNotContainsString("\e", $result->message);
        self::assertStringContainsString('bad?name  PID 123  Generation 2', $result->message);
        self::assertStringContainsString("\ngroup?name (1)", $result->message);
        self::assertSame($rows, $result->data);
    }

}
