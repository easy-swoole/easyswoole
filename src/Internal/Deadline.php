<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal;

use InvalidArgumentException;
use RuntimeException;

/** @internal 单次操作的单调时钟预算，预算耗尽后禁止继续发起阻塞操作。 */
final class Deadline
{
    private function __construct(private readonly float $end) {}

    /** 接收请求后才确定时限时，可沿用原来的单调时钟起点。 */
    public static function after(float $seconds, ?float $startedAt = null): self
    {
        if (!is_finite($seconds) || $seconds <= 0) {
            throw new InvalidArgumentException('timeout must be positive and finite');
        }
        return new self(($startedAt ?? hrtime(true) / 1e9) + $seconds);
    }

    public function remaining(): float
    {
        $remaining = $this->remainingOrZero();
        if ($remaining <= 0) {
            throw new RuntimeException('operation timed out');
        }
        return $remaining;
    }

    /** 轮询结束时由调用方根据等待的资源给出具体提示。 */
    public function remainingOrZero(): float
    {
        return max(0.0, $this->end - hrtime(true) / 1e9);
    }
}
