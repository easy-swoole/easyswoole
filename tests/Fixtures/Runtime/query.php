<?php

declare(strict_types=1);

use EasySwoole\EasySwoole\Runtime\BridgeClient;

require __DIR__ . '/vendor/autoload.php';
define('RUNNING_ROOT', __DIR__);

$client = new BridgeClient((require __DIR__ . '/dev.php')['TEST_RUNTIME_DIR'], 'dev');
$arguments = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
$result = str_starts_with($argv[1], 'fixture.')
    ? $client->callCommand($argv[1], $arguments)
    : $client->call($argv[1], $arguments, expectedRunId: $argv[3] ?? null);
echo json_encode($result, JSON_THROW_ON_ERROR);
