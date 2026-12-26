<?php

declare(strict_types=1);

// 验证既有的 ServerManager 直接启动路径及 createServer 后的事件覆盖。
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/bootstrap.php';

$core = \EasySwoole\EasySwoole\Core::getInstance()->initialize()->createServer();
$register = \EasySwoole\EasySwoole\ServerManager::getInstance()->getEventRegister();
$register->set(\EasySwoole\EasySwoole\Runtime\EventRegister::onRequest,
    static function ($request, $response): void { $response->end('raw request'); });
$register->set(\EasySwoole\EasySwoole\Runtime\EventRegister::onWorkerStart,
    static function ($server, int $workerId): void {
        file_put_contents(RUNNING_ROOT . '/events', "workerStart:{$workerId}\n", FILE_APPEND);
        file_put_contents(RUNNING_ROOT . '/replaced-worker-start', 'yes');
    });
\EasySwoole\EasySwoole\ServerManager::getInstance()->start();
