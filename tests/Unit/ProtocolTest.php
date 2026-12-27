<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Deadline;
use LengthException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class ProtocolTest extends TestCase
{
    public function testExpiredBudgetDoesNotReadQueuedHeader(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $header = pack('N', 2);
            fwrite($pair[1], $header . '{}');
            try {
                try {
                    Protocol::receive($socket, Deadline::after(1, hrtime(true) / 1e9 - 2));
                    self::fail('expired budget must reject the read');
                } catch (RuntimeException $error) {
                    self::assertSame('operation timed out', $error->getMessage());
                }
                self::assertSame($header, $socket->recvAll(4, .1));
            } finally { fclose($pair[0]); fclose($pair[1]); }
        });
    }

    public function testSplitHeaderAndBodyAreReadAsOneFrame(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $json = json_encode(['value' => '中文'], JSON_THROW_ON_ERROR);
            $packet = pack('N', strlen($json)) . $json;
            Coroutine::create(static function () use ($pair, $packet): void {
                fwrite($pair[1], substr($packet, 0, 2));
                Coroutine::sleep(.01);
                fwrite($pair[1], substr($packet, 2));
            });
            self::assertSame(['value' => '中文'], Protocol::receive($socket, Deadline::after(1)));
            fclose($pair[0]); fclose($pair[1]);
        });
    }

    public function testOversizedLengthIsRejectedBeforeReadingBody(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            fwrite($pair[1], pack('N', Protocol::MAX_BYTES + 1));
            try {
                $this->expectException(LengthException::class);
                Protocol::receive($socket, Deadline::after(1));
            } finally { fclose($pair[0]); fclose($pair[1]); }
        });
    }
}
