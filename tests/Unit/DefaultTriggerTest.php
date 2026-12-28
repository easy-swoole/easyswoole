<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\AbstractInterface\Log\LoggerInterface;
use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
use EasySwoole\EasySwoole\AbstractInterface\Log\TriggerLocation;
use EasySwoole\EasySwoole\Logger;
use EasySwoole\EasySwoole\Utility\DefaultTrigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use LogicException;
use TypeError;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DefaultTriggerTest extends TestCase
{
    private function installLogger(LoggerInterface $handler): void
    {
        $logger = Logger::getInstance($handler);
        $logger->displayConsole(false);
    }

    public static function errorLevels(): iterable
    {
        foreach ([E_PARSE, E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR] as $code) {
            yield [$code, LogLevelEnum::ERROR];
        }
        foreach ([E_WARNING, E_USER_WARNING, E_COMPILE_WARNING, E_RECOVERABLE_ERROR] as $code) {
            yield [$code, LogLevelEnum::WARNING];
        }
        foreach ([E_NOTICE, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED] as $code) {
            yield [$code, LogLevelEnum::NOTICE];
        }
        yield [0, LogLevelEnum::INFO];
    }

    #[DataProvider('errorLevels')]
    public function testErrorLevelMappingAndLocation(int $code, LogLevelEnum $level): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->with('failure at file:app.php line:42', $level, 'trigger')->willReturn(true);
        $this->installLogger($handler);
        $location = new TriggerLocation();
        $location->setFile('app.php');
        $location->setLine(42);
        (new DefaultTrigger())->error('failure', $code, $location);
    }

    public static function locationCalls(): iterable
    {
        yield '普通调用' => [false];
        yield '内部函数回调' => [true];
    }

    #[DataProvider('locationCalls')]
    public function testAutomaticLocationPointsAtCaller(bool $internal): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $line = 0;
        $handler->expects(self::once())->method('log')->with(
            self::callback(static function (string $message) use (&$line): bool {
                return $message === 'failure at file:' . __FILE__ . ' line:' . $line;
            }), LogLevelEnum::ERROR, 'trigger'
        )->willReturn(true);
        $this->installLogger($handler);
        $trigger = new DefaultTrigger();
        if ($internal) {
            $line = __LINE__ + 1;
            array_map([$trigger, 'error'], ['failure']);
        } else {
            $line = __LINE__ + 1;
            $trigger->error('failure');
        }
    }

    public static function throwableCategories(): iterable
    {
        yield '默认分类' => [null, 'trigger'];
        yield '空字符串' => ['', 'trigger'];
        yield '数字零分类' => ['0', '0'];
        yield '自定义分类' => ['custom', 'custom'];
    }

    #[DataProvider('throwableCategories')]
    public function testThrowableSummaryIncludesTypeLocationAndCategoryWithoutTrace(?string $category, string $expected): void
    {
        $exception = new RuntimeException('failure');
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->with(
            "RuntimeException: failure in {$exception->getFile()}:{$exception->getLine()}", LogLevelEnum::ERROR, $expected
        )->willReturn(true);
        $this->installLogger($handler);
        (new DefaultTrigger())->throwable($exception, $category);
    }

    public static function previousChains(): iterable
    {
        yield '一层 previous' => [false];
        yield '多层 previous 包含 Error' => [true];
    }

    #[DataProvider('previousChains')]
    public function testThrowableChainIsLoggedOnceWithOrderedSummariesAndNoTrace(bool $nested): void
    {
        $cause = new LogicException('连接 Redis 超时');
        $previous = $nested ? new TypeError('数据转换失败', previous: $cause) : $cause;
        $exception = new RuntimeException('请求处理失败', previous: $previous);
        $expected = "RuntimeException: 请求处理失败 in {$exception->getFile()}:{$exception->getLine()}";
        if ($nested) {
            $expected .= PHP_EOL . "Previous TypeError: 数据转换失败 in {$previous->getFile()}:{$previous->getLine()}";
        }
        $expected .= PHP_EOL . "Previous LogicException: 连接 Redis 超时 in {$cause->getFile()}:{$cause->getLine()}";

        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->with($expected, LogLevelEnum::ERROR, 'custom')->willReturn(true);
        $this->installLogger($handler);
        (new DefaultTrigger())->throwable($exception, 'custom');
    }
}
