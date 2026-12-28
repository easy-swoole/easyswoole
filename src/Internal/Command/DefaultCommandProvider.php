<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use EasySwoole\Command\CommandRegistry;
use EasySwoole\Command\Contracts\CommandProviderInterface;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\CrontabCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\InstallCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\HttpCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ProcessCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\ServerCommand;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommand\TaskCommand;

final class DefaultCommandProvider implements CommandProviderInterface
{
    public function register(CommandRegistry $registry): void
    {
        $registry->add(new InstallCommand());
        $registry->add(new ServerCommand());
        $registry->add(new ProcessCommand());
        $registry->add(new CrontabCommand());
        $registry->add(new TaskCommand());
        $registry->add(new HttpCommand());
    }
}
