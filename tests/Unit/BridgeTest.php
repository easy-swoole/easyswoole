<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Internal\Bridge\{BaseService, Bridge};
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BridgeTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        Config::getInstance()->load(['SERVER_NAME' => 'CustomApp']);
    }

    public function testBridgeUsesNewProcessDefinitionAndStableRuntimeIdentity(): void
    {
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        $bridge = new Bridge(new RuntimeInstance(RUNNING_ROOT, 'produce'), $this->createStub(BaseService::class));
        self::assertSame('easyswoole.bridge', $bridge->getConfig()->getProcessId());
        self::assertSame('CustomApp.produce.Bridge', $bridge->getConfig()->getProcessName());
        self::assertStringStartsWith('/tmp/bridge-', $bridge->getConfig()->getSocketFile());
        self::assertSame(4 * 1024 * 1024, $bridge->maxPacketSize);
    }

    public static function socketPaths(): iterable
    {
        yield '完整路径恰好 100 字节' => ['/' . str_repeat('a', 70), true];
        yield '完整路径超过 100 字节' => ['/' . str_repeat('a', 71), false];
        yield '按 UTF-8 字节数限制' => ['/' . str_repeat('中', 24), false];
    }

    #[DataProvider('socketPaths')]
    public function testSocketPathIsValidatedBeforeProcessCreation(string $directory, bool $valid): void
    {
        define('EASYSWOOLE_TEMP_DIR', $directory);
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Bridge unix socket path must not exceed 100 bytes');
        }
        $bridge = new Bridge(new RuntimeInstance(RUNNING_ROOT, 'dev'), $this->createStub(BaseService::class));
        self::assertSame(100, strlen($bridge->getConfig()->getSocketFile()));
    }

    public static function invalidPacketSizes(): iterable
    {
        yield '零' => [0];
        yield '负数' => [-1];
        yield '数字字符串' => ['4096'];
        yield '浮点数' => [4096.0];
        yield '布尔值' => [true];
        yield '数组' => [[]];
    }

    #[DataProvider('invalidPacketSizes')]
    public function testPacketSizeMustBeAPositiveInteger(mixed $value): void
    {
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        Config::getInstance()->setConf('BRIDGE.maxPacketSize', $value);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('BRIDGE.maxPacketSize must be a positive integer');
        new Bridge(new RuntimeInstance(RUNNING_ROOT, 'dev'), $this->createStub(BaseService::class));
    }

    public function testCustomPositivePacketSizeIsPreserved(): void
    {
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        Config::getInstance()->setConf('BRIDGE.maxPacketSize', 8192);
        $bridge = new Bridge(new RuntimeInstance(RUNNING_ROOT, 'dev'), $this->createStub(BaseService::class));
        self::assertSame(8192, $bridge->maxPacketSize);
    }
}
