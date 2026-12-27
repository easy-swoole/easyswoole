<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Runtime;

/** 普通管理结果，与 CLI 退出码和终端渲染分开。 */
final readonly class BridgeReply
{
    public function __construct(
        public string $code = 'ok',
        public ?string $message = null,
        public mixed $data = null,
        public ?string $runId = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->code === 'ok';
    }

    public static function success(mixed $data = null, ?string $message = null): self
    {
        return new self(data: $data, message: $message);
    }

    public static function failure(string $message, mixed $data = null): self
    {
        return new self('error', $message, $data);
    }
}
