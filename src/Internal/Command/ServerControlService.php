<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use RuntimeException;
use UnexpectedValueException;

/** PID 文件由 Swoole 创建和删除，控制端只读 PID 并发送信号。 */
class ServerControlService
{
    private const EPERM = 1;
    private const ESRCH = 3;

    /** @return array{pid: int, stopped: bool} */
    public function stop(string $pidFile, float $timeout = 15): array
    {
        $pid = $this->readPid($pidFile);
        if (!$this->processExists($pid)) {
            throw new RuntimeException("pid :{$pid} not exist");
        }
        if (!$this->signal($pid, SIGTERM)) {
            throw new RuntimeException("cannot send stop signal to PID {$pid}: " . posix_strerror($this->signalError()));
        }
        $deadline = $this->now() + $timeout;
        do {
            if (!$this->processExists($pid)) {
                return ['pid' => $pid, 'stopped' => true];
            }
            if ($this->now() >= $deadline) {
                return ['pid' => $pid, 'stopped' => false];
            }
            $this->pause();
        } while (true);
    }

    /** 按已取得的快照尽力发送信号，不等待退出或补查遗漏进程。 */
    public function forceStop(array $snapshot): array
    {
        if (!is_array($snapshot['pids'] ?? null)) {
            throw new UnexpectedValueException('invalid PID list in server process snapshot');
        }
        $pids = [$snapshot['managerPid'] ?? null, ...$snapshot['pids'], $snapshot['masterPid'] ?? null];
        // 去重前检查全部 PID，避免异常值被合并或已发送部分信号才发现错误。
        foreach ($pids as $pid) {
            if (!is_int($pid)) {
                throw new UnexpectedValueException('invalid PID in server process snapshot');
            }
        }

        // 先停止 manager，减少终止业务进程期间被自动拉起的机会；master 最后处理。
        $results = [];
        foreach (array_unique($pids) as $pid) {
            // BASE 模式可能没有独立 manager；绝不把 0 或负值作为信号目标。
            if ($pid <= 0) {
                continue;
            }
            $sent = $this->signal($pid, SIGKILL);
            $error = $sent ? 0 : $this->signalError();
            $results[] = [
                'pid' => $pid,
                'signal' => SIGKILL,
                'code' => $sent || $error === self::ESRCH ? 'ok' : 'error',
                'message' => $sent ? 'SIGKILL sent' : ($error === self::ESRCH
                    ? 'process already exited'
                    : 'cannot send SIGKILL: ' . posix_strerror($error)),
            ];
        }
        return $results;
    }

    public function reload(string $pidFile): int
    {
        $pid = $this->readPid($pidFile);
        if (!$this->processExists($pid)) {
            throw new RuntimeException("pid :{$pid} not exist");
        }
        if (!$this->signal($pid, SIGUSR1)) {
            throw new RuntimeException("cannot send reload signal to PID {$pid}: " . posix_strerror($this->signalError()));
        }
        return $pid;
    }

    protected function readPid(string $file): int
    {
        if (!is_file($file)) {
            throw new RuntimeException("server PID file does not exist: {$file}; the service may not be running");
        }
        $value = trim((string)file_get_contents($file));
        $pid = filter_var($value, FILTER_VALIDATE_INT);
        if ($pid === false || $pid <= 0) {
            throw new RuntimeException('invalid server PID file');
        }
        return $pid;
    }

    private function processExists(int $pid): bool
    {
        if ($this->signal($pid, 0)) {
            return true;
        }
        $error = $this->signalError();
        // 只有 ESRCH 表示不存在；EPERM 表示进程存在但无权发送信号。
        if ($error === self::ESRCH) {
            return false;
        }
        if ($error === self::EPERM) {
            return true;
        }
        throw new RuntimeException("cannot check server PID {$pid}: " . posix_strerror($error));
    }

    protected function signal(int $pid, int $signal): bool { return posix_kill($pid, $signal); }
    protected function signalError(): int { return posix_get_last_error(); }
    protected function now(): float { return hrtime(true) / 1e9; }
    protected function pause(): void { usleep(50000); }
}
