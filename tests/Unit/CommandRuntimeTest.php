<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Ability\CommandRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class CommandRuntimeTest extends TestCase
{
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
            self::assertSame([], $runner->modes);
            self::assertSame(0, $created);
            $result = $runner->dispatch(['business', '--mode=produce', '--id=12']);
            self::assertSame(0, $result->exitCode);
            self::assertSame([$database, 12], $result->data);
            self::assertSame(['produce'], $runner->modes);
            self::assertSame(1, $created);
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
}
