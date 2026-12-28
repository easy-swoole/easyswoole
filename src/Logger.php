<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/8/14
 * Time: 下午6:15
 */

namespace EasySwoole\EasySwoole;


use EasySwoole\Component\Event\Event;
use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\AbstractInterface\Log\LoggerInterface;
use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;

class Logger
{
    private $logger;

    private $callback;
    private bool $displayConsole = true;

    private array $ignoreCategory = [];


    /** @var array<LogLevelEnum>|null  */
    private array|null $logLevel = null;

    use Singleton;

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->callback = new Event();
    }

    /** 日志通过过滤后、输出前通知；回调返回值不影响写入，异常向外传播。 */
    public function onLog(): Event
    {
        return $this->callback;
    }

    public function logLevels(array|null $levelList = null)
    {
        if(is_array($levelList)){
            $this->logLevel = $levelList;
        }

        return $this->logLevel;
    }

    public function displayConsole(bool|null $is = null)
    {
        if($is === null){
            return $this->displayConsole;
        }else{
            $this->displayConsole = $is;
            return $this;
        }
    }

    public function ignoreCategory(array|null $arr = null)
    {
        if ($arr === null) {
            return $this->ignoreCategory;
        } else {
            $this->ignoreCategory = $arr;
            return $this;
        }
    }

    public function log(string $msg, LogLevelEnum $logLevel = LogLevelEnum::INFO, string|null $category = null):bool
    {
        // 过滤、监听器和日志实现使用同一分类，字符串 '0' 也是有效分类。
        if ($category === null || $category === '') {
            $category = 'debug';
        }
        if ($this->logLevel && !in_array($logLevel, $this->logLevel, true)) {
            return false;
        }

        if (in_array($category, $this->ignoreCategory, true)) {
            return false;
        }

        foreach ($this->callback->all() as $callback) {
            $callback($msg, $logLevel, $category);
        }

        $this->console($msg, $logLevel, $category);

        return $this->logger->log($msg, $logLevel, $category);
    }

    public function console(string $msg, LogLevelEnum $logLevel = LogLevelEnum::INFO, string|null $category = null):bool
    {
        if (!$this->displayConsole) {
            return false;
        }
        if ($category === null || $category === '') {
            $category = 'debug';
        }
        return $this->logger->console($msg, $logLevel, $category);
    }

    public function info(string $msg, string|null $category = null):bool
    {
        return $this->log($msg, LogLevelEnum::INFO, $category);
    }

    public function notice(string $msg, string|null $category = null):bool
    {
        return $this->log($msg, LogLevelEnum::NOTICE, $category);
    }

    public function warning(string $msg, string|null $category = null):bool
    {
        return $this->log($msg, LogLevelEnum::WARNING, $category);
    }

    public function error(string $msg, string|null $category = null):bool
    {
        return $this->log($msg, LogLevelEnum::ERROR, $category);
    }
}
