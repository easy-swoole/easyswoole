<?php

namespace EasySwoole\EasySwoole\Runtime;

use EasySwoole\Component\Container\MultiContainer;
use ReflectionClass;

/** 回调按注册顺序执行；set 替换整个事件列表，add 追加回调。 */
class EventRegister extends MultiContainer
{
    const onStart = 'start';
    const onShutdown = 'shutdown';
    const onWorkerStart = 'workerStart';
    const onWorkerStop = 'workerStop';
    const onWorkerExit = 'workerExit';
    const onTimer = 'timer';
    const onConnect = 'connect';
    const onReceive = 'receive';
    const onPacket = 'packet';
    const onClose = 'close';
    const onBufferFull = 'bufferFull';
    const onBufferEmpty = 'bufferEmpty';
    const onTask = 'task';
    const onFinish = 'finish';
    const onPipeMessage = 'pipeMessage';
    const onWorkerError = 'workerError';
    const onManagerStart = 'managerStart';
    const onManagerStop = 'managerStop';
    const onRequest = 'request';
    const onHandShake = 'handShake';
    const onMessage = 'message';
    const onOpen = 'open';

    public function __construct(array|null $allowKeys = null)
    {
        $Ref = new ReflectionClass(self::class);
        $constants = $Ref->getConstants();
        parent::__construct(array_values($constants));
    }
}
