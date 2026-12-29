<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use App\HttpController\Router;
use Composer\Autoload\ClassLoader;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\AbstractInterface\Log\TriggerInterface;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\EasySwooleEvent;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Http\Request;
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

    public static function shutdownCases(): iterable
    {
        yield '正常退出不补记初始化时屏蔽的警告' => ['normal', false, false];
        yield '默认退出回调记录致命错误' => ['fatal', true, true];
        yield '自定义退出回调完整接管致命错误' => ['custom', true, false];
    }

    #[DataProvider('shutdownCases')]
    public function testShutdownErrorLogging(string $scenario, bool $fatal, bool $logged): void
    {
        $this->fixture('runtime/dev.php', '<?php return [];');
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {
                    @file_get_contents(__DIR__ . '/optional.ini');
                }
            }
            PHP);
        $script = $this->fixture('runtime/shutdown.php', <<<'PHP'
            <?php
            use EasySwoole\Component\Container\Di;
            use EasySwoole\EasySwoole\Core;
            use EasySwoole\EasySwoole\SysConst;
            require $argv[1];
            if ($argv[2] === 'custom') {
                Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {
                    echo 'custom shutdown';
                });
            }
            Core::getInstance()->initialize();
            if ($argv[2] !== 'normal') {
                throw new RuntimeException('shutdown test failure');
            }
            PHP);
        $process = proc_open([PHP_BINARY, $script, dirname(__DIR__, 2) . '/vendor/autoload.php', $scenario],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, RUNNING_ROOT);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame($fatal, proc_close($process) !== 0, $output);
        self::assertSame($scenario === 'custom', str_contains($output, 'custom shutdown'), $output);
        $files = glob(RUNNING_ROOT . '/Log/*.log');
        self::assertCount($logged ? 1 : 0, $files, $output);
        if ($logged) {
            $log = file_get_contents($files[0]);
            self::assertStringContainsString('[ERROR][trigger]', $log);
            self::assertStringContainsString('shutdown test failure', $log);
        }
    }

    public static function dispatcherInitializationModes(): iterable
    {
        yield '首个请求初始化' => [false, false];
        yield '应用在 WorkerStart 主动初始化' => [true, false];
        yield '初始化错误走 HTTP 异常流程' => [false, true];
    }

    #[DataProvider('dispatcherInitializationModes')]
    public function testDispatcherUsesLazyInitializationOrApplicationWorkerStart(bool $prewarm, bool $fails): void
    {
        mkdir(EASYSWOOLE_ROOT . '/App/HttpController', 0700, true);
        $route = $fails ? "throw new RuntimeException('route initialization failed');"
            : "\$routes->get('/lazy', '/index/probe');";
        $router = <<<'PHP'
            <?php
            namespace App\HttpController;
            use EasySwoole\Http\AbstractInterface\RouterInterface;
            use EasySwoole\Http\DispatcherConfig;
            use FastRoute\RouteCollector;
            use RuntimeException;
            class Router implements RouterInterface {
                public static int $initializations = 0;
                public static function initialize(RouteCollector $routes, DispatcherConfig $config): void {
                    ++self::$initializations;
                    INITIALIZE_ROUTE
                }
            }
            PHP;
        $this->fixture('app/App/HttpController/Router.php', str_replace('INITIALIZE_ROUTE', $route, $router));
        $this->fixture('app/App/HttpController/Index.php', <<<'PHP'
            <?php
            namespace App\HttpController;
            use EasySwoole\Http\AbstractInterface\Controller;
            class Index extends Controller {
                public function probe(): void {
                    $this->response()->write('route ready');
                }
            }
            PHP);
        $loader = new ClassLoader();
        $loader->setPsr4('App\\', EASYSWOOLE_ROOT . '/App');
        $loader->register(true);
        try {
            [, $stop, , $callback] = $this->prepareWorkerCallbacks(true);
            $register = ServerManager::getInstance()->getEventRegister();
            self::assertCount(1, $register->get(EventRegister::onWorkerStart));
            self::assertFalse(class_exists(Dispatcher::class, false));
            self::assertFalse(class_exists(Router::class, false));
            if ($prewarm) {
                $register->add(EventRegister::onWorkerStart, static function (): void {
                    Dispatcher::getInstance()->initialize();
                });
            }
            $after = 0;
            Di::getInstance()->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST,
                static function () use (&$after): void { ++$after; });
            $trigger = $this->createMock(TriggerInterface::class);
            $trigger->expects($fails ? self::once() : self::never())->method('throwable')
                ->with(self::isInstanceOf(RuntimeException::class));
            Trigger::getInstance($trigger);
            (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function () use ($prewarm, $fails, $register, $callback, $stop, &$after): void {
                try {
                    foreach ($register->get(EventRegister::onWorkerStart) as $start) {
                        $start(ServerManager::getInstance()->getSwooleServer(), 0);
                    }
                    self::assertSame($prewarm, class_exists(Dispatcher::class, false));
                    self::assertSame($prewarm, class_exists(Router::class, false));
                    if ($prewarm) {
                        self::assertSame(1, Router::$initializations);
                    }
                    $requests = $fails ? 1 : 2;
                    for ($i = 0; $i < $requests; ++$i) {
                        $nativeRequest = SwooleRequest::create();
                        $nativeRequest->parse("GET /lazy HTTP/1.1\r\nHost: localhost\r\n\r\n");
                        $nativeResponse = $this->createMock(SwooleResponse::class);
                        $nativeResponse->method('header')->willReturn(true);
                        $nativeResponse->expects(self::once())->method('status')->with($fails ? 500 : 200)->willReturn(true);
                        $nativeResponse->expects(self::once())->method('end')
                            ->with($fails ? 'Internal Server Error' : 'route ready')->willReturn(true);
                        $callback($nativeRequest, $nativeResponse);
                    }
                    self::assertSame(1, Router::$initializations);
                    self::assertSame($requests, $after);
                } finally {
                    $stop();
                }
            });
        } finally {
            $loader->unregister();
        }
    }

    public function testHttpHooksAreResolvedOnceAndIgnoreRuntimeReplacements(): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        $di = Di::getInstance();
        $reads = [];
        $requests = $responses = [];
        $after = $exceptions = $replacementCalls = 0;
        $handlers = [
            SysConst::HTTP_GLOBAL_ON_REQUEST => static function (Request $request, Response $response) use (&$requests, &$responses): void {
                $requests[] = $request;
                $responses[] = $response;
                throw new RuntimeException('request failed');
            },
            SysConst::HTTP_GLOBAL_AFTER_REQUEST => static function () use (&$after): void { ++$after; },
            SysConst::HTTP_EXCEPTION_HANDLER => static function (Throwable $error, Request $request, Response $response) use (&$exceptions): void {
                ++$exceptions;
                $response->withStatus(409)->write('cached handler');
            },
        ];
        foreach ($handlers as $key => $handler) {
            $reads[$key] = 0;
            $di->factory($key, static function () use (&$reads, $key, $handler): callable {
                ++$reads[$key];
                return $handler;
            });
        }
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::never())->method('throwable');
        Trigger::getInstance($trigger);

        for ($i = 0; $i < 3; ++$i) {
            if ($i === 2) {
                foreach (array_keys($handlers) as $key) {
                    $di->set($key, static function () use (&$replacementCalls): bool {
                        ++$replacementCalls;
                        return false;
                    });
                }
            }
            $nativeRequest = SwooleRequest::create();
            $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
            $nativeResponse = $this->createMock(SwooleResponse::class);
            $nativeResponse->method('header')->willReturn(true);
            $nativeResponse->expects(self::once())->method('status')->with(409)->willReturn(true);
            $nativeResponse->expects(self::once())->method('end')->with('cached handler')->willReturn(true);
            $callback($nativeRequest, $nativeResponse);
        }
        self::assertSame(array_fill_keys(array_keys($handlers), 1), $reads);
        self::assertSame(3, $after);
        self::assertSame(3, $exceptions);
        self::assertSame(0, $replacementCalls);
        self::assertNotSame($requests[0], $requests[1]);
        self::assertNotSame($responses[0], $responses[1]);
    }

    public function testAbsentHttpHooksAreAlsoCached(): void
    {
        [, , , $callback] = $this->prepareWorkerCallbacks(true);
        // 使用真实分发流程，确认三个钩子均未注册时仍只读取一次。
        require $this->fixture('runtime/HookCacheIndex.php', <<<'PHP'
            <?php
            namespace App\HttpController;
            use EasySwoole\Http\AbstractInterface\Controller;
            class Index extends Controller {
                public function index(): void { $this->response()->write('default dispatch'); }
            }
            PHP);
        $reads = array_fill_keys([
            SysConst::HTTP_GLOBAL_ON_REQUEST,
            SysConst::HTTP_GLOBAL_AFTER_REQUEST,
            SysConst::HTTP_EXCEPTION_HANDLER,
        ], 0);
        Di::getInstance()->setOnKeyMiss(static function ($key) use (&$reads): mixed {
            if (array_key_exists($key, $reads)) {
                ++$reads[$key];
            }
            return null;
        });
        $trigger = $this->createMock(TriggerInterface::class);
        $trigger->expects(self::never())->method('throwable');
        Trigger::getInstance($trigger);
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function () use ($callback): void {
            for ($i = 0; $i < 2; ++$i) {
                $nativeRequest = SwooleRequest::create();
                $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
                $nativeResponse = $this->createMock(SwooleResponse::class);
                $nativeResponse->method('header')->willReturn(true);
                $nativeResponse->expects(self::once())->method('status')->with(200)->willReturn(true);
                $nativeResponse->expects(self::once())->method('end')->with('default dispatch')->willReturn(true);
                $callback($nativeRequest, $nativeResponse);
            }
        });
        self::assertSame(array_fill_keys(array_keys($reads), 1), $reads);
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
        return [
            '提交返回失败' => [false, false],
            '提交抛出异常' => [true, false],
            '提交返回失败后 Trigger 抛出异常' => [false, true],
            '提交抛出异常后 Trigger 抛出异常' => [true, true],
        ];
    }

    #[DataProvider('failedCommits')]
    public function testCommitFailureIsReportedOnceWithoutRetrying(bool $sendThrows, bool $triggerThrows): void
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
        $message = $sendThrows ? 'transport failed' : 'HTTP response commit failed';
        $report = $trigger->expects(self::once())->method('throwable')
            ->with(self::callback(static fn (RuntimeException $error) => $error->getMessage() === $message));
        Trigger::getInstance($trigger);

        $nativeRequest = SwooleRequest::create();
        $nativeRequest->parse("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $nativeResponse = $this->createMock(SwooleResponse::class);
        $nativeResponse->method('header')->willReturn(true);
        $nativeResponse->expects(self::never())->method('isWritable');
        $nativeResponse->expects(self::once())->method('status')->with(200)->willReturn(true);
        $end = $nativeResponse->expects(self::once())->method('end')->with('body');
        if ($sendThrows) {
            $end->willThrowException(new RuntimeException('transport failed'));
        } else {
            $end->willReturn(false);
        }
        if ($triggerThrows) {
            $failure = new RuntimeException('trigger failed');
            $report->willThrowException($failure);
            $this->expectExceptionObject($failure);
        }
        $callback($nativeRequest, $nativeResponse);
    }

    public function testWorkerSamplingResetsPeakAndOnlyClearsItsOwnTimer(): void
    {
        [$start, $stop, $exit] = $this->prepareWorkerCallbacks();
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(static function () use ($start, $stop, $exit): void {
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
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(static function () use ($start, $stop): void {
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
        $next = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, $core->runMode());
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
