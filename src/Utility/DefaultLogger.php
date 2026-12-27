<?php

namespace EasySwoole\EasySwoole\Utility;

use EasySwoole\Command\Console\Color;
use EasySwoole\EasySwoole\AbstractInterface\Log\LoggerInterface;
use EasySwoole\EasySwoole\AbstractInterface\Log\LogLevelEnum;
use EasySwoole\EasySwoole\ServerManager;
use Swoole\Coroutine;
use Swoole\Coroutine\System;

class DefaultLogger implements LoggerInterface
{
    public function __construct(
        protected string $logDir,
        protected string|null $prefix,
    ){}
    public function log(string $msg, LogLevelEnum $logLevel = LogLevelEnum::INFO, ?string $category = null): bool
    {
        $levelStr = $logLevel->name;
        $date = date('Ym');
        if(!empty($this->prefix)){
            $filePath = $this->logDir."/{$this->prefix}.log_{$date}.log";
        }else{
            $filePath = $this->logDir."/log_{$date}.log";
        }
        $time = date('Y-m-d H:i:s');
        if(empty($category)){
            $category = 'debug';
        }
        $str = "[{$time}][{$levelStr}][{$category}]:{$msg}\n";
        // 显式使用协程文件 API，未开启 Hook 时等待文件锁也不阻塞 Worker。
        if (Coroutine::getCid() >= 0) {
            return System::writeFile($filePath, $str, FILE_APPEND | LOCK_EX) !== false;
        }
        return file_put_contents($filePath, $str, FILE_APPEND | LOCK_EX) !== false;
    }

    public function console(string $msg, LogLevelEnum $logLevel = LogLevelEnum::INFO, ?string $category = null):bool
    {
        $levelStr = $logLevel->name;
        $time = date('Y-m-d H:i:s');
        if(empty($category)){
            $category = 'debug';
        }
        $str = "[{$time}][{$levelStr}][{$category}]:{$msg}";
        /**
         * 守护模式下不能输出色彩控制
         */
        $is = ServerManager::getInstance()->isStart();
        $isD = ServerManager::getInstance()->isDaemonize();
        if((!$is) || (!$isD)){
            switch($logLevel){
                case LogLevelEnum::INFO:{
                    $str = Color::info($str);
                    break;
                }
                case LogLevelEnum::NOTICE:{
                    $str = Color::notice($str);
                    break;
                }
                case LogLevelEnum::WARNING:{
                    $str = Color::warning($str);
                    break;
                }
                case LogLevelEnum::ERROR:{
                    $str = Color::error($str);
                    break;
                }
            }
        }

        printf("%s\n", $str);
        return true;
    }
}