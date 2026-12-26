<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
define('RUNNING_ROOT', __DIR__);

$client = new \EasySwoole\EasySwoole\Internal\Command\RuntimeClient();
$arguments = json_decode($argv[2] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
echo json_encode($client->call($argv[1], $arguments), JSON_THROW_ON_ERROR);
