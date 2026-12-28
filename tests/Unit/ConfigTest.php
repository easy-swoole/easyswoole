<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Config\SplArrayConfig;
use EasySwoole\EasySwoole\Config;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;

final class ConfigTest extends FilesystemTestCase
{
    public function testNestedValuesAndMissingKeys(): void
    {
        $config = new Config();
        self::assertSame([], $config->getConf());
        self::assertTrue($config->setConf('server.port', 9501));
        self::assertSame(9501, $config->getConf('server.port'));
        self::assertNull($config->getConf('missing'));
        self::assertSame(['server' => ['port' => 9501]], $config->toArray());
    }

    public function testLoadReplacesConfigurationAndClearEmptiesIt(): void
    {
        $config = new Config();
        $config->load(['server' => ['port' => 9501], 'keep' => true]);
        self::assertTrue($config->load(['fresh' => true]));
        self::assertSame(['fresh' => true], $config->toArray());
        self::assertTrue($config->clear());
        self::assertSame([], $config->toArray());
    }

    public function testStorageHandlerCanBeReplaced(): void
    {
        $first = new SplArrayConfig();
        $config = new Config($first);
        self::assertSame($first, $config->storageHandler());
        $second = new SplArrayConfig();
        $second->load(['source' => 'second']);
        self::assertSame($second, $config->storageHandler($second));
        self::assertSame('second', $config->getConf('source'));
    }

    public function testPhpFileMergesNestedKeysOrReplacesConfiguration(): void
    {
        $config = new Config();
        $config->load(['keep' => true, 'server' => ['host' => 'localhost', 'setting' => ['workers' => 4, 'daemonize' => true]]]);
        $path = $this->fixture('nested.php', '<?php return ["server" => ["setting" => ["workers" => 8]]];');
        self::assertTrue($config->loadFile($path));
        self::assertSame(['host' => 'localhost', 'setting' => ['workers' => 8, 'daemonize' => true]], $config->getConf('server'));
        self::assertTrue($config->getConf('keep'));
        self::assertTrue($config->loadFile($path, false));
        self::assertSame(['server' => ['setting' => ['workers' => 8]]], $config->toArray());
    }

    public function testInvalidFilesDoNotChangeConfiguration(): void
    {
        $config = new Config();
        $config->load(['keep' => true]);
        self::assertFalse($config->loadFile($this->directory . '/missing.php'));
        self::assertFalse($config->loadFile($this->fixture('invalid.php', '<?php return "invalid";')));
        self::assertFalse($config->loadEnv($this->directory . '/missing.ini'));
        self::assertFalse($config->loadDir($this->directory . '/missing'));
        self::assertSame(['keep' => true], $config->toArray());
    }

    public function testDirectoryRecursivelyLoadsAndMergesSharedSections(): void
    {
        mkdir($this->directory . '/nested');
        $this->fixture('host.php', '<?php return ["server" => ["host" => "localhost"]];');
        $this->fixture('nested/port.php', '<?php return ["server" => ["port" => 9501]];');
        $config = new Config();
        $config->load(['server' => ['setting' => ['workers' => 4]]]);
        self::assertTrue($config->loadDir($this->directory));
        self::assertSame('localhost', $config->getConf('server.host'));
        self::assertSame(9501, $config->getConf('server.port'));
        self::assertSame(4, $config->getConf('server.setting.workers'));
        $config->clear();
        self::assertTrue($config->loadDir($this->directory));
        self::assertEquals(['server' => ['host' => 'localhost', 'port' => 9501]], $config->toArray());
    }

    public function testDirectoryIgnoresNonPhpFilesWithoutOutput(): void
    {
        mkdir($this->directory . '/nested');
        $this->fixture('database.php', '<?php return ["host" => "current"];');
        $this->fixture('database.php.bak', '<?php return ["host" => "backup"];');
        $this->fixture('nested/extra.ini', "host=other\n");

        $this->expectOutputString('');
        $config = new Config();
        self::assertTrue($config->loadDir($this->directory));
        self::assertSame('current', $config->getConf('host'));
    }

    public function testMergeRecursesAndReplacesValuesWithoutConvertingThemToArrays(): void
    {
        $config = new Config();
        $config->load([
            'server' => ['setting' => ['workers' => 4, 'daemonize' => true]],
            'scalar' => 'old',
            'array' => ['old' => true],
            'nullable' => 'old',
            'list' => ['first', 'second'],
        ]);
        self::assertTrue($config->merge([
            'server' => ['setting' => ['workers' => 8, 'daemonize' => false, 'port' => 9501]],
            'scalar' => ['new' => true],
            'array' => 'new',
            'nullable' => null,
            'list' => ['replacement'],
        ]));
        self::assertSame([
            'server' => ['setting' => ['workers' => 8, 'daemonize' => false, 'port' => 9501]],
            'scalar' => ['new' => true],
            'array' => 'new',
            'nullable' => null,
            'list' => ['replacement', 'second'],
        ], $config->toArray());
        $before = $config->toArray();
        self::assertTrue($config->merge([]));
        self::assertSame($before, $config->toArray());
    }

    public function testIniFileMergesSectionKeysOrReplacesConfiguration(): void
    {
        $config = new Config();
        $config->load(['keep' => true, 'database' => ['host' => 'localhost', 'port' => '3306']]);
        $path = $this->fixture('override.ini', "[database]\nport=3307\nuser=app\n");
        self::assertTrue($config->loadEnv($path));
        self::assertSame(['host' => 'localhost', 'port' => '3307', 'user' => 'app'], $config->getConf('database'));
        self::assertTrue($config->getConf('keep'));
        self::assertTrue($config->loadEnv($path, false));
        self::assertSame(['database' => ['port' => '3307', 'user' => 'app']], $config->toArray());
    }

    public function testRepeatedFileLoadReappliesConfiguration(): void
    {
        $path = $this->fixture('reload.php', '<?php return ["enabled" => true];');
        $config = new Config();
        self::assertTrue($config->loadFile($path));
        $config->setConf('enabled', false);
        $config->setConf('keep', true);
        self::assertTrue($config->loadFile($path));
        self::assertSame(['enabled' => true, 'keep' => true], $config->toArray());

        self::assertTrue($config->loadFile($path, false));
        self::assertSame(['enabled' => true], $config->toArray());
        $config->clear();
        self::assertTrue($config->loadFile($path));
        self::assertSame(['enabled' => true], $config->toArray());
    }

    public function testMultipleInstancesCanLoadTheSameFile(): void
    {
        $path = $this->fixture('shared.php', '<?php return ["enabled" => true];');
        $first = new Config();
        $second = new Config();
        self::assertTrue($first->loadFile($path));
        self::assertTrue($second->loadFile($path));
        self::assertSame(['enabled' => true], $first->toArray());
        self::assertSame(['enabled' => true], $second->toArray());
    }
}
