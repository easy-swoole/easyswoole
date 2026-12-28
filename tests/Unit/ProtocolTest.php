<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Test\Unit;

use EasySwoole\EasySwoole\Internal\Bridge\Protocol;
use EasySwoole\EasySwoole\Runtime\BridgeClient;
use EasySwoole\EasySwoole\Internal\Deadline;
use LengthException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class ProtocolTest extends TestCase
{
    public function testExpiredBudgetDoesNotReadQueuedHeader(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $payload = serialize([]);
            $header = pack('N', strlen($payload));
            fwrite($pair[1], $header . $payload);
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
            $data = ['value' => '中文', 'binary' => "\0\xAA\xFF\r\n", 'nested' => ['bytes' => "\xFF\0"], 'bool' => true, 'int' => 12, 'float' => 1.5, 'null' => null];
            $payload = serialize($data);
            $packet = pack('N', strlen($payload)) . $payload;
            Coroutine::create(static function () use ($pair, $packet): void {
                fwrite($pair[1], substr($packet, 0, 2));
                Coroutine::sleep(.01);
                fwrite($pair[1], substr($packet, 2));
            });
            self::assertSame($data, Protocol::receive($socket, Deadline::after(1)));
            fclose($pair[0]); fclose($pair[1]);
        });
    }

    public function testSendUsesNetworkLengthAndPreservesSerializedBytes(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $data = ['binary' => "\xAA\0\xFF", 'text' => '中文'];
            $payload = serialize($data);
            try {
                Protocol::send($socket, $data, Deadline::after(1));
                self::assertSame(pack('N', strlen($payload)), fread($pair[1], 4));
                self::assertSame($payload, fread($pair[1], strlen($payload)));
                try {
                    Protocol::send($socket, $data, Deadline::after(1), strlen($payload) - 1);
                    self::fail('超出包长限制时不能发送数据');
                } catch (LengthException $error) {
                    self::assertSame('Bridge packet is too large', $error->getMessage());
                }
                stream_set_blocking($pair[1], false);
                self::assertSame('', stream_get_contents($pair[1]));
            } finally {
                fclose($pair[0]); fclose($pair[1]);
            }
        });
    }

    public static function invalidPayloads(): iterable
    {
        yield '损坏序列化数据' => ['not serialized'];
        yield '顶层不是数组' => [serialize(false)];
        yield '旧 JSON 负载' => ['{"value":1}'];
    }

    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadFailsThroughProtocolException(string $payload): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function () use ($payload): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            fwrite($pair[1], pack('N', strlen($payload)) . $payload);
            try {
                $this->expectException(UnexpectedValueException::class);
                $this->expectExceptionMessage('invalid Bridge packet');
                Protocol::receive($socket, Deadline::after(1));
            } finally {
                fclose($pair[0]); fclose($pair[1]);
            }
        });
    }

    public function testDecodeDoesNotInstantiatePayloadClassesOrRunWakeup(): void
    {
        ProtocolWakeupProbe::$woken = false;
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $payload = serialize(['data' => new ProtocolWakeupProbe()]);
            fwrite($pair[1], pack('N', strlen($payload)) . $payload);
            try {
                $received = Protocol::receive($socket, Deadline::after(1));
                self::assertSame('__PHP_Incomplete_Class', get_debug_type($received['data']));
                self::assertFalse(ProtocolWakeupProbe::$woken);
            } finally {
                fclose($pair[0]); fclose($pair[1]);
            }
        });
    }

    public function testIncompleteSerializedBodyStillReportsIncompletePacket(): void
    {
        (new BridgeClient(sys_get_temp_dir(), 'dev'))->run(function (): void {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $socket = Socket::import($pair[0]);
            $payload = serialize(['value' => 'incomplete']);
            fwrite($pair[1], pack('N', strlen($payload)) . substr($payload, 0, -3));
            fclose($pair[1]);
            try {
                $this->expectExceptionMessage('incomplete Bridge packet');
                Protocol::receive($socket, Deadline::after(1));
            } finally {
                fclose($pair[0]);
            }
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

/** 验证反序列化边界，不参与任何生产代码。 */
final class ProtocolWakeupProbe
{
    public static bool $woken = false;
    public function __wakeup(): void { self::$woken = true; }
}
