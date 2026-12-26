<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Http;

use EasySwoole\EasySwoole\Trigger;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\{Request, Response};
use RuntimeException;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Throwable;

/** 一次请求只安排一次最终提交，用户钩子的顺序保持不变。 */
final class RequestHandler
{
    public function __construct(
        private readonly Dispatcher $dispatcher,
        private readonly mixed $onRequest = null,
        private readonly mixed $afterRequest = null,
        private readonly mixed $exceptionHandler = null,
    ) {}

    public function __invoke(SwooleRequest $nativeRequest, SwooleResponse $nativeResponse): void
    {
        $request = new Request($nativeRequest);
        $response = new Response($nativeResponse);
        $commit = true;
        try {
            if ($this->onRequest === null || ($this->onRequest)($request, $response) !== false) {
                $this->dispatcher->dispatch($request, $response);
            }
        } catch (Throwable $error) {
            $commit = $this->handleException($error, $request, $response) && $commit;
        } finally {
            try {
                if ($this->afterRequest !== null) { ($this->afterRequest)($request, $response); }
            } catch (Throwable $error) { $commit = $this->handleException($error, $request, $response) && $commit; }
            try {
                if (!$commit) {
                    $nativeResponse->status(500);
                    $nativeResponse->end('Internal Server Error');
                } elseif ($response->isEndResponse() < Response::STATUS_REAL_END && !$response->__response()) {
                    Trigger::getInstance()->throwable(new RuntimeException('HTTP response commit failed'));
                }
            } catch (Throwable $error) { Trigger::getInstance()->throwable($error); }
        }
    }

    private function handleException(Throwable $error, Request $request, Response $response): bool
    {
        if ($this->exceptionHandler !== null) {
            try { ($this->exceptionHandler)($error, $request, $response); return true; }
            catch (Throwable $handlerError) { Trigger::getInstance()->throwable($handlerError); }
        }
        Trigger::getInstance()->throwable($error);
        if ($response->isEndResponse() !== Response::STATUS_NOT_END) { return true; }
        if ($response->getSendFile() !== null) {
            // 已选择文件时组件不能切换输出模式，结束原生响应，不能把原文件当 500 发送。
            return false;
        } elseif ($response->isChunk()) {
            $response->withStatus(500);
            $response->end();
        } else {
            $response->withStatus(500)->withBody(new Stream('Internal Server Error'));
        }
        return true;
    }
}
