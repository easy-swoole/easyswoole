<?php

use Composer\Autoload\ClassLoader;
use EasySwoole\EasySwoole\Command\CommandRunner;

$pharFile = extension_loaded('phar') ? Phar::running(false) : '';
defined('IN_PHAR') or define('IN_PHAR', $pharFile !== '');

if ($pharFile !== '') {
    defined('EASYSWOOLE_ROOT') or define('EASYSWOOLE_ROOT', Phar::running());
    defined('RUNNING_ROOT') or define('RUNNING_ROOT', dirname($pharFile));
}

// 外部启动器可在载入入口前分别指定应用目录和运行目录。
$candidates = [];
if (defined('EASYSWOOLE_ROOT')) {
    $candidates[] = EASYSWOOLE_ROOT . '/vendor/autoload.php';
}
if (defined('RUNNING_ROOT')) {
    $candidates[] = RUNNING_ROOT . '/vendor/autoload.php';
}
if (!defined('EASYSWOOLE_ROOT') || !defined('RUNNING_ROOT')) {
    if (isset($GLOBALS['_composer_autoload_path'])) {
        $candidates[] = $GLOBALS['_composer_autoload_path'];
    }
    $candidates[] = __DIR__ . '/../../../autoload.php';
    $candidates[] = __DIR__ . '/../../vendor/autoload.php';
    $candidates[] = __DIR__ . '/../vendor/autoload.php';
    $candidates[] = __DIR__ . '/vendor/autoload.php';
}

$autoloadFile = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        $autoloadFile = $candidate;
        break;
    }
}
if ($autoloadFile === null) {
    fwrite(STDERR, "include composer autoload.php fail\n");
    exit(1);
}

if (!defined('EASYSWOOLE_ROOT') || !defined('RUNNING_ROOT')) {
    $projectRoot = dirname(realpath($autoloadFile) ?: $autoloadFile, 2);
    defined('EASYSWOOLE_ROOT') or define('EASYSWOOLE_ROOT', $projectRoot);
    defined('RUNNING_ROOT') or define('RUNNING_ROOT', $projectRoot);
}

require $autoloadFile;
if (EASYSWOOLE_ROOT !== RUNNING_ROOT && $autoloadFile === RUNNING_ROOT . '/vendor/autoload.php'
    && is_dir(EASYSWOOLE_ROOT . '/App')) {
    // 磁盘 vendor 可能带有优化后的 classmap，优先从包内解析 App 的 PSR-4 类。
    $appLoader = new ClassLoader();
    $appLoader->setPsr4('App\\', EASYSWOOLE_ROOT . '/App');
    $appLoader->register(true);
}

foreach (array_unique([EASYSWOOLE_ROOT, RUNNING_ROOT]) as $root) {
    if (is_file($root . '/bootstrap.php')) {
        require_once $root . '/bootstrap.php';
        break;
    }
}

exit(CommandRunner::getInstance()->run(array_slice($argv, 1)));
