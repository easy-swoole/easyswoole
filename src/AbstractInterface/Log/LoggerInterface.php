<?php

namespace EasySwoole\EasySwoole\AbstractInterface\Log;

interface LoggerInterface
{
    public function log(string $msg,LogLevelEnum $logLevel = LogLevelEnum::INFO,string|null $category = null):bool;
    public function console(string $msg,LogLevelEnum $logLevel = LogLevelEnum::INFO,string|null $category = null):bool;
}