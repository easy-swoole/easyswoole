<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Runtime;

/** 管理结果只承载数组、字符串或无数据，与 CLI 退出码和终端渲染分开。 */
final readonly class BridgeReply
{
    public function __construct(
        public string $code = 'ok',
        public ?string $message = null,
        public array|string|null $data = null,
        public ?string $runId = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->code === 'ok';
    }

    public static function success(array|string|null $data = null, ?string $message = null): self
    {
        return new self(data: $data, message: $message);
    }

    public static function failure(string $message, array|string|null $data = null): self
    {
        return new self('error', $message, $data);
    }
}
