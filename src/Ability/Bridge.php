<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use EasySwoole\Bridge\Bridge as ComponentBridge;
use EasySwoole\Bridge\CommandContainer;
use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Bridge\BaseService;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Runtime\RuntimeInstance;
use EasySwoole\EasySwoole\ServerManager;
use EasySwoole\EasySwoole\Trigger;
use LogicException;
use Throwable;

/** 服务端命令随 fork 继承。客户端独立定位目标，绝不修改监听配置。 */
final class Bridge
{
    use Singleton;

    private readonly ComponentBridge $server;

    public function __construct()
    {
        // bootstrap 阶段只创建组件及命令容器，此时运行目录尚未确定。
        $this->server = new ComponentBridge();
    }

    public function getCommandContainer(): CommandContainer
    {
        return $this->server->getCommandContainer();
    }

    /** @internal 主服务创建后登记进程，返回本次实际登记的监听路径供 onStart 发布。 */
    public function attachRegistry(ProcessRegistry $registry, RuntimeInstance $instance): string
    {
        $commands = $this->getCommandContainer();
        if ($commands->get(BaseService::NAME) !== null) {
            throw new LogicException('Bridge command BaseService is reserved by EasySwoole');
        }
        $name = Config::getInstance()->getConf('SERVER_NAME') . '.' . $instance->mode;
        $path = rtrim($instance->tempDir, '/') . '/' . $name . '.Bridge.sock';
        $this->server->getConfig()
            ->setServerName($name)
            ->setSocketFile($path)
            ->setOnException(static function (Throwable $error): void {
                Trigger::getInstance()->throwable($error);
            });
        $commands->set(new BaseService(
            $registry, ServerManager::getInstance()->getSwooleServer(),
            TaskManager::getInstance(), Crontab::getInstance(), $instance->runId
        ));
        $this->server->attachRegistry($registry);
        return $path;
    }

    /** 无参数时使用初始化后的实际目录；显式模式仅读取该模式配置，不初始化应用。 */
    public function client(?string $mode = null): BridgeClient
    {
        if ($mode === null) {
            return new BridgeClient(EASYSWOOLE_TEMP_DIR, Core::getInstance()->runMode());
        }
        $config = new Config();
        $config->loadMode($mode);
        return new BridgeClient($config->tempDir(), $mode);
    }
}
