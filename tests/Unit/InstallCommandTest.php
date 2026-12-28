<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Event\ExceptionEvent;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\InstallCommand;
use EasySwoole\EasySwoole\Test\Support\{FilesystemTestCase, TestConsole};
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use RuntimeException;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InstallCommandTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        $this->fixture('runtime/composer.json', '{"name":"test/application"}');
    }

    private function application(?int $composerStatus = 0): Application
    {
        $command = new class($composerStatus) extends InstallCommand {
            public function __construct(private ?int $composerStatus) {}
            protected function dumpAutoload(): ?int { return $this->composerStatus; }
        };
        $app = new Application(); $app->addCommand($command); return $app;
    }

    public function testMissingComposerManifestUsesExceptionFailureWithoutWarningsOrFiles(): void
    {
        unlink(RUNNING_ROOT . '/composer.json');
        $this->fixture('app/composer.json', '{"name":"test/bundled"}');
        $app = new CommandRunner();
        $events = [];
        $app->onException(static function (ExceptionEvent $event) use (&$events): void {
            $events[] = $event;
        });
        $fixture = (object)['interactive' => true, 'inputs' => [], 'prompts' => []];
        $warnings = [];
        set_error_handler(static function (int $code, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $result = $app->dispatch(['install', '--with-examples'], new TestConsole($fixture));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertCount(1, $events);
        self::assertInstanceOf(RuntimeException::class, $events[0]->error);
        self::assertSame('install', $events[0]->command);
        self::assertSame('composer.json not found: ' . RUNNING_ROOT . '/composer.json', $events[0]->error->getMessage());
        self::assertSame(1, $result->exitCode);
        self::assertSame($events[0]->error->getMessage(), $result->message);
        self::assertSame([], $fixture->prompts);
        self::assertSame(['.', '..'], scandir(RUNNING_ROOT));
    }

    public function testNoninteractiveInstallCreatesRequiredResourcesAndPreservesExistingConfig(): void
    {
        $appManifest = $this->fixture('app/composer.json', '{"name":"test/bundled"}');
        $this->fixture('runtime/dev.php', '<?php // 已有配置');
        $console = new class extends Console { public function interactive(): bool { return false; } };
        $result = $this->application()->dispatch(['install'], $console);
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame('<?php // 已有配置', file_get_contents(RUNNING_ROOT . '/dev.php'));
        foreach (['easyswoole.php', 'produce.php', 'bootstrap.php', 'EasySwooleEvent.php'] as $name) {
            self::assertFileExists(RUNNING_ROOT . '/' . $name);
        }
        self::assertFileDoesNotExist(RUNNING_ROOT . '/App/HttpController/Index.php');
        self::assertStringContainsString('Skipped: App/HttpController/Index.php', $result->message);
        self::assertStringContainsString('Kept: dev.php', $result->message);
        self::assertStringContainsString('install --with-examples', $result->message);
        self::assertStringContainsString("require __DIR__ . '/vendor/bin/easyswoole.php';", file_get_contents(RUNNING_ROOT . '/easyswoole.php'));
        $composer = json_decode(file_get_contents(RUNNING_ROOT . '/composer.json'), true);
        self::assertSame('test/application', $composer['name']);
        self::assertSame('{"name":"test/bundled"}', file_get_contents($appManifest));
        self::assertFileDoesNotExist(EASYSWOOLE_ROOT . '/easyswoole.php');
        self::assertSame('App/', $composer['autoload']['psr-4']['App\\']);
    }

    public function testAddingAppMappingPreservesJsonObjectsAndLists(): void
    {
        $path = $this->fixture('runtime/composer.json', <<<'JSON'
            {
                "require": {},
                "extra": {"options": {}, "items": [], "codes": {"0": "zero"}},
                "autoload": {"psr-4": {"Lib\\": ["src/", "lib/"]}}
            }
            JSON);
        $result = $this->application()->dispatch(['install'], new Console(allowInteraction: false));
        self::assertSame(0, $result->exitCode, $result->message);

        $composer = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($composer->require);
        self::assertIsObject($composer->extra->options);
        self::assertSame([], $composer->extra->items);
        self::assertIsObject($composer->extra->codes);
        self::assertSame('zero', $composer->extra->codes->{'0'});
        self::assertSame(['src/', 'lib/'], $composer->autoload->{'psr-4'}->{'Lib\\'});
        self::assertSame('App/', $composer->autoload->{'psr-4'}->{'App\\'});
    }

    public function testExistingAppMappingLeavesManifestUntouched(): void
    {
        $manifest = <<<'JSON'
            {"autoload":{"psr-4":{"App\\":"custom/"}},"extra":{}}
            JSON;
        $path = $this->fixture('runtime/composer.json', $manifest);
        $result = $this->application()->dispatch(['install'], new Console(allowInteraction: false));
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame($manifest, file_get_contents($path));
    }

    public function testArrayManifestFailsBeforeWritingProjectFiles(): void
    {
        $path = $this->fixture('runtime/composer.json', '[]');
        $result = $this->application()->dispatch(['install'], new Console(allowInteraction: false));
        self::assertSame(1, $result->exitCode);
        self::assertSame('composer.json must contain a JSON object', $result->message);
        self::assertSame('[]', file_get_contents($path));
        self::assertSame(['.', '..', 'composer.json'], scandir(RUNNING_ROOT));
    }

    public function testExplicitExamplesFillMissingFilesAndKeepExistingController(): void
    {
        mkdir(RUNNING_ROOT . '/App/HttpController', 0700, true);
        $index = $this->fixture('runtime/App/HttpController/Index.php', '<?php // 已有控制器');
        $fixture = (object)['interactive' => false, 'inputs' => [], 'prompts' => []];
        $result = $this->application()->dispatch(['install', '--with-examples'], new TestConsole($fixture));

        self::assertSame(0, $result->exitCode);
        self::assertSame([], $fixture->prompts);
        self::assertSame('<?php // 已有控制器', file_get_contents($index));
        self::assertFileExists(RUNNING_ROOT . '/App/HttpController/Router.php');
        self::assertStringContainsString('Kept: App/HttpController/Index.php', $result->message);
        self::assertStringContainsString('Created: App/HttpController/Router.php', $result->message);
        self::assertStringContainsString('php easyswoole.php http build-doc', $result->message);
        self::assertStringContainsString('http check', $result->message);
    }

    public function testInteractiveInstallUsesConsoleConfirmation(): void
    {
        $fixture = (object)['interactive' => true, 'inputs' => ['y', 'n'], 'prompts' => []];
        $result = $this->application()->dispatch(['install'], new TestConsole($fixture));
        self::assertSame(0, $result->exitCode);
        self::assertFileExists(RUNNING_ROOT . '/App/HttpController/Index.php');
        self::assertFileDoesNotExist(RUNNING_ROOT . '/App/HttpController/Router.php');
        self::assertCount(2, $fixture->prompts);
    }

    public function testExplicitFalseSkipsExamplesInInteractiveTerminal(): void
    {
        $fixture = (object)['interactive' => true, 'inputs' => [], 'prompts' => []];
        $result = $this->application()->dispatch(['install', '--with-examples=false'], new TestConsole($fixture));

        self::assertSame(0, $result->exitCode);
        self::assertSame([], $fixture->prompts);
        self::assertFileDoesNotExist(RUNNING_ROOT . '/App/HttpController/Index.php');
        self::assertFileDoesNotExist(RUNNING_ROOT . '/App/HttpController/Router.php');
    }

    public function testComposerDumpUsesRunningRoot(): void
    {
        if (!function_exists('exec')) {
            self::markTestSkipped('Composer subprocess requires exec().');
        }

        $composer = $this->fixture('composer', <<<'SH'
            #!/bin/sh
            printf '%s\n' "$@" > "$0.args"
            SH);
        chmod($composer, 0700);
        $path = getenv('PATH');
        putenv('PATH=' . $this->directory . PATH_SEPARATOR . $path);
        try {
            $console = new TestConsole((object)['interactive' => false, 'inputs' => [], 'prompts' => []]);
            $result = (new CommandRunner())->dispatch(['install'], $console);
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
        }

        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame(['--working-dir=' . RUNNING_ROOT, 'dump-autoload'], file($composer . '.args', FILE_IGNORE_NEW_LINES));
    }

    public function testComposerFailureIsReported(): void
    {
        $console = new class extends Console { public function interactive(): bool { return false; } };
        $result = $this->application(1)->dispatch(['install'], $console);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('composer dump-autoload failed', $result->message);
    }
}
