<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Definition\{ActionDefinition, Option};
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\EasySwoole\Internal\Command\FrameworkAction;
use EasySwoole\HttpAnnotation\AnnotationChecker;

class HttpCheckAction extends FrameworkAction
{
    public static function createDefinition(): ActionDefinition
    {
        return ActionDefinition::create('check')->description('check HTTP controller declarations')
            ->option(Option::string('mode', 'run mode, such as --mode=dev'))
            ->option(Option::string('path', 'controller file or directory')
                ->validate(static fn ($path) => $path === null || trim($path) !== '' ? true : 'path cannot be empty'));
    }

    protected function handle(Input $input): CommandResult
    {
        $path = $input->option('path') ?? 'App/HttpController';
        if (!str_starts_with($path, '/') && !str_contains($path, '://')) {
            $path = EASYSWOOLE_ROOT . '/' . $path;
        }
        if (str_starts_with($path, 'phar://')) {
            return CommandResult::failure('PHAR declaration scanning is unsupported; run http check before packaging');
        }
        AnnotationChecker::check($path);
        return CommandResult::success('HTTP declarations checked: ' . $path, ['path' => $path]);
    }
}
