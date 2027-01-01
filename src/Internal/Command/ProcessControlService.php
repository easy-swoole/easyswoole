<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/** 本机进程控制。目标选择、实例校验、等待和结果展示由各命令负责。 */
class ProcessControlService
{
    // 超过有符号 pid_t 的值传给 posix_kill 时可能被截断成进程组信号。
    protected const MAX_PID = 2147483647;
    private const EPERM = 1;
    protected const ESRCH = 3;

    public function exists(int $pid): bool
    {
        if ($this->signal($pid, 0)) {
            return true;
        }
        $error = $this->signalError();
        return match ($error) {
            self::ESRCH => false,
            self::EPERM => true,
            default => throw new RuntimeException("cannot check PID {$pid}: " . posix_strerror($error)),
        };
    }

    /** 先校验整批 PID，重复目标只发一次。成功仅表示信号已发送。 */
    public function terminate(array $processes, int $signal): array
    {
        if (!in_array($signal, [SIGTERM, SIGKILL], true)) {
            throw new InvalidArgumentException('unsupported termination signal');
        }
        $targets = [];
        foreach ($processes as $row) {
            $pid = $row['pid'] ?? null;
            if (!is_int($pid) || $pid <= 0 || $pid > self::MAX_PID) {
                throw new UnexpectedValueException('invalid process PID');
            }
            $targets[$pid] ??= $row;
        }
        $results = [];
        foreach ($targets as $pid => $row) {
            $sent = $this->signal($pid, $signal);
            $results[] = [
                'signal' => $signal,
                'code' => $sent ? 'ok' : 'error',
                'message' => $sent ? 'signal sent' : 'signal failed: ' . posix_strerror($this->signalError()),
            ] + $row;
        }
        return $results;
    }

    protected function signal(int $pid, int $signal): bool
    {
        if ($pid <= 0 || $pid > self::MAX_PID) {
            throw new InvalidArgumentException('invalid process PID');
        }
        return posix_kill($pid, $signal);
    }

    protected function signalError(): int { return posix_get_last_error(); }
}
