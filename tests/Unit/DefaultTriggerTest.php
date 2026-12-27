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

    public function testThrowableIncludesLocationAndCustomCategory(): void
    {
        $exception = new RuntimeException('failure');
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->with(
            "failure at file:{$exception->getFile()} line:{$exception->getLine()}", LogLevelEnum::ERROR, 'custom'
        )->willReturn(true);
        $this->installLogger($handler);
        (new DefaultTrigger())->throwable($exception, 'custom');
    }

    public function testThrowableDefaultsToTriggerCategory(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->with(self::stringContains('failure at file:'), LogLevelEnum::ERROR, 'trigger')->willReturn(true);
        $this->installLogger($handler);
        (new DefaultTrigger())->throwable(new RuntimeException('failure'));
    }
}
