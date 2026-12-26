<?php


namespace EasySwoole\EasySwoole\Ability;


use EasySwoole\Component\Singleton;
use EasySwoole\Crontab\Config as CrontabConfig;
use EasySwoole\Crontab\Crontab as ComponentCrontab;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Trigger;
use Throwable;

/** 将应用配置和异常处理接入独立 Crontab 组件，提供框架全局入口。 */
class Crontab extends ComponentCrontab
{
    use Singleton;

    public function __construct(CrontabConfig|null $config = null)
    {
        parent::__construct($config);
        $config = $this->getConfig();
        $config->setTempDir(EASYSWOOLE_TEMP_DIR);
        $config->setServerName(Config::getInstance()->getConf('SERVER_NAME') . '.' . Core::getInstance()->runMode());
        $config->setOnException(static function (Throwable $throwable): void {
            Trigger::getInstance()->throwable($throwable);
        });
    }
}