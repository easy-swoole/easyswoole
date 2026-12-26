<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\UnixProcessConfig;
use InvalidArgumentException;
use Swoole\Coroutine\Socket;
use Throwable;

/** 框架内置管理进程，启动时不等待其他组件就绪。 */
class Bridge extends AbstractUnixProcess
{
    public readonly int $maxPacketSize;

    public function __construct(private readonly RuntimeInstance $instance, private readonly BaseService $service)
    {
        $name = Config::getInstance()->getConf('SERVER_NAME') . '.' . $instance->mode;
        $path = EASYSWOOLE_TEMP_DIR . '/bridge-' . substr(hash('sha256', $instance->root . ':' . $instance->mode), 0, 16) . '.sock';
        $config = new UnixProcessConfig($path, 'easyswoole.bridge');
        $config->setProcessName($name . '.Bridge')->setProcessGroup($name . '.Bridge');
        $this->maxPacketSize = Config::getInstance()->getConf('BRIDGE.maxPacketSize') ?? Protocol::MAX_BYTES;
        parent::__construct($config);
    }

    protected function onListenReady(): void { chmod($this->getConfig()->getSocketFile(), 0600); }

    protected function onAccept(Socket $client): void
    {
        $deadline = hrtime(true) / 1e9 + 10;
        try {
            $started = hrtime(true) / 1e9;
            $request = Protocol::receive($client, $deadline, $this->maxPacketSize);
            $timeout = $request['timeout'] ?? 3;
            if ((!is_int($timeout) && !is_float($timeout)) || !is_finite((float) $timeout) || $timeout <= 0) {
                throw new InvalidArgumentException('invalid Bridge timeout');
            }
            $deadline = $started + $timeout;
            if (($request['version'] ?? null) !== RuntimeInstance::PROTOCOL_VERSION
                || ($request['runId'] ?? null) !== $this->instance->runId) {
                $reply = Reply::failure('service instance changed or protocol version is unsupported');
            } elseif (!is_string($request['action'] ?? null) || !is_array($request['arguments'] ?? null)) {
                $reply = Reply::failure('invalid Bridge request');
            } else {
                try { $reply = $this->service->dispatch($request['action'], $request['arguments']); }
                catch (Throwable $error) { $reply = Reply::failure($error->getMessage()); }
            }
            Protocol::send($client, ['code' => $reply->code, 'message' => $reply->message,
                'data' => $reply->data, 'runId' => $this->instance->runId], $deadline, $this->maxPacketSize);
            $this->service->afterReply($reply);
        } finally { $client->close(); }
    }

    protected function onException(Throwable $error): void { Trigger::getInstance()->throwable($error); }
}
