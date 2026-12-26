<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\EasySwoole\Internal\Command\FrameworkCommand;

final class HttpCommand extends FrameworkCommand
{
    protected const NAME = 'http';
    protected const DESCRIPTION = 'HTTP declaration tools';
    protected const ACTIONS = ['check' => HttpCheckAction::class];
}
