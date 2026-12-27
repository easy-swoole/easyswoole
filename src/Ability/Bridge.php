<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\BridgeReply;
use InvalidArgumentException;

/** 启动前登记服务动作；客户端只定位目标，不依赖本地动作注册。 */
class Bridge
{
    use Singleton;

    /** @var array<string, callable(array): BridgeReply> */
    private array $actions = [];

    /**
     * 回调在 Bridge 进程中执行，进程资源应在执行时获取。
     * @param callable(array): BridgeReply $handler
     */
    public function register(string $action, callable $handler): void
    {
        if (isset($this->actions[$action])) {
            throw new InvalidArgumentException('Bridge action already registered: ' . $action);
        }
        $this->actions[$action] = $handler;
    }

    /** 供运行侧分发；回调异常由管理进程转换为失败回复。 */
    public function dispatch(string $action, array $arguments = []): BridgeReply
    {
        if (!isset($this->actions[$action])) {
            return BridgeReply::failure('unknown Bridge action: ' . $action);
        }
        return ($this->actions[$action])($arguments);
    }

    /** 应用内默认使用 Core 当前模式；管理命令显式传入模式，不初始化 Core。 */
    public function client(?string $mode = null): BridgeClient
    {
        return new BridgeClient(RUNNING_ROOT, $mode ?? Core::getInstance()->runMode());
    }
}
