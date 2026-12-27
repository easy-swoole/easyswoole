<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Application;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Input\InputBinder;
use EasySwoole\Command\Input\InputParser;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommandProvider;
use PHPUnit\Framework\TestCase;

final class DefaultCommandTest extends TestCase
{
    public function testBuiltInCommandDefinitionsAndFactoriesAreComplete(): void
    {
        $app = new Application(); $app->addProvider(new DefaultCommandProvider());
        $expected = ['install', 'http check', 'http build-doc', 'server start', 'server stop', 'server restart', 'server reload', 'server status',
            'process show', 'process kill', 'task show', 'task reload', 'crontab show', 'crontab stop',
            'crontab stopAll', 'crontab resume', 'crontab resumeAll', 'crontab runJobNow',
            'crontab setCrontabRule', 'crontab reload'];
        $actual = [];
        foreach ($app->registry()->definitions() as $definition) {
            if (!$definition->hasActions()) { $actual[] = $definition->name; }
            foreach ($definition->actions() as $action) { $actual[] = $definition->name . ' ' . $action->name; }
        }
        sort($expected); sort($actual);
        self::assertSame($expected, $actual);
        foreach (array_keys($app->registry()->definitions()) as $name) {
            self::assertInstanceOf(CommandInterface::class, $app->registry()->create($name));
            self::assertNotSame('', $app->registry()->definitions()[$name]->summary());
            foreach ($app->registry()->definitions()[$name]->actions() as $action) {
                self::assertNotSame('', $action->summary());
            }
        }
    }

    public function testInvalidInputDoesNotInitializeFrameworkOrCreateCommands(): void
    {
        $app = new class extends CommandRunner {
            public int $initializations = 0;
            protected function initializeRuntime(?string $mode): void { ++$this->initializations; }
        };
        foreach ($app->registry()->definitions() as $definition) {
            $app->registry()->replace($definition, static function (): CommandInterface {
                self::fail('参数校验失败不应创建业务命令');
            });
        }
        foreach ([['process', 'kill', '--pid=bad'], ['server', 'start', '--mode'], ['server', 'restart', '--d=invalid'], ['server', 'restart', '--unknown'],
            ['crontab', 'setCrontabRule'], ['task', 'reload', '--timeout=0'], ['server', 'typo']] as $argv) {
            self::assertSame(2, $app->dispatch($argv)->exitCode, implode(' ', $argv));
        }
        foreach ([[], ['--rolling=false']] as $options) {
            $result = $app->dispatch(['task', 'reload', '--timeout=10', ...$options]);
            self::assertSame(2, $result->exitCode);
            self::assertStringContainsString('--timeout requires --rolling', $result->message);
        }
        self::assertSame(0, $app->initializations);
    }

    public function testServerTimeoutRejectsInvalidInputBeforeCreatingCommand(): void
    {
        $app = new Application();
        $app->addProvider(new DefaultCommandProvider());
        $definition = $app->registry()->definition('server');
        $app->registry()->replace($definition, static function (): CommandInterface {
            self::fail('非法超时参数不应创建命令或发送停止信号');
        });
        foreach (['stop', 'restart'] as $action) {
            foreach (['--timeout=0', '--timeout=-1', '--timeout=abc', '--timeout=INF', '--timeout=1e999', '--timeout=', '--timeout'] as $option) {
                $result = $app->dispatch(['server', $action, $option]);
                self::assertSame(2, $result->exitCode, $action . ' ' . $option);
                self::assertStringContainsString('timeout', $result->message);
            }
            $help = $app->dispatch(['server', $action, '--help', '--timeout=bad']);
            self::assertSame(0, $help->exitCode);
            self::assertStringContainsString('--timeout', $help->message);
        }
    }

