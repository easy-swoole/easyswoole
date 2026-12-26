<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Bridge\{BaseService, Bridge};
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BridgeTest extends FrameworkTestCase
{
    public function testBridgeUsesNewProcessDefinitionAndStableRuntimeIdentity(): void
    {
        $bridge = new Bridge(new RuntimeInstance(RUNNING_ROOT, 'produce'), $this->createStub(BaseService::class));
        self::assertSame('easyswoole.bridge', $bridge->getConfig()->getProcessId());
        self::assertSame('CustomApp.produce.Bridge', $bridge->getConfig()->getProcessName());
        self::assertStringStartsWith('/tmp/bridge-', $bridge->getConfig()->getSocketFile());
        self::assertSame(4 * 1024 * 1024, $bridge->maxPacketSize);
    }
}
