<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use Closure;
use EasySwoole\Command\Application;
use EasySwoole\Command\Definition\CommandDefinition;
use EasySwoole\Command\Result\CommandResult;
use EasySwoole\Command\Console\Console;
use EasySwoole\Command\Input\Input;
use EasySwoole\Command\Exception\InputException;
use EasySwoole\Component\Singleton;
use EasySwoole\EasySwoole\Core;
use EasySwoole\EasySwoole\Internal\Command\DefaultCommandProvider;
use EasySwoole\EasySwoole\Internal\Environment;

/** 公开命令入口，注册组件 Provider 并装配框架内置命令。 */
class CommandRunner extends Application
{
    use Singleton;

    public function __construct()
    {
        parent::__construct('EasySwoole');
        $this->addProvider(new DefaultCommandProvider());
        $this->middleware(function (CommandDefinition $definition, Input $input, Console $console, callable $next): CommandResult {
            $mode = $input->option('mode');
            if ($input->provided('mode') && is_string($mode) && !Environment::isValidMode($mode)) {
                throw new InputException(trim($mode) === '' ? 'mode cannot be empty' : 'invalid run mode');
            }
            $action = $definition->actionDefinition($input->action());
            // 普通命令默认初始化，组或 action 可显式跳过；帮助与校验已由组件先处理。
            if ($action?->meta('runtime') ?? $definition->meta('runtime') ?? true) {
                $this->initializeRuntime($mode ?? 'dev');
            }
            $watch = $action?->meta('watch') ?? $definition->meta('watch');
            if (!$watch || !$input->provided('watch')) {
                return $next();
            }
            $latest = CommandResult::success();
            $console->live(static function () use ($next, $watch, &$latest) {
                $latest = $next();
                if ($latest->exitCode !== 0) {
                    return false;
                }
                // 文本消息可直接展示。只返回数据时，由命令提供的闭包构建完整视图，分屏交给 Command。
                return $latest->message ?? ($watch instanceof Closure ? $watch($latest->data) : '');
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
