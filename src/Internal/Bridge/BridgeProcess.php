<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\EasySwoole\Ability\Bridge;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Internal\Deadline;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\UnixProcessConfig;
use InvalidArgumentException;
use Swoole\Coroutine\Socket;
use Throwable;

/** 框架内置管理进程，启动时不等待其他组件就绪。 */
class BridgeProcess extends AbstractUnixProcess
{
    private const MAX_UNIX_SOCKET_PATH_BYTES = 100;

    public readonly int $maxPacketSize;

    public function __construct(private readonly RuntimeInstance $instance, private readonly BaseService $service, private readonly Bridge $bridge)
    {
        $name = Config::getInstance()->getConf('SERVER_NAME') . '.' . $instance->mode;
        $path = EASYSWOOLE_TEMP_DIR . '/bridge-' . substr(hash('sha256', $instance->root . ':' . $instance->mode), 0, 16) . '.sock';
        if (strlen($path) > self::MAX_UNIX_SOCKET_PATH_BYTES) {
            throw new InvalidArgumentException('Bridge unix socket path must not exceed 100 bytes');
        }
        $maxPacketSize = Config::getInstance()->getConf('BRIDGE.maxPacketSize') ?? Protocol::MAX_BYTES;
        if (!is_int($maxPacketSize) || $maxPacketSize <= 0) {
            throw new InvalidArgumentException('BRIDGE.maxPacketSize must be a positive integer');
        }
        $this->maxPacketSize = $maxPacketSize;
        $config = new UnixProcessConfig($path, 'easyswoole.bridge');
        $config->setProcessName($name . '.Bridge')->setProcessGroup($name . '.Bridge');
        parent::__construct($config);
    }

    protected function onAccept(Socket $client): void
    {
        $started = hrtime(true) / 1e9;
        $deadline = Deadline::after(10, $started);
        $terminate = false;
        try {
            $request = Protocol::receive($client, $deadline, $this->maxPacketSize);
            $timeout = $request['timeout'] ?? 3;
            if ((!is_int($timeout) && !is_float($timeout)) || !is_finite((float) $timeout) || $timeout <= 0) {
                throw new InvalidArgumentException('invalid Bridge timeout');
            }
            // 请求读取已经消耗的时间继续计入调用预算。
            $deadline = Deadline::after((float) $timeout, $started);
            if (($request['version'] ?? null) !== RuntimeInstance::PROTOCOL_VERSION
                || ($request['runId'] ?? null) !== $this->instance->runId) {
                $reply = BridgeReply::failure('service instance changed or protocol version is unsupported');
            } elseif (!is_string($request['action'] ?? null) || !is_array($request['arguments'] ?? null)) {
                $reply = BridgeReply::failure('invalid Bridge request');
            } else {
                try {
                    $reply = $this->bridge->dispatch($request['action'], $request['arguments']);
                    $terminate = $request['action'] === 'processTerminate';
                } catch (Throwable $error) {
                    $reply = BridgeReply::failure($error->getMessage());
                }
            }
            Protocol::send($client, ['code' => $reply->code, 'message' => $reply->message,
                'data' => $reply->data, 'runId' => $this->instance->runId], $deadline, $this->maxPacketSize);
            // 仅内置终止动作需要信号收尾，不能解释自定义动作的业务数据。
            if ($terminate) {
                $this->service->afterReply($reply);
            }
        } finally {
            $client->close();
        }
    }

    protected function onException(Throwable $error): void { Trigger::getInstance()->throwable($error); }
}
