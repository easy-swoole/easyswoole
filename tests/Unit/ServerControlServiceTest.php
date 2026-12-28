<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Command\ServerControlService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ServerControlServiceTest extends TestCase
{
    public static function missingPidOperations(): iterable
    {
        yield '停止服务' => ['stop'];
        yield '重载服务' => ['reload'];
    }

    #[DataProvider('missingPidOperations')]
    public function testMissingPidFileFailsWithoutSendingAnySignal(string $operation): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                return true;
            }
        };
        $file = sys_get_temp_dir() . '/es-missing-pid-' . bin2hex(random_bytes(8)) . '.pid';
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage("server PID file does not exist: {$file}; the service may not be running");
            $service->{$operation}($file);
        } finally {
            self::assertSame([], $service->signals);
            self::assertFileDoesNotExist($file);
        }
    }

    public static function permissionDeniedSignals(): iterable
    {
        yield ['stop', SIGTERM, 'cannot send stop signal'];
        yield ['reload', SIGUSR1, 'cannot send reload signal'];
    }

    #[DataProvider('permissionDeniedSignals')]
    public function testPermissionDeniedProbeStillAttemptsTheRequestedSignal(string $operation, int $signal, string $message): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool {
                $this->signals[] = [$pid, $signal];
                return false;
            }
            protected function signalError(): int { return 1; }
        };
        $file = tempnam(sys_get_temp_dir(), 'es-posix-');
        file_put_contents($file, '123');
        try {
            $this->expectExceptionMessage($message . ' to PID 123: ' . posix_strerror(1));
            $service->{$operation}($file);
        } finally {
            self::assertSame([[123, 0], [123, $signal]], $service->signals);
            self::assertSame('123', file_get_contents($file));
            unlink($file);
        }
    }

    public function testPermissionDeniedDuringExitWaitDoesNotRemovePidFile(): void
    {
        $service = new class extends ServerControlService {
            private float $time = 0;
            protected function signal(int $pid, int $signal): bool { return $signal !== 0; }
            protected function signalError(): int { return 1; }
            protected function now(): float { return $this->time; }
            protected function pause(): void { $this->time += 1; }
        };
        $file = tempnam(sys_get_temp_dir(), 'es-posix-');
        file_put_contents($file, '123');
        try {
            $this->expectExceptionMessage('stop server fail for pid:123, try [php easyswoole.php server stop --force] again');
            $service->stop($file, timeout: .1);
        } finally {
            self::assertSame('123', file_get_contents($file));
            unlink($file);
        }
    }

    public function testMalformedPidsAreRejectedBeforeSignalling(): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $file = tempnam(sys_get_temp_dir(), 'es-cli-');
        try {
            foreach (['0', '-1', '123oops', '999999999999999999999'] as $value) {
                file_put_contents($file, $value);
                try { $service->reload($file); self::fail('must reject malformed PID'); }
                catch (RuntimeException $error) { self::assertSame('invalid server PID file', $error->getMessage()); }
            }
            self::assertSame([], $service->signals);
        } finally { unlink($file); }
    }

    public function testStopLeavesPidFileToSwooleEvenWhenProcessHasExited(): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            private int $checks = 0;
            protected function signal(int $pid, int $signal): bool {
                $this->signals[] = [$pid, $signal];
                return $signal !== 0 || ++$this->checks < 2;
            }
            protected function signalError(): int { return 3; }
        };
        $file = tempnam(sys_get_temp_dir(), 'es-cli-'); file_put_contents($file, '123');
        try {
            self::assertSame(123, $service->stop($file));
            self::assertSame([[123, 0], [123, SIGTERM], [123, 0]], $service->signals);
            self::assertSame('123', file_get_contents($file));
            $this->expectExceptionMessage('pid :123 not exist');
            $service->stop($file);
        } finally {
            self::assertSame('123', file_get_contents($file));
            unlink($file);
        }
    }

    public function testForceStopUsesSnapshotOrderAndContinuesAfterSignalFailures(): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            private int $error = 0;
            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                $this->error = match ($pid) { 30 => 1, 40 => 3, default => 0 };
                return $this->error === 0;
            }
            protected function signalError(): int { return $this->error; }
        };
        $results = $service->forceStop(['masterPid' => 10, 'managerPid' => 20, 'processes' => [
            ['pid' => 30], ['pid' => 40], ['pid' => 20],
        ]]);
        self::assertSame([[20, SIGKILL], [30, SIGKILL], [40, SIGKILL], [10, SIGKILL]], $service->signals);
        self::assertSame([
            ['pid' => 20, 'signal' => SIGKILL, 'code' => 'ok', 'message' => 'SIGKILL sent'],
            ['pid' => 30, 'signal' => SIGKILL, 'code' => 'error', 'message' => 'cannot send SIGKILL: ' . posix_strerror(1)],
            ['pid' => 40, 'signal' => SIGKILL, 'code' => 'ok', 'message' => 'process already exited'],
            ['pid' => 10, 'signal' => SIGKILL, 'code' => 'ok', 'message' => 'SIGKILL sent'],
        ], $results);
    }

    public function testForceStopSkipsAbsentManagerAndNeverSignalsZeroOrNegativePids(): void
    {
        $service = new class extends ServerControlService {
            public array $signals = [];
            protected function signal(int $pid, int $signal): bool { $this->signals[] = [$pid, $signal]; return true; }
        };
        $result = $service->forceStop(['masterPid' => 10, 'managerPid' => 0, 'processes' => [
            ['pid' => 0], ['pid' => -1], ['pid' => 10],
        ]]);
        self::assertSame([[10, SIGKILL]], $service->signals);
        self::assertCount(1, $result);
    }

    public static function serverProbeErrors(): iterable
    {
        yield '停止前' => ['stop', false, [[123, 0]]];
        yield '等待退出时' => ['stop', true, [[123, 0], [123, SIGTERM], [123, 0]]];
        yield '重载前' => ['reload', false, [[123, 0]]];
    }

    #[DataProvider('serverProbeErrors')]
    public function testUnknownProbeErrorKeepsServerPidFile(string $operation, bool $initialProbeSucceeds, array $expectedSignals): void
    {
        $service = new class($initialProbeSucceeds) extends ServerControlService {
            public array $signals = [];
            public function __construct(private bool $initialProbeSucceeds) {}

            protected function signal(int $pid, int $signal): bool
            {
                $this->signals[] = [$pid, $signal];
                return $signal !== 0 || ($this->initialProbeSucceeds && count($this->signals) === 1);
            }

            protected function signalError(): int { return 5; }
        };
        $file = tempnam(sys_get_temp_dir(), 'es-cli-');
        file_put_contents($file, '123');
        try {
            $this->expectExceptionMessage('cannot check server PID 123: ' . posix_strerror(5));
            $service->{$operation}($file);
        } finally {
            self::assertFileExists($file);
            self::assertSame('123', file_get_contents($file));
            self::assertSame($expectedSignals, $service->signals);
            unlink($file);
        }
    }
}
