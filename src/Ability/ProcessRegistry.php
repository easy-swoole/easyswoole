<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Ability;

use EasySwoole\Component\Singleton;

/** 父进程首次创建，各组件继承同一份共享运行记录。 */
class ProcessRegistry extends \EasySwoole\Process\ProcessRegistry
{
    use Singleton;
}
