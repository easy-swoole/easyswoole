<?php

declare(strict_types=1);

use EasySwoole\EasySwoole\Runtime\BridgeClient;

require __DIR__ . '/vendor/autoload.php';
define('RUNNING_ROOT', __DIR__);

$client = new BridgeClient((require __DIR__ . '/dev.php')['TEST_RUNTIME_DIR'], 'dev');
$arguments = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
echo json_encode($client->call($argv[1], $arguments, expectedRunId: $argv[3] ?? null), JSON_THROW_ON_ERROR);
