<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Support;

use EasySwoole\EasySwoole\Runtime\BridgeReply;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use Throwable;

/** 记录跨进程请求，测试交互不会直接向本机 PID 发信号。 */
class RuntimeStub extends BridgeClient
{
    public array $calls = [];
    public function __construct(public array $replies = []) {}
    public function call(string $action, array $arguments = [], float $timeout = 3, ?string $expectedRunId = null): BridgeReply
    {
        $this->calls[] = [$action, $arguments, $timeout, $expectedRunId];
        $reply = array_shift($this->replies);
        if ($reply instanceof Throwable) { throw $reply; }
        if (is_callable($reply)) { return $reply($action, $arguments, $timeout, $expectedRunId); }
        return $reply ?? BridgeReply::success();
    }
}
