<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Command\DefaultCommand;

use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Contracts\CommandInterface;
use EasySwoole\Command\Definition\ActionDefinition;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Definition\Option;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Component\Container\Di;
use EasySwoole\EasySwoole\Internal\Http\Dispatcher;
use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Document\Document;
use RuntimeException;

/** 复用初始化后的 HTTP 配置与注解组件，检查和构建均不创建服务。 */
class HttpCommand implements CommandInterface
{
    public function definition(): CommandDefinition
    {
        return CommandDefinition::create('http')->description('EasySwoole HTTP tools')
            ->action(ActionDefinition::create('check')->description('check HTTP annotation declarations')
                ->option(Option::string('mode', 'run mode, such as --mode=produce', default: 'dev')))
            ->action(ActionDefinition::create('build-doc')->description('check declarations and build HTML documentation')
                ->option(Option::string('mode', 'run mode, such as --mode=produce', default: 'dev'))
                ->option(Option::string('output', 'output HTML file; default http-document.html in runtime root')
                    ->validate(static fn ($value) => $value === null || trim($value) !== '' ? true : 'output must not be empty')));
    }

    public function execute(Input $input, Console $console): CommandResult
    {
        $config = Dispatcher::getInstance()->getConfig();
        $directory = $config->getControllerDir() ?: EASYSWOOLE_ROOT . '/App/HttpController';
        // 注解组件的源码扫描暂不支持包内反射路径，按既有约定在打包前执行。
        if (str_starts_with($directory, 'phar://')) {
            throw new RuntimeException('HTTP checks and documentation must run against source files before PHAR packaging');
        }
        AnnotationChecker::check($directory);
        if ($input->action() === 'check') {
            return CommandResult::success('HTTP annotation check passed: ' . $directory, ['path' => $directory]);
        }

        // 项目可在 bootstrap.php 或 initialize() 中注册 Document 工厂，自定义文档信息和路由映射。
        $document = Di::getInstance()->get(Document::class)
            ?? new Document($directory, $config->getNamespacePrefix());
        $html = $document->scan2Html();
        $target = $input->option('output') ?? RUNNING_ROOT . '/http-document.html';
        if (!str_starts_with($target, '/')) {
            $target = RUNNING_ROOT . '/' . $target;
        }
        $outputDirectory = dirname($target);
        if (!is_dir($outputDirectory) && !@mkdir($outputDirectory, 0777, true)) {
            throw new RuntimeException('cannot create documentation directory: ' . $outputDirectory);
        }
        if (file_put_contents($target, $html) === false) {
            throw new RuntimeException('cannot write HTTP documentation: ' . $target);
        }
        return CommandResult::success('HTTP documentation generated: ' . $target, ['path' => $directory, 'output' => $target]);
    }
}
