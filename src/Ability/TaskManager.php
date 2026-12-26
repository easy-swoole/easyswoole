<?php


namespace EasySwoole\EasySwoole\Ability;


use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Task\Config as TaskConfig;
use EasySwoole\Task\Task;
use Throwable;

/** 将应用配置和异常处理接入独立 Task 组件，提供框架全局入口。 */
class TaskManager extends Task
{
    use Singleton;

    public function __construct(TaskConfig|null $config = null)
    {
        parent::__construct($config);
        $config = $this->getConfig();
        $config->restore(Config::getInstance()->getConf('MAIN_SERVER.TASK') ?? []);
        $config->setTempDir(EASYSWOOLE_TEMP_DIR);
        $config->setServerName(Config::getInstance()->getConf('SERVER_NAME') . '.' . Core::getInstance()->runMode());
        $config->setOnException(static function (Throwable $throwable): void {
            Trigger::getInstance()->throwable($throwable);
        });
    }
}