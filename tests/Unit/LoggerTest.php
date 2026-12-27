<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\AbstractInterface\Log\LoggerInterface;
use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
use EasySwoole\EasySwoole\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LoggerTest extends TestCase
{
    public static function levels(): iterable
    {
        yield ['info', LogLevelEnum::INFO];
        yield ['notice', LogLevelEnum::NOTICE];
        yield ['warning', LogLevelEnum::WARNING];
        yield ['error', LogLevelEnum::ERROR];
    }

    #[DataProvider('levels')]
    public function testConvenienceMethodsNotifyOnceBeforeBothOutputsAndIgnoreListenerReturn(string $method, LogLevelEnum $level): void
    {
        $events = [];
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('console')->with('message', $level, 'app')
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'console';
                return true;
            });
        $handler->expects(self::once())->method('log')->with('message', $level, 'app')
            ->willReturnCallback(static function () use (&$events): bool {
                $events[] = 'log';
                return true;
            });
        $logger = new Logger($handler);
        $logger->onLog()->set('first', static function ($msg, $level, $category) use (&$events): bool {
            $events[] = ['first', $msg, $level, $category];
            return false;
        });
        $logger->onLog()->set('second', static function ($msg, $level, $category) use (&$events): void {
            $events[] = ['second', $msg, $level, $category];
        });
        self::assertTrue($logger->{$method}('message', 'app'));
        self::assertSame([
            ['first', 'message', $level, 'app'], ['second', 'message', $level, 'app'], 'console', 'log',
        ], $events);
    }

    public function testLevelFilterPreventsBothOutputs(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::never())->method('console');
        $handler->expects(self::never())->method('log');
        $logger = new Logger($handler);
        $logger->onLog()->set('listener', static function (): void {
            self::fail('级别过滤后不应触发日志通知');
        });
        self::assertSame([LogLevelEnum::ERROR], $logger->logLevels([LogLevelEnum::ERROR]));
        self::assertFalse($logger->info('filtered'));
    }

    public function testIgnoredCategoryPreventsBothOutputs(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::never())->method('console');
        $handler->expects(self::never())->method('log');
        $logger = new Logger($handler);
        $logger->onLog()->set('listener', static function (): void {
            self::fail('分类过滤后不应触发日志通知');
        });
        self::assertSame($logger, $logger->ignoreCategory(['noise']));
        self::assertSame(['noise'], $logger->ignoreCategory());
        self::assertFalse($logger->error('filtered', 'noise'));
    }

    public function testDisabledConsoleStillWritesLogAndReturnsHandlerResult(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::never())->method('console');
        $handler->expects(self::once())->method('log')->with('message', LogLevelEnum::INFO, null)->willReturn(false);
        $logger = new Logger($handler);
        $notifications = [];
        $logger->onLog()->set('listener', static function ($msg, $level, $category) use (&$notifications): void {
            $notifications[] = [$msg, $level, $category];
        });
        self::assertTrue($logger->displayConsole());
        self::assertSame($logger, $logger->displayConsole(false));
        self::assertFalse($logger->displayConsole());
        self::assertFalse($logger->info('message'));
        self::assertFalse($logger->console('message'));
        self::assertSame([['message', LogLevelEnum::INFO, null]], $notifications);
    }

    public function testDirectConsoleDoesNotNotifyLogListeners(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('console')->with('message', LogLevelEnum::NOTICE, 'app')->willReturn(true);
        $handler->expects(self::never())->method('log');
        $logger = new Logger($handler);
        $logger->onLog()->set('listener', static function (): void {
            self::fail('直接输出控制台不应触发日志通知');
        });
        self::assertTrue($logger->console('message', LogLevelEnum::NOTICE, 'app'));
    }

    public function testListenerExceptionPropagatesBeforeOutputs(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::never())->method('console');
        $handler->expects(self::never())->method('log');
        $logger = new Logger($handler);
        $logger->onLog()->set('first', static function (): void {
            throw new RuntimeException('listener failed');
        });
        $logger->onLog()->set('second', static function (): void {
            self::fail('前一回调抛出异常后不应继续通知');
        });
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('listener failed');
        $logger->info('message');
    }

    public function testEmptyLevelListAllowsAllLevels(): void
    {
        $handler = $this->createMock(LoggerInterface::class);
        $handler->expects(self::once())->method('log')->willReturn(true);
        $logger = new Logger($handler);
        $logger->displayConsole(false);
        $logger->logLevels([LogLevelEnum::ERROR]);
        $logger->logLevels([]);
        self::assertTrue($logger->info('allowed'));
    }
}
