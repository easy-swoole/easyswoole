<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\EasySwoole\Internal\Deadline;
use LengthException;
use RuntimeException;
use Swoole\Coroutine\Socket;
use UnexpectedValueException;

/** 四字节网络字节序长度头加 PHP 序列化数据，完整收发共用单调时钟预算。 */
final class Protocol
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public static function send(Socket $socket, array $data, Deadline $deadline, int $maxBytes = self::MAX_BYTES): void
    {
        $payload = serialize($data);
        if (strlen($payload) > $maxBytes) {
            throw new LengthException('Bridge packet is too large');
        }
        $packet = pack('N', strlen($payload)) . $payload;
        if ($socket->sendAll($packet, $deadline->remaining()) !== strlen($packet)) {
            throw new RuntimeException('cannot send complete Bridge packet: ' . $socket->errMsg);
        }
    }

    public static function receive(Socket $socket, Deadline $deadline, int $maxBytes = self::MAX_BYTES): array
    {
        $header = $socket->recvAll(4, $deadline->remaining());
        if ($header === false || strlen($header) !== 4) {
            throw new RuntimeException('cannot read Bridge packet header');
        }
        $length = unpack('Nlength', $header)['length'];
        if ($length <= 0 || $length > $maxBytes) {
            throw new LengthException('invalid Bridge packet length');
        }
        $payload = $socket->recvAll($length, $deadline->remaining());
        if ($payload === false || strlen($payload) !== $length) {
            throw new RuntimeException('incomplete Bridge packet');
        }
        // Bridge 只传普通数据，不还原客户端或服务端提供的对象实例。
        $data = @unserialize($payload, ['allowed_classes' => false]);
        if (!is_array($data)) {
            throw new UnexpectedValueException('invalid Bridge packet');
        }
        return $data;
    }
}
