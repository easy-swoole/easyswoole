<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\AbstractInterface\Log\TriggerInterface;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\EasySwoole\Internal\Command\RuntimeClient;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Http\Response;
use EasySwoole\EasySwoole\Test\Support\FrameworkTestCase;
use EasySwoole\Process\ProcessRegistry as ComponentProcessRegistry;
use PHPUnit\Framework\Attributes\{RunTestsInSeparateProcesses, PreserveGlobalState};
use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;
use ReflectionFunction;
use RuntimeException;
use stdClass;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Timer;
use Throwable;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CoreTest extends FrameworkTestCase
{
    private function prepareWorkerCallbacks(bool $http = false): array
    {
        $core = Core::getInstance();
        Config::getInstance()->setConf('MAIN_SERVER', [
            'PORT' => 0, 'SERVER_TYPE' => $http ? EASYSWOOLE_WEB_SERVER : EASYSWOOLE_SERVER, 'LISTEN_ADDRESS' => '127.0.0.1',
            'SETTING' => ['worker_num' => 1], 'RUN_MODEL' => SWOOLE_PROCESS, 'SOCK_TYPE' => SWOOLE_TCP,
            'TASK' => ['workerNum' => 1],
        ]);
        $core->createServer();
        $register = ServerManager::getInstance()->getEventRegister();
        return [
            $register->get('workerStart')[0], $register->get('workerStop')[0],
            $register->get('workerExit')[0], $register->get('request')[0] ?? null,
        ];
    }

    public function testRequestConstructionFailureIsLoggedWithoutSendingOrCallingHooks(): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        $calls = 0;
        $hook = static function () use (&$calls): void { ++$calls; };
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_ON_REQUEST, $hook);
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST, $hook);
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::once())->method('throwable')->with(self::isInstanceOf(Throwable::class));
        Trigger::getInstance($trigger);

        $nativeRequest = SwooleRequest::create();
        $nativeRequest->server = ['request_method' => 'GET', 'server_protocol' => new stdClass()];
        $nativeResponse = $this->createMock(SwooleResponse::class);
        $nativeResponse->expects(self::never())->method('isWritable');
        $nativeResponse->expects(self::never())->method('status');
        $nativeResponse->expects(self::never())->method('header');
        $nativeResponse->expects(self::never())->method('end');
        $callback($nativeRequest, $nativeResponse);
        self::assertSame(0, $calls);
    }

    public function testFailedExceptionHandlerIsDisabledOnlyForCurrentRequest(): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        $exceptions = $after = 0;
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_ON_REQUEST, static function (): void {
            throw new RuntimeException('request failed');
        });
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST, static function () use (&$after): void {
            ++$after;
            throw new RuntimeException('after request failed');
        });
        Di::getInstance()->set(SysConst::HTTP_EXCEPTION_HANDLER, static function () use (&$exceptions): void {
            ++$exceptions;
            throw new RuntimeException('exception handler failed');
        });
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::exactly(6))->method('throwable')->with(self::isInstanceOf(Throwable::class));
        Trigger::getInstance($trigger);

        // 同一回调处理连续请求，处理器的停用状态不能跨请求保留。
        for ($i = 0; $i < 2; ++$i) {
            $nativeRequest = SwooleRequest::create();
            $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $nativeResponse = $this->createMock(SwooleResponse::class);
            $nativeResponse->method('header')->willReturn(true);
            $nativeResponse->expects(self::once())->method('status')->with(500)->willReturn(true);
            $nativeResponse->expects(self::once())->method('end')->with('Internal Server Error')->willReturn(true);
            $callback($nativeRequest, $nativeResponse);
        }
        self::assertSame(2, $exceptions);
        self::assertSame(2, $after);
    }

    public static function fileErrorResponseStates(): array
    {
        return ['待提交' => ['pending'], '已移交' => ['detach'], '已提交' => ['sent']];
    }

    #[DataProvider('fileErrorResponseStates')]
    public function testFileErrorDoesNotResubmitEndedOrDetachedResponse(string $state): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        $file = $this->fixture('secret', 'PRIVATE');
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_ON_REQUEST, static function ($request, Response $response) use ($file): void {
            $response->withStatus(206)->withHeader('Content-Disposition', 'attachment; filename=secret');
            $response->withHeader('Content-Encoding', 'gzip')->withHeader('Content-Length', '999');
            $response->setCookie('session', 'old');
            $response->sendFile($file);
            throw new RuntimeException('file response failed');
        });
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST, static function ($request, Response $response) use ($state): void {
            self::assertSame(500, $response->getStatusCode());
            self::assertNull($response->getSendFile());
            self::assertSame(['Server' => ['EasySwoole']], $response->getHeaders());
            self::assertSame('Internal Server Error', (string) $response->getBody());
            if ($state === 'detach') {
                $response->detach();
            } elseif ($state === 'sent') {
                self::assertTrue($response->send());
            }
        });
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::once())->method('throwable')->with(self::isInstanceOf(RuntimeException::class));
        Trigger::getInstance($trigger);

        $nativeRequest = SwooleRequest::create();
        $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $nativeResponse = $this->createMock(SwooleResponse::class);
        $nativeResponse->expects(self::never())->method('isWritable');
        $nativeResponse->expects(self::never())->method('sendfile');
        if ($state === 'detach') {
            $nativeResponse->expects(self::never())->method('status');
            $nativeResponse->expects(self::never())->method('end');
            $nativeResponse->expects(self::once())->method('detach')->willReturn(true);
        } else {
            $nativeResponse->method('header')->willReturn(true);
            $nativeResponse->expects(self::once())->method('status')->with(500)->willReturn(true);
            $nativeResponse->expects(self::once())->method('end')->with('Internal Server Error')->willReturn(true);
        }
        $callback($nativeRequest, $nativeResponse);
    }

    public static function responseModesOnException(): array
    {
        return ['逻辑结束' => ['logicalEnd'], '分块未开始' => ['chunkPending'], '分块已开始' => ['chunkStarted']];
    }

    #[DataProvider('responseModesOnException')]
    public function testDefaultErrorRespectsLogicalEndAndChunkProgress(string $mode): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_ON_REQUEST, static function ($request, Response $response) use ($mode): void {
            if ($mode === 'logicalEnd') {
                $response->write('chosen');
                $response->end();
            } else {
                $response->enableChunk();
                if ($mode === 'chunkStarted') {
                    $response->write('part');
                }
            }
            throw new RuntimeException('request failed');
        });
        $after = 0;
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST, static function () use (&$after): void { ++$after; });
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::once())->method('throwable')->with(self::isInstanceOf(RuntimeException::class));
        Trigger::getInstance($trigger);

        $nativeRequest = SwooleRequest::create();
        $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $nativeResponse = $this->createMock(SwooleResponse::class);
        $nativeResponse->method('header')->willReturn(true);
        $nativeResponse->expects(self::once())->method('status')->with($mode === 'chunkPending' ? 500 : 200)->willReturn(true);
        if ($mode === 'chunkStarted') {
            $nativeResponse->expects(self::once())->method('write')->with('part')->willReturn(true);
            $nativeResponse->expects(self::once())->method('end')->with()->willReturn(true);
        } else {
            $nativeResponse->expects(self::never())->method('write');
            $nativeResponse->expects(self::once())->method('end')
                ->with($mode === 'logicalEnd' ? 'chosen' : 'Internal Server Error')->willReturn(true);
        }
        $callback($nativeRequest, $nativeResponse);
        self::assertSame(1, $after);
    }

    public static function failedCommits(): array
    {
        return ['返回失败' => [false], '抛出异常' => [true]];
    }

    #[DataProvider('failedCommits')]
    public function testCommitFailureIsLoggedWithoutCallingExceptionHandlerOrSendingAgain(bool $throws): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        Di::getInstance()->set(SysConst::HTTP_GLOBAL_ON_REQUEST, static function ($request, Response $response): bool {
            $response->write('body');
            return false;
        });
        Di::getInstance()->set(SysConst::HTTP_EXCEPTION_HANDLER, static function (): void {
            self::fail('提交失败不重新进入用户异常处理器');
        });
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::once())->method('throwable')->with(self::isInstanceOf(RuntimeException::class));
        Trigger::getInstance($trigger);

        $nativeRequest = SwooleRequest::create();
        $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $nativeResponse = $this->createMock(SwooleResponse::class);
        $nativeResponse->method('header')->willReturn(true);
        $nativeResponse->expects(self::never())->method('isWritable');
        $nativeResponse->expects(self::once())->method('status')->with(200)->willReturn(true);
        $end = $nativeResponse->expects(self::once())->method('end')->with('body');
        if ($throws) {
            $end->willThrowException(new RuntimeException('transport failed'));
        } else {
            $end->willReturn(false);
        }
        $callback($nativeRequest, $nativeResponse);
    }

    public function testWorkerSamplingResetsPeakAndOnlyClearsItsOwnTimer(): void
    {
        [$start, $stop, $exit] = $this->prepareWorkerCallbacks();
        (new RuntimeClient())->run(static function () use ($start, $stop, $exit): void {
            $otherTimer = Timer::tick(1000, static function (): void {});
            $before = iterator_to_array(Timer::list());
            $buffer = str_repeat('x', 32 * 1024 * 1024);
            $oldPeak = memory_get_peak_usage(true);
            unset($buffer);
            try {
                $start(ServerManager::getInstance()->getSwooleServer(), 0);
                $timers = array_values(array_diff(iterator_to_array(Timer::list()), $before));
                self::assertCount(1, $timers);
                $row = ProcessRegistry::getInstance()->getProcessInfo('easyswoole.worker.0');
                self::assertLessThan($oldPeak, $row['memoryPeakUsage']);
                $stop();
                $exit();
                self::assertFalse(Timer::exists($timers[0]));
                self::assertTrue(Timer::exists($otherTimer));
                self::assertNotNull(ProcessRegistry::getInstance()->getProcessInfo('easyswoole.worker.0')['shutdownAt']);
            } finally { $stop(); Timer::clear($otherTimer); }
        });
    }

    public function testClosedReporterStopsSamplingTimerOnNextTick(): void
    {
        [$start, $stop] = $this->prepareWorkerCallbacks();
        (new RuntimeClient())->run(static function () use ($start, $stop): void {
            $before = iterator_to_array(Timer::list());
            try {
                $start(ServerManager::getInstance()->getSwooleServer(), 0);
                $timers = array_values(array_diff(iterator_to_array(Timer::list()), $before));
                self::assertCount(1, $timers);
                // 关闭实际 Reporter，验证返回 false 后由采样回调自行清理。
                $locals = (new ReflectionFunction($start))->getStaticVariables();
                $locals['reporter']->shutdown();
                Coroutine::sleep(.15);
                self::assertFalse(Timer::exists($timers[0]));
                self::assertNull((new ReflectionFunction($start))->getStaticVariables()['heartbeatTimer']);
                $stop();
            } finally { $stop(); }
        });
    }

    public function testUnknownServerTypeStopsBeforeEventsAndReleasesInstanceLock(): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static bool $created = false;
                public static function mainServerCreate($events): void { self::$created = true; }
            }
            PHP);
        $core = Core::getInstance();
        Config::getInstance()->setConf('MAIN_SERVER', [
            'PORT' => 0, 'SERVER_TYPE' => 999, 'LISTEN_ADDRESS' => '127.0.0.1',
            'SETTING' => ['worker_num' => 1], 'RUN_MODEL' => SWOOLE_PROCESS, 'SOCK_TYPE' => SWOOLE_TCP,
            'TASK' => ['workerNum' => 1],
        ]);
        try {
            $core->createServer();
            self::fail('未知服务类型应立即中止创建');
        } catch (InvalidArgumentException $error) {
            self::assertSame('unknown server type :999', $error->getMessage());
        }
        self::assertFalse(EasySwooleEvent::$created);
        self::assertSame([], ServerManager::getInstance()->getEventRegister()->all());

        // 原 Core 实例仍然存在，新的占用者应能取得同目录、同模式的锁。
        $next = new RuntimeInstance(RUNNING_ROOT, $core->runMode());
        try {
            $next->acquire();
            self::assertFileDoesNotExist($next->path());
        } finally {
            $next->release();
        }
    }

    public function testNativeTaskConfigurationIsRejectedBeforeCreatingServiceResources(): void
    {
        Config::getInstance()->setConf('MAIN_SERVER', ['SETTING' => ['task_worker_num' => 0]]);
        $this->expectExceptionMessage('MAIN_SERVER.SETTING.task_worker_num is not supported');
        Core::getInstance()->createServer();
    }

    public function testFrameworkRegistryAndComponentRegistryAreSamePublicType(): void
    {
        self::assertSame(ProcessRegistry::getInstance(), ProcessRegistry::getInstance());
        self::assertInstanceOf(ComponentProcessRegistry::class, ProcessRegistry::getInstance());
        self::assertSame([], ProcessRegistry::getInstance()->getProcessInfoList());
    }
    public function testApplicationCanReplaceAllFrameworkDefaultEvents(): void
    {
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static array $callbacks = [];
                public static function mainServerCreate($register): void {
                    foreach (['start', 'shutdown', 'workerStart', 'workerStop', 'workerExit', 'managerStart', 'managerStop', 'request'] as $event) {
                        self::$callbacks[$event] = static function (): void {};
                        $register->set($event, self::$callbacks[$event]);
                    }
                }
            }
            PHP);
        $core = Core::getInstance();
        Config::getInstance()->setConf('MAIN_SERVER', [
            'PORT' => 0, 'SERVER_TYPE' => EASYSWOOLE_WEB_SERVER, 'LISTEN_ADDRESS' => '127.0.0.1',
            'SETTING' => ['worker_num' => 1], 'RUN_MODEL' => SWOOLE_PROCESS, 'SOCK_TYPE' => SWOOLE_TCP,
            'TASK' => ['workerNum' => 1],
        ]);
        $core->createServer();
        $register = ServerManager::getInstance()->getEventRegister();
        foreach (EasySwooleEvent::$callbacks as $event => $callback) {
            self::assertSame([$callback], $register->get($event), $event);
        }
        self::assertFalse(class_exists(Dispatcher::class, false));
    }

}
