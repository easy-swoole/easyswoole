<?php

declare(strict_types=1);

namespace App;

use Closure;
use EasySwoole\Bridge\CommandInterface;
use EasySwoole\Bridge\Package;

final class FixtureCommand implements CommandInterface
{
    public function __construct(private string $name, private Closure $handler) {}

    public function commandName(): string { return $this->name; }

    public function exec(Package $request, Package $responsePackage): void
    {
        $responsePackage->args = ($this->handler)($request->args);
    }
}
