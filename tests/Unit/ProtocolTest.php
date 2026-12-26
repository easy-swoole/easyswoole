<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Internal\Command\RuntimeClient;
use PHPUnit\Framework\TestCase;

final class ProtocolTest extends TestCase
{
    public function testSplitHeaderAndBodyAreReadAsOneFrame(): void
    {
        (new RuntimeClient())->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = \Swoole\Coroutine\Socket::import($pair[0]);
            $json = json_encode(['value' => '中文'], JSON_THROW_ON_ERROR);
            $packet = pack('N', strlen($json)) . $json;
            \Swoole\Coroutine::create(static function () use ($pair, $packet): void {
                fwrite($pair[1], substr($packet, 0, 2));
                \Swoole\Coroutine::sleep(.01);
                fwrite($pair[1], substr($packet, 2));
            });
            self::assertSame(['value' => '中文'], Protocol::receive($socket, hrtime(true) / 1e9 + 1));
            fclose($pair[0]); fclose($pair[1]);
        });
    }

    public function testOversizedLengthIsRejectedBeforeReadingBody(): void
    {
        (new RuntimeClient())->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = \Swoole\Coroutine\Socket::import($pair[0]);
            fwrite($pair[1], pack('N', Protocol::MAX_BYTES + 1));
            try {
                $this->expectException(\LengthException::class);
                Protocol::receive($socket, hrtime(true) / 1e9 + 1);
            } finally { fclose($pair[0]); fclose($pair[1]); }
        });
    }
}
