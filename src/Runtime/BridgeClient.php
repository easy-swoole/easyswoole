<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Runtime;

use EasySwoole\Bridge\Bridge as ComponentBridge;
use EasySwoole\Bridge\BridgeStatus;
use EasySwoole\Bridge\Config as BridgeConfig;
use EasySwoole\Bridge\Package;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Internal\Deadline;
use JsonException;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler;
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
        [$bridge, $currentRunId] = $this->locate();
        $runId = $expectedRunId ?? $currentRunId;
        return $this->run(fn (): BridgeReply => $this->request($bridge, $runId, $action, $arguments, $deadline));
    }

    /** @return array{ComponentBridge, string} 同一次操作的路径与实例标识取自同一份快照。 */
    private function locate(): array
    {
        $description = (new RuntimeInstance($this->tempDir, $this->mode))->read();
        $config = (new BridgeConfig())->setSocketFile($description['socketPath']);
        return [new ComponentBridge($config), $description['runId']];
    }

    /** 自定义命令直接遵循组件契约，参数与实例校验由命令自行定义。 */
    public function callCommand(string $command, mixed $args = null, float $timeout = 3): Package
    {
        $deadline = Deadline::after($timeout);
        [$bridge] = $this->locate();
        return $this->run(static fn (): Package => $bridge->call($command, $args, $deadline->remaining()));
    }

    private function request(ComponentBridge $bridge, string $runId, string $action, array $arguments, Deadline $deadline): BridgeReply
    {
        $remaining = $deadline->remaining();
        try {
            $response = $bridge->call(BaseService::NAME, [
                'runId' => $runId, 'action' => $action, 'arguments' => $arguments,
                'expiresAt' => microtime(true) + $remaining,
            ], $remaining);
        } catch (JsonException $error) {
            throw new RuntimeException('Bridge JSON error; operation result is unknown', 0, $error);
        }
        if (in_array($response->status, [BridgeStatus::CONNECT_ERROR, BridgeStatus::SEND_ERROR, BridgeStatus::COMMAND_NOT_FOUND], true)) {
            throw new RuntimeException($response->msg ?? $response->status->value);
        }
        // 命令可能已产生副作用。缺少可信业务回复时不能推断执行失败，更不能重发。
        $args = $response->args;
        if ($response->status !== BridgeStatus::SUCCESS || !is_array($args)
            || !in_array($args['code'] ?? null, ['ok', 'error', 'unknown'], true)
            || !is_string($args['runId'] ?? null) || $args['runId'] === ''
            || ($args['code'] === 'ok' && $args['runId'] !== $runId)
            || (isset($args['message']) && !is_string($args['message']))
            || (isset($args['data']) && !is_array($args['data']) && !is_string($args['data']))) {
            throw new RuntimeException('Bridge operation result is unknown: ' . ($response->msg ?? 'invalid response'));
        }
        $data = $args['data'] ?? null;
        if ($action === 'serverStatus' && isset($data['env']['package_eof'])) {
            $encoded = $data['env']['package_eof']['base64'] ?? null;
            if (!is_string($encoded) || ($bytes = base64_decode($encoded, true)) === false) {
                throw new UnexpectedValueException('invalid package_eof in server status');
            }
            $data['env']['package_eof'] = $bytes;
        }
        return new BridgeReply($args['code'], $args['message'] ?? null, $data, $args['runId']);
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
