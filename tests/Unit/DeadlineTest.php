<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Deadline;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DeadlineTest extends TestCase
{
    public static function invalidTimeouts(): iterable
    {
        yield [0.0];
        yield [-1.0];
        yield [INF];
        yield [-INF];
        yield [NAN];
    }

    #[DataProvider('invalidTimeouts')]
    public function testInvalidTimeoutIsRejected(float $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        Deadline::after($seconds);
    }

    public function testReadingRemainingTimeDoesNotResetBudget(): void
    {
        $deadline = Deadline::after(10, hrtime(true) / 1e9 - 5);
        $first = $deadline->remaining();
        self::assertGreaterThan(0, $first);
        self::assertLessThanOrEqual(5, $first);
        self::assertLessThanOrEqual($first, $deadline->remaining());
    }

    public function testElapsedBudgetThrowsInsteadOfReturningZeroOrNegative(): void
    {
        $deadline = Deadline::after(1, hrtime(true) / 1e9 - 2);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('operation timed out');
        $deadline->remaining();
    }
}