    public function testBuiltInOptionNamesAliasesAndDefaultsBind(): void
    {
        $app = new Application();
        $app->addProvider(new DefaultCommandProvider());
        $parser = new InputParser();
        $binder = new InputBinder();
        foreach ([
            [['server', 'start', '-d', '--mode=produce'], 'd', true],
            [['server', 'restart'], 'mode', 'dev'],
            [['server', 'restart'], 'd', true],
            [['server', 'restart', '--mode=produce', '--d=false'], 'mode', 'produce'],
            [['server', 'restart', '--d=false'], 'd', false],
            [['server', 'restart', '--force'], 'force', true],
            [['server', 'stop', '-force'], 'force', true],
            [['server', 'stop'], 'timeout', 15.0],
            [['server', 'restart'], 'timeout', 15.0],
            [['server', 'stop', '--timeout=60'], 'timeout', 60.0],
            [['server', 'restart', '--timeout=.5'], 'timeout', .5],
            [['process', 'kill', '--pid=9501', '--force=false'], 'pid', 9501],
            [['task', 'reload', '--rolling', '--timeout=5'], 'rolling', true],
            [['task', 'reload', '--rolling=true', '--timeout=5'], 'timeout', 5.0],
            [['crontab', 'setCrontabRule', '--taskName=demo', '--taskRule=* * * * *'], 'taskRule', '* * * * *'],
            [['server', 'status', '--watch'], 'watch', 2.0],
        ] as [$argv, $key, $expected]) {
            $parsed = $parser->parse($argv, $app->registry());
            self::assertSame($expected, $binder->bind($parsed->action ?? $parsed->command, $parsed->options, $parsed->words)->option($key));
        }
    }

    public function testReloadHelpStatesNativeWorkerScopeAndKeepsExistingOptions(): void
    {
        $app = new Application();
        $app->addProvider(new DefaultCommandProvider());
        foreach ([['server'], ['server', 'reload', '--help'], ['help', 'server', 'reload']] as $argv) {
            $result = $app->dispatch($argv);
            self::assertSame(0, $result->exitCode);
            self::assertStringContainsString('reload native Swoole Workers only', $result->message);
        }
        $reload = $app->registry()->definition('server')->actionDefinition('reload');
        self::assertSame(['mode'], array_keys($reload->options()));
    }

    public function testHelpListsCommandsGroupsAndActionsWithoutInitializingOrCreatingCommands(): void
    {
        $app = new class extends CommandRunner {
            public int $initializations = 0;
            protected function initializeRuntime(?string $mode): void { ++$this->initializations; }
        };
        $definitions = $app->registry()->definitions();
        foreach ($definitions as $definition) {
            $app->registry()->replace($definition, static function (): CommandInterface {
                self::fail('帮助不应创建命令或其业务依赖');
            });
        }
        $root = $app->dispatch([]);
        self::assertSame(0, $root->exitCode);
        self::assertStringContainsString('current support command is:', $root->message);
        self::assertStringNotContainsString('--mode', $root->message);
        foreach ($definitions as $definition) {
            self::assertStringContainsString($definition->name, $root->message);
            self::assertStringContainsString($definition->summary(), $root->message);
            if (!$definition->hasActions()) {
                continue;
            }
            $group = $app->dispatch([$definition->name]);
            self::assertSame(0, $group->exitCode);
            self::assertStringContainsString('current support action is:', $group->message);
            foreach ($definition->actions() as $action) {
                self::assertStringContainsString($action->name, $group->message);
                $help = $app->dispatch([$definition->name, $action->name, '--help']);
                self::assertSame(0, $help->exitCode);
                self::assertStringContainsString('Usage:', $help->message);
                foreach ($action->options() as $option) {
                    self::assertStringContainsString('--' . $option->name, $group->message);
                    self::assertStringContainsString('--' . $option->name, $help->message);
                }
            }
        }
        $start = $app->dispatch(['server', 'start', '--help']);
        self::assertStringNotContainsString('--force', $start->message);
        self::assertSame(0, $app->dispatch(['help', 'process', 'kill'])->exitCode);
        self::assertSame(0, $app->initializations);
    }
}
