<?php

declare(strict_types=1);

namespace App\HttpController;

use EasySwoole\EasySwoole\Ability\TaskManager;
use EasySwoole\EasySwoole\RuntimeTestTask;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, Param};
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use RuntimeException;

final class Index extends AnnotationController
{
    #[Api]
    public function index(): void { $this->writeJson(200, ['value' => 'hello']); }

    #[Api]
    public function test(#[Param(from: ParamFrom::ROUTE)] string $who): void { $this->writeJson(200, ['hello' => $who]); }

    #[Api]
    public function task(): void
    {
        $result = TaskManager::getInstance()->sync(new RuntimeTestTask());
        $this->writeJson(200, $result);
    }

    #[Api]
    public function failure(): void { throw new RuntimeException('private exception detail'); }

    #[Api]
    public function fileFailure(): void
    {
        $this->response()->sendFile(RUNNING_ROOT . '/secret');
        throw new RuntimeException('failed file response');
    }

    #[Api]
    public function block(): void { usleep(350000); $this->writeJson(); }
    #[Api]
    public function logicalEnd(): void { $this->response()->write('ended'); $this->response()->end(); }

    #[Api]
    public function chunk(): void
    {
        $this->response()->enableChunk();
        $this->response()->write('part-a');
        $this->response()->write('part-b');
        $this->response()->end();
    }

    #[Api]
    public function download(): void { $this->response()->sendFile(RUNNING_ROOT . '/secret'); }

    #[Api]
    public function handledFailure(): void { throw new RuntimeException('handled failure'); }

    #[Api]
    public function afterFailure(): void { $this->response()->write('partial body'); }

}
