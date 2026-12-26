<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command;

use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Console\Console;

abstract class FrameworkAction
{
    protected Console $console;
    protected ?RuntimeClient $runtime = null;
    public function __construct(?RuntimeClient $runtime = null)
    { $this->runtime = $runtime; }
    abstract public static function createDefinition(): ActionDefinition;
    final public function execute(Input $input, Console $console): CommandResult
    {
        $this->console = $console;
        $this->runtime ??= new RuntimeClient();
        $this->runtime->setMode($input->option('mode') ?? 'dev');
        return $this->handle($input);
    }
    abstract protected function handle(Input $input): CommandResult;
    protected function isInteractive(): bool { return $this->console->interactive(); }
    protected function readInput(string $prompt): ?string { return $this->console->prompt($prompt); }
}
