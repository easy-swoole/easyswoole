<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Command\ProcessControlService;
use EasySwoole\EasySwoole\Test\Support\ProcessControlStub;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Swoole\Process;
use UnexpectedValueException;

final class ProcessControlServiceTest extends TestCase
{
    public function testPidProbeUsesPosixWithoutInvokingThePhpErrorHandler(): void
    {
        $action = new ProcessControlService();
        self::assertTrue($action->exists(getmypid()));
        self::assertFalse($action->exists(2147483647));
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings): bool {
            $warnings[] = $message;
            // 模拟原有错误处理器中的系统调用覆盖 errno。
            Process::kill(2147483647, 0);
            return true;
        });
        try {
            // PID 1 存在；无权限时也必须返回存在，且不能触发 Warning 回调。
            self::assertTrue($action->exists(1));
            self::assertSame([], $warnings);
        } finally { restore_error_handler(); }
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    #[TestWith([4294967296])]
    #[TestWith(['123'])]
    #[TestWith([null])]
    public function testInvalidTargetStopsWholeBatchBeforeFirstSignal(mixed $pid): void
    {
        $control = new ProcessControlStub();
        $this->expectException(UnexpectedValueException::class);
        try {
            $control->terminate([['pid' => 123], ['pid' => $pid]], SIGKILL);
        } finally {
            self::assertSame([], $control->signals);
        }
    }

    public function testDuplicatePidsAreSignalledOnlyOnceInSelectionOrder(): void
    {
        $control = new ProcessControlStub();
        $results = $control->terminate([['pid' => 123], ['pid' => 456], ['pid' => 123]], SIGTERM);
        self::assertSame([[123, SIGTERM], [456, SIGTERM]], $control->signals);
        self::assertSame([123, 456], array_column($results, 'pid'));
    }

    public function testTerminationRejectsOtherSignals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ProcessControlStub())->terminate([['pid' => 123]], SIGUSR1);
    }
}
