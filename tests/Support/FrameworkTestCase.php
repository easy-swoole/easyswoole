<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Support;

use EasySwoole\EasySwoole\Config;

abstract class FrameworkTestCase extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {}
                public static function mainServerCreate($events): void {}
            }
            PHP);
        define('EASYSWOOLE_TEMP_DIR', $this->directory . '/temp');
        mkdir(EASYSWOOLE_TEMP_DIR, 0700);
        Config::getInstance()->load(['SERVER_NAME' => 'CustomApp']);
    }
}
