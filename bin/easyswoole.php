<?php

use Composer\Autoload\ClassLoader;
use EasySwoole\Command\Console\Console;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Internal\Command\Utility;

$pharFile = extension_loaded('phar') ? Phar::running(false) : '';
defined('IN_PHAR') or define('IN_PHAR', $pharFile !== '');
if ($pharFile !== '') {
    defined('EASYSWOOLE_ROOT') or define('EASYSWOOLE_ROOT', Phar::running());
    defined('RUNNING_ROOT') or define('RUNNING_ROOT', dirname($pharFile));
}

// Composer 代理提供自动加载路径；外部启动器可预先指定运行根目录。
$autoload = $GLOBALS['_composer_autoload_path'] ?? __DIR__ . '/../vendor/autoload.php';
if (defined('RUNNING_ROOT') && is_file(RUNNING_ROOT . '/vendor/autoload.php')) {
    $autoload = RUNNING_ROOT . '/vendor/autoload.php';
}
if (!is_file($autoload)) {
    fwrite(STDERR, "include composer autoload.php fail\n");
    exit(1);
}

$projectRoot = dirname(str_starts_with($autoload, 'phar://') ? $autoload : realpath($autoload), 2);
defined('EASYSWOOLE_ROOT') or define('EASYSWOOLE_ROOT', $projectRoot);
defined('RUNNING_ROOT') or define('RUNNING_ROOT', $projectRoot);
defined('EASYSWOOLE_SERVER') or define('EASYSWOOLE_SERVER', 1);
defined('EASYSWOOLE_WEB_SERVER') or define('EASYSWOOLE_WEB_SERVER', 2);
defined('EASYSWOOLE_WEB_SOCKET_SERVER') or define('EASYSWOOLE_WEB_SOCKET_SERVER', 3);

require_once $autoload;
Utility::opCacheClear();

if (EASYSWOOLE_ROOT !== RUNNING_ROOT && is_dir(EASYSWOOLE_ROOT . '/App')) {
    $loader = new ClassLoader();
    $loader->setPsr4('App\\', EASYSWOOLE_ROOT . '/App');
    $loader->register(true);
}

foreach (array_unique([EASYSWOOLE_ROOT, RUNNING_ROOT]) as $root) {
    if (is_file($root . '/bootstrap.php')) {
        require_once $root . '/bootstrap.php';
        break;
    }
}

// 入口负责本次 CLI 的交互策略，Command 组件仍接收普通参数和 Console。
$arguments = [];
$allowInteraction = true;
$literal = false;
foreach (array_slice($argv, 1) as $argument) {
    if (!$literal && $argument === '--no-interaction') {
        $allowInteraction = false;
        continue;
    }
    if ($argument === '--') {
        $literal = true;
    }
    $arguments[] = $argument;
}

exit(CommandRunner::getInstance()->run($arguments, new Console(allowInteraction: $allowInteraction)));
