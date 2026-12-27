<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use EasySwoole\Command\Application;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Exception\InputException;
use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommandProvider;
use EasySwoole\EasySwoole\Internal\Command\Utility;

/** 公开命令入口，注册组件 Provider 并装配框架内置命令。 */
class CommandRunner extends Application
{
    use Singleton;

    public function __construct()
    {
        parent::__construct('EasySwoole');
        $this->addProvider(new DefaultCommandProvider());
        $this->middleware(function (CommandDefinition $definition, Input $input, Console $console, callable $next): CommandResult {
            if ($input->provided('mode') && $input->option('mode') === '') {
                throw new InputException('mode cannot be empty');
            }
            $action = $definition->actionDefinition($input->action());
            // 普通命令默认初始化，组或 action 可显式跳过；帮助与校验已由组件先处理。
            if ($action?->meta('runtime') ?? $definition->meta('runtime') ?? true) {
                Utility::opCacheClear();
                $this->initializeRuntime($input->option('mode') ?? 'dev');
            }
            if (!($action?->meta('watch') ?? $definition->meta('watch')) || !$input->provided('watch')) {
                return $next();
            }
            $latest = CommandResult::success();
            $console->live(function () use ($next, &$latest) {
                $latest = $next();
                return $latest->exitCode === 0 ? ($latest->message ?? '') : false;
            }, $input->option('watch'));
            // 成功的实时帧已经显示；错误消息交由 Application 输出。
            if ($latest->exitCode === 0) {
                $latest->message = null;
            }
            return $latest;
        });
    }

    protected function initializeRuntime(?string $mode): void { Core::getInstance()->initialize($mode); }
}
