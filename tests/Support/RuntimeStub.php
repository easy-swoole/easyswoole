<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Support;

use EasySwoole\EasySwoole\Internal\Bridge\Reply;
use EasySwoole\EasySwoole\Internal\Command\RuntimeClient;
use Throwable;

/** 记录跨进程请求，测试交互不会直接向本机 PID 发信号。 */
class RuntimeStub extends RuntimeClient
{
    public array $calls = [];
    public function __construct(public array $replies = []) {}
    public function call(string $action, array $arguments = [], float $timeout = 3): Reply
    {
        $this->calls[] = [$action, $arguments, $timeout];
        $reply = array_shift($this->replies);
        if ($reply instanceof Throwable) { throw $reply; }
        if (is_callable($reply)) { return $reply($action, $arguments, $timeout); }
        return $reply ?? Reply::success();
    }
}
