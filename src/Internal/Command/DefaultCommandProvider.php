<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use EasySwoole\Command\CommandRegistry;
use EasySwoole\Command\Contracts\CommandProviderInterface;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\CrontabCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\HttpCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\InstallCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\TaskCommand;

final class DefaultCommandProvider implements CommandProviderInterface
{
    public function register(CommandRegistry $registry): void
    {
        foreach ([InstallCommand::class, ServerCommand::class,
            ProcessCommand::class, CrontabCommand::class,
            TaskCommand::class, HttpCommand::class] as $class) {
            $registry->register($class::createDefinition(), static fn () => new $class());
        }
    }
}
