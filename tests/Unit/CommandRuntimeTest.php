<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\CommandRegistry;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Console\Terminal;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Contracts\CommandProviderInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\Argument;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Event\ExceptionEvent;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Validation\Rules;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class CommandRuntimeTest extends TestCase
{
    public static function emptyModeCommands(): iterable
    {
        yield '启动' => [['server', 'start']];
        yield '状态' => [['server', 'status']];
        yield '重启' => [['server', 'restart']];
        yield '进程' => [['process', 'show']];
        yield '任务' => [['task', 'show']];
        yield '定时任务' => [['crontab', 'show']];
        yield 'HTTP 检查' => [['http', 'check']];
        yield 'HTTP 文档' => [['http', 'build-doc']];
    }

    #[DataProvider('emptyModeCommands')]
    public function testExplicitEmptyModeFailsBeforeInitializationAndLazyFactory(array $arguments): void
    {
        $runner = new class extends CommandRunner {
            protected function initializeRuntime(?string $mode): void
            {
                TestCase::fail('空模式不能初始化运行环境');
            }
        };
        $definition = $runner->registry()->definition($arguments[0]);
        $runner->registry()->replace($definition, static function (): CommandInterface {
            self::fail('空模式不能构造或执行命令');
        });
        $result = $runner->dispatch([...$arguments, '--mode=']);
        self::assertSame(2, $result->exitCode);
        self::assertSame('mode cannot be empty', $result->message);
        // 帮助请求沿用组件语义，检查未知选项但跳过参数值校验。
        self::assertSame(0, $runner->dispatch([...$arguments, '--mode=', '--help'])->exitCode);
    }

    public function testDefaultInitializationPrecedesLazyFactoryAndUsesParsedMode(): void
    {
        $database = new stdClass();
        $runner = new class($database) extends CommandRunner {
            public array $modes = [];
            public function __construct(private object $database) { parent::__construct(); }
            protected function initializeRuntime(?string $mode): void
            {
                $this->modes[] = $mode;
                Di::getInstance()->set('test.command.database', $this->database);
            }
        };
        $definition = CommandDefinition::create('business')
            ->option(Option::string('mode'))
            ->option(Option::integer('id', required: true));
        $created = 0;
        $runner->registry()->register($definition, function () use ($definition, $database, &$created): CommandInterface {
            self::assertSame($database, Di::getInstance()->get('test.command.database'));
            ++$created;
            return new class($definition, Di::getInstance()->get('test.command.database')) implements CommandInterface {
                public function __construct(private CommandDefinition $definition, private object $database) {}
                public function definition(): CommandDefinition { return $this->definition; }
                public function execute(Input $input, Console $console): CommandResult
                {
                    return CommandResult::success(data: [$this->database, $input->option('id')]);
                }
            };
        });
        try {
            self::assertSame(0, $runner->dispatch(['business', '--help'])->exitCode);
            self::assertSame(2, $runner->dispatch(['business', '--id=bad'])->exitCode);
            foreach ([
                '' => 'mode cannot be empty',
                " \t " => 'mode cannot be empty',
                '../dev' => 'invalid run mode',
                "de\0v" => 'invalid run mode',
            ] as $mode => $message) {
                $result = $runner->dispatch(['business', "--mode={$mode}", '--id=12']);
                self::assertSame(2, $result->exitCode);
                self::assertSame($message, $result->message);
            }
            self::assertSame([], $runner->modes);
            self::assertSame(0, $created);
            // 空白只用于判空，有效模式名原样传递。
            $result = $runner->dispatch(['business', '--mode= test env ', '--id=12']);
            self::assertSame(0, $result->exitCode);
            self::assertSame([$database, 12], $result->data);
            self::assertSame([' test env '], $runner->modes);
            self::assertSame(1, $created);

            // 同一 Runner 再次分发时，业务工厂仍在本次初始化之后执行。
            Di::getInstance()->delete('test.command.database');
            $result = $runner->dispatch(['business', '--id=13']);
            self::assertSame(0, $result->exitCode);
            self::assertSame([$database, 13], $result->data);
            self::assertSame([' test env ', 'dev'], $runner->modes);
            self::assertSame(2, $created);
        } finally {
            Di::getInstance()->delete('test.command.database');
        }
    }

    public static function initializationPolicies(): iterable
    {
        yield '默认初始化' => [null, null, true];
        yield '组关闭' => [false, null, false];
        yield 'action 关闭' => [true, false, false];
        yield 'action 覆盖组关闭' => [false, true, true];
        yield 'action 关闭覆盖默认' => [null, false, false];
    }

    #[DataProvider('initializationPolicies')]
    public function testPolicyPrecedenceAndDefaultDevMode(?bool $group, ?bool $action, bool $initialize): void
    {
        $runner = new class extends CommandRunner {
            public array $modes = [];
            protected function initializeRuntime(?string $mode): void { $this->modes[] = $mode; }
        };
        $definition = CommandDefinition::create('business');
        if ($group !== null) {
            $definition->metadata('runtime', $group);
        }
        $operation = ActionDefinition::create('run');
        if ($action !== null) {
            $operation->metadata('runtime', $action);
        }
        $definition->action($operation);
        $runner->registry()->register($definition, static fn () => new class($definition) implements CommandInterface {
            public function __construct(private CommandDefinition $definition) {}
            public function definition(): CommandDefinition { return $this->definition; }
            public function execute(Input $input, Console $console): CommandResult { return CommandResult::success(); }
        });
        self::assertSame(0, $runner->dispatch(['business', 'run'])->exitCode);
        self::assertSame($initialize ? ['dev'] : [], $runner->modes);
    }

    public function testInitializationFailureDoesNotConstructOrExecuteCommand(): void
    {
        $runner = new class extends CommandRunner {
            protected function initializeRuntime(?string $mode): void { throw new RuntimeException('database initialization failed'); }
        };
        $runner->registry()->register(CommandDefinition::create('business'), static function (): CommandInterface {
            self::fail('初始化失败不能继续构造或执行业务命令');
        });
        $result = $runner->dispatch(['business']);
        self::assertSame(1, $result->exitCode);
        self::assertSame('database initialization failed', $result->message);
    }

    public function testExternalComponentCanOptOutOfFrameworkInitialization(): void
    {
        $dependency = new stdClass();
        $runner = new class extends CommandRunner {
            public int $initializations = 0;
            protected function initializeRuntime(?string $mode): void { ++$this->initializations; }
        };
        $runner->addProvider(new class($dependency) implements CommandProviderInterface {
            public function __construct(private object $dependency) {}
            public function register(CommandRegistry $registry): void
            {
                $registry->add(new class($this->dependency) implements CommandInterface {
                    public function __construct(private object $dependency) {}
                    public function definition(): CommandDefinition { return CommandDefinition::create('component')->description('Component commands')->metadata('runtime', false)->action(ActionDefinition::create('check')->option(Option::flag('enabled'))); }
                    public function execute(Input $input, Console $console): CommandResult { return CommandResult::success(data: [$this->dependency, $input->option('enabled')]); }
                });
            }
        });
        $result = $runner->dispatch(['component', 'check', '--enabled']);
        self::assertSame(0, $result->exitCode);
        self::assertSame([$dependency, true], $result->data);
        self::assertSame(0, $runner->initializations);
    }

    public function testValidationPrecedesInitializationAndFactoryErrorsReachObserver(): void
    {
        $error = new RuntimeException('component failure', 0, new LogicException('original cause'));
        $runner = new class extends CommandRunner {
            public int $initializations = 0;
            protected function initializeRuntime(?string $mode): void { ++$this->initializations; }
        };
        $count = Argument::integer('count', required: true)->validate(Rules::range(1, 5));
        $action = ActionDefinition::create('run')->argument($count)->metadata('runtime', true);
        $action->validateInput(static fn (Input $input): bool|string =>
            $input->argument('count') === 2 ? 'count is unavailable' : true);
        $definition = CommandDefinition::create('component')->action($action);
        $created = 0;
        $runner->registry()->register($definition, function () use (&$created): CommandInterface {
            ++$created;
            throw new LogicException('factory must not run');
        });
        $events = [];
        $runner->onException(function (ExceptionEvent $event) use (&$events): void { $events[] = $event; });

        // 输入失败早于运行环境和业务工厂；观察器仍可记录原始输入异常。
        self::assertSame(2, $runner->dispatch(['component', 'run', '0'])->exitCode);
        self::assertSame('component', $events[0]->command);
        self::assertSame('run', $events[0]->action);
        self::assertNull($events[0]->input);
        self::assertSame(0, $runner->initializations);
        self::assertSame(0, $created);

        self::assertSame(2, $runner->dispatch(['component', 'run', '2'])->exitCode);
        self::assertSame('count is unavailable', $events[1]->error->getMessage());
        self::assertSame(0, $runner->initializations);
        self::assertSame(0, $created);

        $runner->registry()->replace($definition, static fn () => throw $error);
        self::assertSame(1, $runner->dispatch(['component', 'run', '3'])->exitCode);
        self::assertSame($error, $events[2]->error);
        self::assertSame(3, $events[2]->input->argument('count'));
        self::assertSame(1, $runner->initializations);
    }

    public function testWatchRefreshesWithoutReinitializingAndRetainsLastData(): void
    {
        $runner = new class extends CommandRunner {
            public array $modes = [];
            protected function initializeRuntime(?string $mode): void { $this->modes[] = $mode; }
        };
        $command = new class implements CommandInterface {
            public int $frames = 0;
            public function definition(): CommandDefinition {
                return CommandDefinition::create('component')->description('Component commands')->action(ActionDefinition::create('status')
                    ->option(Option::string('mode'))->option(Option::number('watch', implicit: .01))
                    ->metadata('runtime', true)->metadata('watch', true));
            }
            public function execute(Input $input, Console $console): CommandResult {
                return ++$this->frames === 3 ? CommandResult::failure('Bridge offline', data: ['frame' => 3])
                    : CommandResult::success('snapshot', ['frame' => $this->frames]);
            }
        };
        $terminal = new class extends Terminal {
            public bool $closed = false;
            public array $frames = [];
            private float $time = 0;
            public function open(): void {}
            public function close(): void { $this->closed = true; }
            public function dimensions(): array { return [24, 80]; }
            public function frame(string $text): void { $this->frames[] = $text; }
            public function now(): float { return $this->time; }
            public function wait(float $seconds): bool { $this->time += max(.01, $seconds); return false; }
        };
        $runner->addCommand($command);
        $result = $runner->dispatch(['component', 'status', '--mode=test', '--watch'], new Console(terminal: $terminal));
        self::assertSame(['test'], $runner->modes);
        self::assertSame(3, $command->frames);
        self::assertCount(2, $terminal->frames);
        self::assertStringEndsWith('snapshot', $terminal->frames[1]);
        self::assertSame(1, $result->exitCode);
        self::assertSame('Bridge offline', $result->message);
        self::assertSame(['frame' => 3], $result->data);
        self::assertTrue($terminal->closed);
    }
}
