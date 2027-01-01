<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Support;

use EasySwoole\EasySwoole\Internal\Command\ProcessControlService;

/** 测试中只记录本机信号，避免操作真实进程。 */
final class ProcessControlStub extends ProcessControlService
{
    public array $signals = [];

    public function __construct(private array $denied = []) {}

    protected function signal(int $pid, int $signal): bool
    {
        $this->signals[] = [$pid, $signal];
        return $signal !== 0 && !in_array($pid, $this->denied, true);
    }

    protected function signalError(): int
    {
        return end($this->signals)[1] === 0 ? self::ESRCH : 1;
    }
}
