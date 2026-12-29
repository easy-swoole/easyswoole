<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Runtime;

use EasySwoole\EasySwoole\Internal\Deadline;
use EasySwoole\EasySwoole\Internal\Environment;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use UnexpectedValueException;
use Throwable;

/** TEMP_DIR 下的实例占用和定位文件，不读取项目配置或判断组件就绪。 */
final class RuntimeInstance
{
    public const PROTOCOL_VERSION = 2;
    public readonly string $runId;
    private readonly string $lockPath;
    private mixed $occupancy = null;

    public function __construct(public readonly string $tempDir, public readonly string $mode)
    {
        if (!Environment::isValidMode($mode)) {
            throw new InvalidArgumentException('invalid run mode');
        }
        $this->runId = bin2hex(random_bytes(16));
        $this->lockPath = dirname($this->path()) . '/' . $mode . '.instance.lock';
    }

    public function path(): string { return rtrim($this->tempDir, '/') . '/.easyswoole/' . $this->mode . '.json'; }

    /** 普通启动立即检查；重启可在指定时间内等待旧实例释放占用。 */
    public function acquire(float $timeout = 0): void
    {
        $deadline = $timeout === 0.0 ? null : Deadline::after($timeout);
        $directory = dirname($this->lockPath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('cannot create runtime directory');
        }
        // fork 时保留实例锁，exec 外部程序时自动关闭该描述符。
        $handle = fopen($this->lockPath, 'ce');
        if ($handle === false) {
            throw new RuntimeException('cannot open instance lock for mode ' . $this->mode);
        }
        try {
            do {
                $deadline?->remaining();
                if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    break;
                }
                if (!$wouldBlock) {
                    throw new RuntimeException('cannot acquire instance lock for mode ' . $this->mode);
                }
                if ($deadline === null) {
                    throw new RuntimeException('an instance is already running for mode ' . $this->mode);
                }
                usleep((int) (min(.05, $deadline->remaining()) * 1e6));
            } while (true);
        } catch (Throwable $error) {
            fclose($handle);
            throw $error;
        }
        // 句柄随 fork 继承，只关闭本进程引用，不主动解锁共享文件描述。
        $this->occupancy = $handle;
    }

    /** 管理命令只读探测。只有锁冲突才能说明实例仍被占用。 */
    public function isOccupied(): bool
    {
        $handle = @fopen($this->lockPath, 'r');
        if ($handle === false) {
            throw new RuntimeException('cannot open instance lock for mode ' . $this->mode);
        }
        try {
            if (flock($handle, LOCK_SH | LOCK_NB, $wouldBlock)) {
                return false;
            }
            if (!$wouldBlock) {
                throw new RuntimeException('cannot check instance lock for mode ' . $this->mode);
            }
            return true;
        } finally {
            fclose($handle);
        }
    }

    public function release(): void
    {
        if (is_resource($this->occupancy)) {
            fclose($this->occupancy);
        }
        $this->occupancy = null;
    }

    public function publish(array $description): void
    {
        if (($description['masterPid'] ?? null) !== getmypid()) {
            throw new LogicException('only the master can publish runtime information');
        }
        // 发布和清理均在实例独占期间执行。只读客户端通过原子替换取得完整描述。
        $temporary = tempnam(dirname($this->path()), '.runtime-');
        if ($temporary === false) {
            throw new RuntimeException('cannot create runtime information');
        }
        try {
            $data = ['runId' => $this->runId, 'protocolVersion' => self::PROTOCOL_VERSION] + $description;
            if (file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false
                || !chmod($temporary, 0600) || !rename($temporary, $this->path())) {
                throw new RuntimeException('cannot publish runtime information');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function cleanup(): void
    {
        if (!is_file($this->path())) {
            return;
        }
        // BASE 模式的 onStart 和 onShutdown 可能在不同进程中执行。
        if ($this->read()['runId'] === $this->runId) {
            unlink($this->path());
        }
    }

    public function read(): array
    {
        $data = @file_get_contents($this->path());
        if ($data === false) {
            throw new RuntimeException('runtime information is unavailable for mode ' . $this->mode);
        }
        $description = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
        foreach (['runId', 'socketPath', 'pidFile'] as $field) {
            if (!is_array($description) || !is_string($description[$field] ?? null) || $description[$field] === '') {
                throw new UnexpectedValueException('invalid runtime information');
            }
        }
        if (!is_int($description['masterPid'] ?? null) || $description['masterPid'] <= 0
            || ($description['protocolVersion'] ?? null) !== self::PROTOCOL_VERSION) {
            throw new UnexpectedValueException('unsupported runtime information');
        }
        return $description;
    }
}
