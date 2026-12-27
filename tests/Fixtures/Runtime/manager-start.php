<?php

declare(strict_types=1);

use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Runtime\EventRegister;
use EasySwoole\EasySwoole\ServerManager;

// 验证既有的 ServerManager 直接启动路径及 createServer 后的事件覆盖。
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/bootstrap.php';

$core = Core::getInstance()->initialize()->createServer();
$register = ServerManager::getInstance()->getEventRegister();
$register->set(EventRegister::onRequest,
    static function ($request, $response): void { $response->end('raw request'); });
$register->set(EventRegister::onWorkerStart,
    static function ($server, int $workerId): void {
        file_put_contents(EASYSWOOLE_TEMP_DIR . '/events', "workerStart:{$workerId}\n", FILE_APPEND);
        file_put_contents(EASYSWOOLE_TEMP_DIR . '/replaced-worker-start', 'yes');
    });
ServerManager::getInstance()->start();
