<?php

namespace EasySwoole\EasySwoole\Runtime;

use EasySwoole\Component\Container\MultiContainer;
use ReflectionClass;

/** 回调按注册顺序执行；set 替换整个事件列表，add 追加回调。 */
class EventRegister extends MultiContainer
{
    const onStart = 'start';
    const onBeforeShutdown = 'beforeShutdown';
    const onShutdown = 'shutdown';
    const onWorkerStart = 'workerStart';
    const onWorkerStop = 'workerStop';
    const onWorkerExit = 'workerExit';
    const onBeforeReload = 'beforeReload';
    const onAfterReload = 'afterReload';
    const onConnect = 'connect';
    const onReceive = 'receive';
    const onPacket = 'packet';
    const onClose = 'close';
    const onDisconnect = 'disconnect';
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
    const onBeforeHandshakeResponse = 'beforeHandshakeResponse';
    const onMessage = 'message';
    const onOpen = 'open';

    public function __construct()
    {
        $Ref = new ReflectionClass(self::class);
        $constants = $Ref->getConstants();
        parent::__construct(array_values($constants));
    }
}
