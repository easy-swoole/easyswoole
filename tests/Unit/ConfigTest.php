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

    public function testMergePreservesOtherKeysAndLoadReplacesThem(): void
    {
        $config = new Config();
        $config->load(['server' => ['port' => 9501, 'host' => 'localhost'], 'keep' => true]);
        self::assertTrue($config->merge(['server' => ['port' => 9502]]));
        self::assertSame(['port' => 9502, 'host' => 'localhost'], $config->getConf('server'));
        self::assertTrue($config->getConf('keep'));
        self::assertTrue($config->load(['fresh' => true]));
        self::assertNull($config->getConf('server'));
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

    public function testFileMergeAndReplacement(): void
    {
        $config = new Config();
        $config->load(['keep' => true]);
        self::assertTrue($config->loadFile($this->fixture('merge.php', '<?php return ["port" => 9501];')));
        self::assertTrue($config->getConf('keep'));
        self::assertTrue($config->loadFile($this->fixture('replace.php', '<?php return ["port" => 9502];'), false));
        self::assertSame(['port' => 9502], $config->toArray());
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

    public function testDirectoryLoadsNestedConfigurationFiles(): void
    {
        mkdir($this->directory . '/nested');
        $this->fixture('first.php', '<?php return ["first" => 1];');
        $this->fixture('nested/second.php', '<?php return ["second" => 2];');
        $config = new Config();
        self::assertTrue($config->loadDir($this->directory));
        self::assertSame(1, $config->getConf('first'));
        self::assertSame(2, $config->getConf('second'));
        $config->clear();
        self::assertTrue($config->loadDir($this->directory));
        self::assertSame(['first' => 1, 'second' => 2], $config->toArray());
    }

    public function testIniSectionsMergeAndReplace(): void
    {
        $path = $this->fixture('env.ini', "[database]\nhost=localhost\nport=3306\n");
        $config = new Config();
        $config->load(['keep' => true]);
        self::assertTrue($config->loadEnv($path));
        self::assertSame('localhost', $config->getConf('database.host'));
        self::assertSame('3306', $config->getConf('database.port'));
        self::assertTrue($config->getConf('keep'));
        self::assertTrue($config->loadEnv($path, false));
        self::assertNull($config->getConf('keep'));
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

    public function testPhpFileMergePreservesSiblingKeys(): void
    {
        $config = new Config();
        $config->load(['server' => ['host' => 'localhost', 'setting' => ['workers' => 4, 'daemonize' => true]]]);
        $path = $this->fixture('nested.php', '<?php return ["server" => ["setting" => ["workers" => 8]]];');
        self::assertTrue($config->loadFile($path));
        self::assertSame(['host' => 'localhost', 'setting' => ['workers' => 8, 'daemonize' => true]], $config->getConf('server'));
    }

    public function testDirectoryMergePreservesSharedConfigurationSection(): void
    {
        $this->fixture('host.php', '<?php return ["server" => ["host" => "localhost"]];');
        $this->fixture('port.php', '<?php return ["server" => ["port" => 9501]];');
        $config = new Config();
        $config->load(['server' => ['setting' => ['workers' => 4]]]);
        self::assertTrue($config->loadDir($this->directory));
        self::assertSame('localhost', $config->getConf('server.host'));
        self::assertSame(9501, $config->getConf('server.port'));
        self::assertSame(4, $config->getConf('server.setting.workers'));
    }

    public function testIniMergePreservesSectionKeysAndReplacementRemovesThem(): void
    {
        $config = new Config();
        $config->load(['database' => ['host' => 'localhost', 'port' => '3306']]);
        $path = $this->fixture('override.ini', "[database]\nport=3307\n");
        self::assertTrue($config->loadEnv($path));
        self::assertSame(['host' => 'localhost', 'port' => '3307'], $config->getConf('database'));
        self::assertTrue($config->loadEnv($path, false));
        self::assertSame(['port' => '3307'], $config->getConf('database'));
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
