<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use EasySwoole\Component\Singleton;
use EasySwoole\Process\ProcessRegistry as ComponentProcessRegistry;

/** 父进程首次创建，各组件继承同一份共享运行记录。 */
class ProcessRegistry extends ComponentProcessRegistry
{
    use Singleton;
}
