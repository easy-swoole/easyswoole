<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Runtime;

use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Internal\Deadline;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler;
use Swoole\Coroutine\Socket;
use Throwable;
use UnexpectedValueException;

/** 显式指定 TEMP_DIR 和模式的本机管理客户端，不读取配置或缓存服务实例。 */
class BridgeClient
{
    /** 目标在构造时确定，运行描述在每次请求时重新读取。 */
    public function __construct(public readonly string $tempDir, public readonly string $mode) {}

    /** expectedRunId 校验选择时的服务实例；arguments 仅包含业务参数。 */
    public function call(string $action, array $arguments = [], float $timeout = 3, ?string $expectedRunId = null): BridgeReply
    {
        $deadline = Deadline::after($timeout);
        $description = (new RuntimeInstance($this->tempDir, $this->mode))->read();
        return $this->run(static function () use ($action, $arguments, $deadline, $description, $expectedRunId): BridgeReply {
            $socket = new Socket(AF_UNIX, SOCK_STREAM);
            $sent = false;
            try {
                if (!$socket->connect($description['socketPath'], 0, $deadline->remaining())) {
                    throw new RuntimeException('cannot connect to Bridge: ' . $socket->errMsg);
                }
                $maxBytes = $description['maxPacketSize'] ?? Protocol::MAX_BYTES;
                // 选择时的运行标识优先，不能把旧目标套用到新服务。
                $runId = $expectedRunId ?? $description['runId'];
                Protocol::send($socket, ['version' => RuntimeInstance::PROTOCOL_VERSION, 'runId' => $runId,
                    'action' => $action, 'arguments' => $arguments, 'timeout' => $deadline->remaining()], $deadline, $maxBytes);
                $sent = true;
                $response = Protocol::receive($socket, $deadline, $maxBytes);
                if (!in_array($response['code'] ?? null, ['ok', 'error', 'unknown'], true)
                    || !is_string($response['runId'] ?? null)) {
                    throw new UnexpectedValueException('invalid Bridge response');
                }
                return new BridgeReply($response['code'], $response['message'] ?? null, $response['data'] ?? null, $response['runId']);
            } catch (Throwable $error) {
                if ($sent) {
                    throw new RuntimeException('Bridge response unavailable; operation result is unknown: ' . $error->getMessage(), 0, $error);
                }
                throw $error;
            } finally {
                $socket->close();
            }
        });
    }

    public function run(callable $callback): mixed
    {
        if (Coroutine::getCid() >= 0) {
            return $callback();
        }
        $value = null;
        $error = null;
        $scheduler = new Scheduler();
        $scheduler->add(static function () use ($callback, &$value, &$error): void {
            try {
                $value = $callback();
            } catch (Throwable $exception) {
                $error = $exception;
            }
        });
        if (!$scheduler->start()) {
            throw new RuntimeException('cannot start Bridge coroutine scheduler');
        }
        if ($error !== null) {
            throw $error;
        }
        return $value;
    }
}
