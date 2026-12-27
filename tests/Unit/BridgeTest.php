<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Internal\Bridge\{BaseService, BridgeProcess};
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

    public function testSingletonRegistrationDoesNotInitializeCoreOrCreateProcessResources(): void
    {
        $bridge = Bridge::getInstance();
        $calls = 0;
        $bridge->register('app.stats', static function (array $arguments) use (&$calls): BridgeReply {
            $calls++;
            return BridgeReply::success($arguments);
        });
        self::assertSame($bridge, Bridge::getInstance());
        self::assertSame(0, $calls);
        self::assertFalse(class_exists(Core::class, false));
        self::assertFalse(defined('EASYSWOOLE_TEMP_DIR'));
        self::assertSame(['store' => 'default'], $bridge->dispatch('app.stats', ['store' => 'default'])->data);
        self::assertSame(1, $calls);
    }

    public function testDuplicateRegistrationFailsAndPreservesOriginalHandler(): void
    {
        $bridge = new Bridge();
        $bridge->register('app.stats', static fn (array $arguments): BridgeReply => BridgeReply::success('original'));
        try {
            $bridge->register('app.stats', static fn (array $arguments): BridgeReply => BridgeReply::success('replacement'));
            self::fail('同名动作不应覆盖原回调');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Bridge action already registered: app.stats', $error->getMessage());
        }
        self::assertSame('original', $bridge->dispatch('app.stats')->data);
    }

    public function testBridgeProcessHasStableRuntimeIdentityAndDefaultPacketSize(): void
    {
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        $bridge = new BridgeProcess(new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'produce'), $this->createStub(BaseService::class), new Bridge());
        self::assertSame('easyswoole.bridge', $bridge->getConfig()->getProcessId());
        self::assertSame('CustomApp.produce.Bridge', $bridge->getConfig()->getProcessName());
        self::assertSame('/tmp/CustomApp.produce.Bridge.sock', $bridge->getConfig()->getSocketFile());
        self::assertSame(4 * 1024 * 1024, $bridge->maxPacketSize);
    }

    public static function socketPaths(): iterable
    {
        $length = 100 - strlen('/CustomApp.dev.Bridge.sock') - 1;
        yield '完整路径恰好 100 字节' => ['/' . str_repeat('a', $length), true];
        yield '完整路径超过 100 字节' => ['/' . str_repeat('a', $length + 1), false];
        yield '按 UTF-8 字节数限制' => ['/' . str_repeat('中', 26), false];
    }

    #[DataProvider('socketPaths')]
    public function testSocketPathIsValidatedBeforeProcessCreation(string $directory, bool $valid): void
    {
        define('EASYSWOOLE_TEMP_DIR', $directory);
        if (!$valid) {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Bridge unix socket path must not exceed 100 bytes');
        }
        $bridge = new BridgeProcess(new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev'), $this->createStub(BaseService::class), new Bridge());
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
        new BridgeProcess(new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev'), $this->createStub(BaseService::class), new Bridge());
    }

    public function testCustomPositivePacketSizeIsPreserved(): void
    {
        define('EASYSWOOLE_TEMP_DIR', '/tmp');
        Config::getInstance()->setConf('BRIDGE.maxPacketSize', 8192);
        $bridge = new BridgeProcess(new RuntimeInstance(EASYSWOOLE_TEMP_DIR, 'dev'), $this->createStub(BaseService::class), new Bridge());
        self::assertSame(8192, $bridge->maxPacketSize);
    }
}
