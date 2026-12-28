<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Test\Support\FilesystemTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CliInteractionTest extends FilesystemTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->directory . '/vendor/bin', 0700, true);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $binary = var_export(dirname(__DIR__, 2) . '/bin/easyswoole.php', true);
        $this->fixture('vendor/autoload.php', "<?php return require {$autoload};");
        $this->fixture('vendor/bin/easyswoole.php', "<?php\n"
            . "\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../autoload.php';\n"
            . "require {$binary};\n");
        copy(dirname(__DIR__, 2) . '/src/Resource/easyswoole', $this->directory . '/easyswoole.php');
        $this->fixture('bootstrap.php', <<<'PHP'
            <?php
            use EasySwoole\Command\Console\Console;
            use EasySwoole\Command\Contracts\CommandInterface;
            use EasySwoole\Command\Definition\Argument;
            use EasySwoole\Command\Definition\CommandDefinition;
            use EasySwoole\Command\Input\Input;
            use EasySwoole\Command\Result\CommandResult;
            use EasySwoole\EasySwoole\Ability\CommandRunner;
            use EasySwoole\EasySwoole\Core;
            use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\InstallCommand;

            $runner = CommandRunner::getInstance();
            $runner->addCommand(new class implements CommandInterface {
                public function definition(): CommandDefinition {
                    return CommandDefinition::create('probe')->metadata('runtime', false)->argument(Argument::string('text', default: 'default'));
                }
                public function execute(Input $input, Console $console): CommandResult {
                    return CommandResult::success(json_encode([
                        'interactive' => $console->interactive(),
                        'text' => $input->argument('text'),
                        'coreLoaded' => class_exists(Core::class, false),
                    ], JSON_THROW_ON_ERROR));
                }
            });
            // 使用真实安装逻辑，仅跳过依赖环境中的 Composer 子命令。
            $registry = $runner->registry();
            $registry->replace($registry->definition('install'), static fn () => new class extends InstallCommand {
                protected function dumpAutoload(): ?int { return 0; }
            });
            PHP);
    }

    /** 真正提供 TTY，避免非终端环境本身关闭交互而掩盖开关失效。 */
    private function cli(array $arguments, bool $composerEntry = false): array
    {
        $entry = $this->directory . ($composerEntry ? '/vendor/bin/easyswoole.php' : '/easyswoole.php');
        $process = proc_open([PHP_BINARY, $entry, ...$arguments],
            [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $pipes, $this->directory);
        self::assertIsResource($process);
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $output = '';
        $deadline = microtime(true) + 5;
        try {
            do {
                foreach ($pipes as $pipe) {
                    $output .= stream_get_contents($pipe);
                }
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('CLI did not finish: ' . implode(' ', $arguments));
                }
                usleep(10000);
            } while (true);
            foreach ($pipes as $pipe) {
                $output .= stream_get_contents($pipe);
            }
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $closed = proc_close($process);
        }
        return [$status['exitcode'] >= 0 ? $status['exitcode'] : $closed, str_replace("\r\n", "\n", $output)];
    }

    public static function interactionArguments(): iterable
    {
        yield '原调用保持交互' => [['probe', 'sample'], true, 'sample', false];
        yield '命令前关闭' => [['--no-interaction', 'probe', 'sample'], false, 'sample', false];
        yield '命令后关闭' => [['probe', '--no-interaction', 'sample'], false, 'sample', false];
        yield '参数后关闭' => [['probe', 'sample', '--no-interaction'], false, 'sample', false];
        yield '重复开关' => [['--no-interaction', 'probe', '--no-interaction'], false, 'default', false];
        yield 'Composer 入口' => [['probe', '--no-interaction'], false, 'default', true];
        yield '分隔符后的字面参数' => [['probe', '--', '--no-interaction'], true, '--no-interaction', false];
        yield '开关和同名字面参数并存' => [['--no-interaction', 'probe', '--', '--no-interaction'], false, '--no-interaction', false];
        yield '命名参数中的同名值' => [['probe', 'text=--no-interaction'], true, '--no-interaction', false];
    }

    #[DataProvider('interactionArguments')]
    public function testCliFlagOnlyChangesConsoleForThisInvocation(array $arguments, bool $interactive, string $text, bool $composerEntry): void
    {
        [$code, $output] = $this->cli($arguments, $composerEntry);
        self::assertSame(0, $code, $output);
        self::assertSame(['interactive' => $interactive, 'text' => $text, 'coreLoaded' => false],
            json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function helpArguments(): iterable
    {
        yield '命令列表' => [['--no-interaction'], 'current support command is:'];
        yield '顶层帮助' => [['--no-interaction', '--help'], 'current support command is:'];
        yield '命令组帮助' => [['server', '--no-interaction'], 'current support action is:'];
        yield '操作帮助' => [['server', 'status', '--help', '--no-interaction'], 'Usage:'];
        yield 'help 入口' => [['--no-interaction', 'help', 'server'], 'current support action is:'];
    }

    #[DataProvider('helpArguments')]
    public function testCliFlagPreservesAllHelpLevels(array $arguments, string $expected): void
    {
        [$code, $output] = $this->cli($arguments);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString($expected, $output);
    }

    public static function invalidArguments(): iterable
    {
        yield '未知选项' => [['probe', '--no-interaction', '--unknown'], 'unknown option --unknown'];
        yield '帮助中的未知选项' => [['server', '--help', '--no-interaction', '--unknown'], 'unknown option --unknown'];
        yield '有值的开关不被吞掉' => [['probe', '--no-interaction=false'], 'unknown option --no-interaction'];
    }

    #[DataProvider('invalidArguments')]
    public function testCliFlagDoesNotBypassInputValidation(array $arguments, string $expected): void
    {
        [$code, $output] = $this->cli($arguments);
        self::assertSame(2, $code, $output);
        self::assertStringContainsString($expected, $output);
    }

    public function testDisabledInteractionRejectsWatchBeforeQueryingRuntime(): void
    {
        $this->fixture('dev.php', '<?php return [];');
        $this->fixture('EasySwooleEvent.php', '<?php namespace EasySwoole\EasySwoole; class EasySwooleEvent { public static function initialize(): void {} }');
        [$code, $output] = $this->cli(['server', 'status', '--watch', '--no-interaction']);
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('interactive output is disabled', $output);
        self::assertStringNotContainsString('runtime information is unavailable', $output);
    }

    public function testInstallationKeepsExistingFilesWithoutPromptingInATerminal(): void
    {
        $this->fixture('composer.json', '{"name":"test/cli","autoload":{"psr-4":{"App\\\\":"App/"}}}');
        $this->fixture('dev.php', '<?php // existing configuration');
        [$code, $output] = $this->cli(['install', '--no-interaction', '--with-examples']);
        self::assertSame(0, $code, $output);
        self::assertSame('<?php // existing configuration', file_get_contents($this->directory . '/dev.php'));
        self::assertStringContainsString('Kept: dev.php', $output);
        self::assertStringNotContainsString('replace it?', $output);
        self::assertFileExists($this->directory . '/EasySwooleEvent.php');
        self::assertFileExists($this->directory . '/App/HttpController/Index.php');
    }
}
