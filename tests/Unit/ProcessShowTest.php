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
            'lastHeartbeatDelayMs' => 250, 'maxHeartbeatDelayMs' => 500]];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);
        self::assertSame($rows, $result->data);
        self::assertStringContainsString(date('Y-m-d H:i:s', 1700000000), $result->message);
        self::assertStringContainsString('Heartbeat -', $result->message);
        self::assertStringContainsString('Delay 250ms', $result->message);
        self::assertStringContainsString('Memory 4 KB', $result->message);
    }

    public function testUnavailableBridgeResultIsPreserved(): void
    {
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::failure('offline')])));
        $result = $app->dispatch(['process', 'show']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('offline', $result->message);
    }
    public function testProcessNamesAndGroupsCannotInjectTerminalControls(): void
    {
        $rows = [['processId' => 'worker', 'pid' => 123, 'generation' => 2,
            'processName' => "bad\e[31m\nname", 'processGroup' => "group\tname"]];
        $app = new Application();
        $app->addCommand(new ProcessCommand(new RuntimeStub([BridgeReply::success($rows)])));
        $result = $app->dispatch(['process', 'show']);
        self::assertStringNotContainsString("\e", $result->message);
        self::assertStringContainsString('bad?[31m?name  PID 123  Generation 2', $result->message);
        self::assertStringContainsString('group?name', $result->message);
        self::assertSame($rows, $result->data);
    }

}
