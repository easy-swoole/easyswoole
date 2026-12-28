<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole;

use EasySwoole\Component\Container\Di;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Ability\Crontab;
use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use App\HttpController\Index;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\EasySwoole\Ability\ProcessRegistry;
use EasySwoole\EasySwoole\AbstractInterface\Event;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\Process\{AbstractProcess, ProcessConfig};
use EasySwoole\Task\AbstractInterface\TaskInterface;
use RuntimeException;
use Swoole\Timer;
use Throwable;

final class RuntimeTestProcess extends AbstractProcess
{
    protected function run(mixed $argument): void
    {
        Timer::tick(100, static function (): void {});
    }
}

final class RuntimeTestJob implements JobInterface
{
    public function jobName(): string { return 'demo'; }
    public function crontabRule(): string { return '* * * * *'; }
    public function run(): mixed
    {
        file_put_contents(EASYSWOOLE_TEMP_DIR . '/jobs', "run\n", FILE_APPEND);
        return 'done';
    }
    public function onException(Throwable $error): void { throw $error; }
}

final class RuntimeTestTask implements TaskInterface
{
    public function run(int $taskId, int $workerIndex): mixed { return ['worker' => $workerIndex, 'value' => 'done']; }
    public function onException(Throwable $error, int $taskId, int $workerIndex): mixed { throw $error; }
}

final class EasySwooleEvent implements Event
{
    public static function initialize()
    {
        $config = Config::getInstance();
        $directory = $config->getConf('TEST_RUNTIME_DIR');
        $config->setConf('TEMP_DIR', $directory . '/');
        $config->setConf('LOG.dir', $directory . '/Log/');
        file_put_contents($config->tempDir() . '/events', "initialize\n", FILE_APPEND);
        $bridge = Bridge::getInstance();
        $bridge->register('fixture.echo', static fn (array $arguments): BridgeReply => BridgeReply::success([
            'arguments' => $arguments, 'pid' => getmypid(), 'mode' => Core::getInstance()->runMode(),
        ]));
        $bridge->register('fixture.control', static fn (array $arguments): BridgeReply => BridgeReply::success([
            ProcessRegistry::getInstance()->getProcessInfo('easyswoole.bridge') + ['deferred' => true, 'signal' => SIGKILL],
        ]));
        $bridge->register('fixture.fail', static fn (array $arguments): BridgeReply => throw new RuntimeException('fixture action failed'));
        $di = Di::getInstance();
        $di->factory(Document::class, static function (): Document {
            $config = Dispatcher::getInstance()->getConfig();
            $document = new Document(
                $config->getControllerDir() ?: EASYSWOOLE_ROOT . '/App/HttpController',
                $config->getNamespacePrefix()
            );
            $document->getConfig()->setProjectName('FixtureOfflineDocs');
            $document->getConfig()->setPathMap([Index::class => ['test' => '/hello/{who}']]);
            return $document;
        });
        $di->set(SysConst::HTTP_GLOBAL_ON_REQUEST, static function ($request, $response): bool {
            $path = $request->getUri()->getPath();
            file_put_contents(EASYSWOOLE_TEMP_DIR . '/http-hooks', "before:{$path}\n", FILE_APPEND);
            if ($path === '/intercept') {
                $response->write('intercepted');
                $response->end();
                return false;
            }
            return true;
        });
        $di->set(SysConst::HTTP_GLOBAL_AFTER_REQUEST, static function ($request, $response): void {
            $path = $request->getUri()->getPath();
            file_put_contents(EASYSWOOLE_TEMP_DIR . '/http-hooks', "after:{$path}\n", FILE_APPEND);
            if (in_array($path, ['/afterFailure', '/doubleFailure'], true)) { throw new RuntimeException('after request failed'); }
        });
        $di->set(SysConst::HTTP_EXCEPTION_HANDLER, static function ($error, $request, $response): void {
            file_put_contents(EASYSWOOLE_TEMP_DIR . '/http-hooks', 'exception:' . $request->getUri()->getPath() . "\n", FILE_APPEND);
            if ($request->getUri()->getPath() === '/handledFailure') {
                $response->withStatus(409)->write('handled');
                return;
            }
            throw new RuntimeException('exception handler failed', previous: $error);
        });

    }

    public static function mainServerCreate(EventRegister $register)
    {
        file_put_contents(EASYSWOOLE_TEMP_DIR . '/events', "mainServerCreate\n", FILE_APPEND);
        $config = (new ProcessConfig('runtime.custom'))
            ->setProcessName('Runtime.custom')->setProcessGroup('Runtime.custom');
        ProcessRegistry::getInstance()->addProcess(new RuntimeTestProcess($config));
        TaskManager::getInstance()->getConfig()->addRegistryTask(RuntimeTestTask::class);
        Crontab::getInstance()->register(new RuntimeTestJob());
        Bridge::getInstance()->register('fixture.main', static fn (array $arguments): BridgeReply => BridgeReply::success('mainServerCreate'));
        foreach ([EventRegister::onBeforeShutdown, EventRegister::onShutdown,
            EventRegister::onBeforeReload, EventRegister::onAfterReload] as $event) {
            $register->add($event, static function () use ($event): void {
                file_put_contents(EASYSWOOLE_TEMP_DIR . '/events', $event . "\n", FILE_APPEND);
            });
        }
        $register->add(EventRegister::onShutdown, static function (): void {
            $instance = new RuntimeInstance(EASYSWOOLE_TEMP_DIR, Core::getInstance()->runMode());
            $state = $instance->isOccupied() ? 'occupied' : 'released';
            file_put_contents(EASYSWOOLE_TEMP_DIR . '/events', "shutdown-lock:{$state}\n", FILE_APPEND);
        });
        if (Config::getInstance()->getConf('TEST_REPLACE_EVENTS')) {
            $register->set(EventRegister::onManagerStart, static function (): void {
                file_put_contents(EASYSWOOLE_TEMP_DIR . '/replaced-manager-start', 'yes');
            });
        }
        $register->add(EventRegister::onWorkerStart, static function ($server, int $workerId): void {
            file_put_contents(EASYSWOOLE_TEMP_DIR . '/events', "workerStart:{$workerId}\n", FILE_APPEND);
        });
    }
}
