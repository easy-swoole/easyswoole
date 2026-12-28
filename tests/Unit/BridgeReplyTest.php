<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Runtime\BridgeReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use TypeError;

final class BridgeReplyTest extends TestCase
{
    public static function replyData(): iterable
    {
        yield '无业务数据' => [null];
        yield '空数组' => [[]];
        yield '文本' => ['操作完成'];
        yield '二进制字符串' => ["\xAA\x55\0"];
        yield '嵌套数组保留原始类型' => [['pid' => 123, 'ready' => true, 'load' => 0.5,
            'detail' => ['error' => null, 'bytes' => "\xFF\0"]]];
    }

    #[DataProvider('replyData')]
    public function testRepliesPreserveAllowedData(array|string|null $data): void
    {
        self::assertSame($data, BridgeReply::success($data)->data);
        self::assertSame($data, BridgeReply::failure('operation failed', $data)->data);
        self::assertSame($data, (new BridgeReply(data: $data))->data);
    }

    public static function invalidReplyData(): iterable
    {
        yield '整数' => [123];
        yield '浮点数' => [0.5];
        yield '布尔值' => [true];
        yield '对象' => [new stdClass()];
        yield '闭包' => [static fn (): int => 1];
    }

    #[DataProvider('invalidReplyData')]
    public function testUnsupportedTopLevelDataIsRejectedByTheTypeDeclaration(mixed $data): void
    {
        $this->expectException(TypeError::class);
        BridgeReply::success($data);
    }
}
