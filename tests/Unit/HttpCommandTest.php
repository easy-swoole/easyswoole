<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use Composer\Autoload\ClassLoader;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\EasySwoole\SysConst;
use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use EasySwoole\HttpAnnotation\Document\Document;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HttpCommandTest extends FilesystemTestCase
{
    private ClassLoader $loader;
    private CommandRunner $runner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createProjectRoots();
        $this->loader = new ClassLoader();
        $this->loader->setPsr4('App\\', EASYSWOOLE_ROOT . '/App');
        $this->loader->register(true);
        $this->fixture('runtime/EasySwooleEvent.php', <<<'PHP'
            <?php
            namespace EasySwoole\EasySwoole;
            class EasySwooleEvent {
                public static function initialize(): void {
                    file_put_contents(RUNNING_ROOT . '/initialized', Core::getInstance()->runMode());
                    if (is_file(RUNNING_ROOT . '/configure.php')) { require RUNNING_ROOT . '/configure.php'; }
                }
                public static function mainServerCreate($register): void {
                    file_put_contents(RUNNING_ROOT . '/server-created', 'yes');
                }
            }
            PHP);
        foreach (['dev', 'produce'] as $mode) {
            $this->fixture('runtime/' . $mode . '.php', '<?php return ["SERVER_NAME" => "HttpTools", "MAIN_SERVER" => ["SETTING" => []], "LOG" => ["displayConsole" => false]];');
        }
        Di::getInstance()->set(SysConst::SHUTDOWN_FUNCTION, static function (): void {});
        $this->runner = new class extends CommandRunner {
            public bool $initialized = false;
            protected function initializeRuntime(?string $mode): void
            {
                parent::initializeRuntime($mode);
                $this->initialized = true;
            }
        };
    }

    protected function tearDown(): void
    {
        if ($this->runner->initialized) {
            restore_error_handler();
        }
        $this->loader->unregister();
        parent::tearDown();
    }

    private function controller(string $directory = 'app/App/HttpController', string $namespace = 'App\\HttpController', bool $invalid = false): string
    {
        if (!is_dir($this->directory . '/' . $directory)) {
            mkdir($this->directory . '/' . $directory, 0700, true);
        }
        $method = $invalid ? '#[Api] protected function sample(): void {}' : '#[Api] public function sample(): void {}';
        return $this->fixture($directory . '/Index.php', str_replace(['CONTROLLER_NAMESPACE', 'API_METHOD'], [$namespace, $method], <<<'PHP'
            <?php
            namespace CONTROLLER_NAMESPACE;
            use EasySwoole\HttpAnnotation\AnnotationController;
            use EasySwoole\HttpAnnotation\Attributes\Api;
            use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
            #[ApiGroup(groupName: 'HTTP 工具测试')]
            class Index extends AnnotationController {
                API_METHOD
            }
            PHP));
    }

    private function documentData(string $target): array
    {
        $html = file_get_contents($target);
        self::assertSame(1, preg_match('/<script type="application\/json" id="data">(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR)['doc'];
    }

    public function testCheckUsesDefaultControllerDirectoryAfterInitializingWithoutCreatingServerOrRouter(): void
    {
        $this->controller();
        $this->fixture('app/App/HttpController/Router.php', '<?php throw new RuntimeException("Router must not be initialized");');
        $result = $this->runner->dispatch(['http', 'check']);
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame('HTTP annotation check passed: ' . EASYSWOOLE_ROOT . '/App/HttpController', $result->message);
        self::assertSame(['path' => EASYSWOOLE_ROOT . '/App/HttpController'], $result->data);
        self::assertSame('dev', file_get_contents(RUNNING_ROOT . '/initialized'));
        self::assertFileDoesNotExist(RUNNING_ROOT . '/http-document.html');
        self::assertFileDoesNotExist(RUNNING_ROOT . '/server-created');
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Temp/.easyswoole');
    }

    public function testBuildUsesCustomDispatcherDirectoryAndNamespaceFromGlobalInitialization(): void
    {
        $this->controller(invalid: true);
        $path = $this->directory . '/app/Endpoints';
        $this->controller('app/Endpoints', 'App\\Api');
        $this->loader->setPsr4('App\\Api\\', $path);
        $this->fixture('runtime/configure.php', str_replace('SCAN_DIRECTORY', var_export($path, true), <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
            Dispatcher::getInstance()->getConfig()->setControllerDir(SCAN_DIRECTORY)->setNamespacePrefix('App\\Api');
            PHP));
        $result = $this->runner->dispatch(['http', 'build-doc', '--mode=produce']);
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame('HTTP documentation generated: ' . RUNNING_ROOT . '/http-document.html', $result->message);
        self::assertSame(['path' => $path, 'output' => RUNNING_ROOT . '/http-document.html'], $result->data);
        self::assertSame('produce', Core::getInstance()->runMode());
        $document = $this->documentData(RUNNING_ROOT . '/http-document.html');
        self::assertSame('App\\Api\\Index', $document['groups'][0]['controller']);
        self::assertSame('/sample', $document['groups'][0]['apis'][0]['path']);
        self::assertFileDoesNotExist(RUNNING_ROOT . '/server-created');
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Temp/.easyswoole');
    }

    public function testBuildCreatesNestedRelativeOutputDirectoryUnderRuntimeRoot(): void
    {
        $this->controller();
        $cwd = getcwd();
        chdir(EASYSWOOLE_ROOT);
        try {
            $result = $this->runner->dispatch(['http', 'build-doc', '--output=docs/v1/api.html']);
        } finally {
            chdir($cwd);
        }
        $target = RUNNING_ROOT . '/docs/v1/api.html';
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertSame('HTTP documentation generated: ' . $target, $result->message);
        self::assertSame(['path' => EASYSWOOLE_ROOT . '/App/HttpController', 'output' => $target], $result->data);
        self::assertNotEmpty($this->documentData($target)['groups']);
        self::assertDirectoryDoesNotExist(EASYSWOOLE_ROOT . '/docs');
    }

    public function testBuildFailsWhenAFileOccupiesTheOutputDirectory(): void
    {
        $this->controller();
        $parent = $this->fixture('runtime/docs', 'existing file');
        $result = $this->runner->dispatch(['http', 'build-doc', '--output=docs/api.html']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('cannot create documentation directory: ' . $parent, $result->message);
        self::assertNull($result->data);
        self::assertSame('existing file', file_get_contents($parent));
        self::assertFileDoesNotExist(RUNNING_ROOT . '/http-document.html');
    }

    public function testBuildWriteFailureReportsEnglishMessageWithoutSuccessData(): void
    {
        $this->controller();
        $target = RUNNING_ROOT . '/occupied.html';
        // 用目录占据目标路径，确保不同用户权限下都能稳定触发真实写入失败。
        mkdir($target, 0700);
        $result = $this->runner->dispatch(['http', 'build-doc', '--output=' . $target]);
        self::assertSame(1, $result->exitCode);
        self::assertSame('cannot write HTTP documentation: ' . $target, $result->message);
        self::assertNull($result->data);
        self::assertDirectoryExists($target);
        self::assertFileDoesNotExist(RUNNING_ROOT . '/http-document.html');
    }

    public function testBuildUsesNativeDocumentFactoryRegisteredDuringInitialize(): void
    {
        $this->controller();
        $this->fixture('runtime/configure.php', <<<'PHP'
            <?php
            use App\HttpController\Index;
            use EasySwoole\Component\Container\Di;
            use EasySwoole\HttpAnnotation\Document\Document;
            Di::getInstance()->factory(Document::class, static function (): Document {
                file_put_contents(RUNNING_ROOT . '/document-factory', 'called');
                $document = new Document(EASYSWOOLE_ROOT . '/App/HttpController');
                $document->getConfig()->setProjectName('项目文档');
                $document->getConfig()->setHost('https://api.example.test');
                $document->getConfig()->setPathMap([Index::class => ['sample' => '/hello/{who}']]);
                return $document;
            });
            PHP);
        $target = $this->directory . '/dist/custom.html';
        $result = $this->runner->dispatch(['http', 'build-doc', '--output=' . $target]);
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertFileExists(RUNNING_ROOT . '/document-factory');
        $document = $this->documentData($target);
        self::assertSame('项目文档', $document['projectName']);
        self::assertSame('https://api.example.test', $document['host']);
        self::assertSame('/hello/{who}', $document['groups'][0]['apis'][0]['path']);
    }

    public function testInstalledExampleUsesDefaultScanWithoutRegisteringDocumentFactory(): void
    {
        mkdir(EASYSWOOLE_ROOT . '/App/HttpController', 0700, true);
        $root = dirname(__DIR__, 2);
        copy($root . '/src/Resource/Http/Index._php', EASYSWOOLE_ROOT . '/App/HttpController/Index.php');
        copy($root . '/src/Resource/Http/Router._php', EASYSWOOLE_ROOT . '/App/HttpController/Router.php');
        copy($root . '/src/Resource/EasySwooleEvent._php', RUNNING_ROOT . '/EasySwooleEvent.php');
        $result = $this->runner->dispatch(['http', 'build-doc']);
        self::assertSame(0, $result->exitCode, $result->message);
        self::assertNull(Di::getInstance()->get(Document::class));
        $document = $this->documentData(RUNNING_ROOT . '/http-document.html');
        $apis = array_column($document['groups'][0]['apis'], null, 'action');
        self::assertSame('/test', $apis['test']['path']);
        self::assertSame('/doc', $apis['doc']['path']);
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/Temp/.easyswoole');
    }

    public static function failedChecks(): iterable
    {
        yield 'check' => ['check'];
        yield 'build-doc' => ['build-doc'];
    }

    #[DataProvider('failedChecks')]
    public function testInvalidDeclarationsFailWithoutReplacingExistingArtifact(string $action): void
    {
        $this->controller(invalid: true);
        $this->fixture('runtime/http-document.html', 'previous artifact');
        $result = $this->runner->dispatch(['http', $action]);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Invalid Api method', $result->message);
        self::assertSame('previous artifact', file_get_contents(RUNNING_ROOT . '/http-document.html'));
    }

    public function testMissingControllerDirectoryReportsFailure(): void
    {
        $result = $this->runner->dispatch(['http', 'check']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Missing scan path', $result->message);
        self::assertFileDoesNotExist(RUNNING_ROOT . '/http-document.html');
    }

    public function testBuildDoesNotCreateOutputDirectoryWhenDeclarationsFail(): void
    {
        $this->controller(invalid: true);
        $result = $this->runner->dispatch(['http', 'build-doc', '--output=docs/api.html']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Invalid Api method', $result->message);
        self::assertDirectoryDoesNotExist(RUNNING_ROOT . '/docs');
    }

    public function testHelpAndInvalidOutputDoNotInitializeApplication(): void
    {
        foreach ([['http'], ['http', 'build-doc', '--help']] as $arguments) {
            self::assertSame(0, $this->runner->dispatch($arguments)->exitCode);
        }
        foreach (['--output=', '--output=   ', '--unknown'] as $option) {
            self::assertSame(2, $this->runner->dispatch(['http', 'build-doc', $option])->exitCode);
        }
        self::assertFileDoesNotExist(RUNNING_ROOT . '/initialized');
        self::assertFalse(class_exists(Core::class, false));
        self::assertFalse(class_exists(Dispatcher::class, false));
    }

    public function testInitializationFailureDoesNotBuildArtifact(): void
    {
        $this->controller();
        $result = $this->runner->dispatch(['http', 'build-doc', '--mode=missing']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('can not load config file missing.php', $result->message);
        self::assertFileDoesNotExist(RUNNING_ROOT . '/initialized');
        self::assertFileDoesNotExist(RUNNING_ROOT . '/http-document.html');
    }

    public function testPharSourceScanIsExplicitlyRejected(): void
    {
        $this->fixture('runtime/configure.php', <<<'PHP'
            <?php
            use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
            Dispatcher::getInstance()->getConfig()->setControllerDir('phar:///application.phar/App/HttpController');
            PHP);
        $result = $this->runner->dispatch(['http', 'check']);
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('before PHAR packaging', $result->message);
    }
}
