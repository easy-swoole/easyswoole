<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use LengthException;
use RuntimeException;
use Swoole\Coroutine\Socket;
use UnexpectedValueException;

/** 四字节长度头加 JSON，完整收发共用单调时钟预算。 */
final class Protocol
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public static function remaining(float $deadline): float
    {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0) { throw new RuntimeException('Bridge request timeout'); }
        return $remaining;
    }

    public static function send(Socket $socket, array $data, float $deadline, int $maxBytes = self::MAX_BYTES): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > $maxBytes) { throw new LengthException('Bridge packet is too large'); }
        $packet = pack('N', strlen($json)) . $json;
        if ($socket->sendAll($packet, self::remaining($deadline)) !== strlen($packet)) {
            throw new RuntimeException('cannot send complete Bridge packet: ' . $socket->errMsg);
        }
    }

    public static function receive(Socket $socket, float $deadline, int $maxBytes = self::MAX_BYTES): array
    {
        $header = $socket->recvAll(4, self::remaining($deadline));
        if ($header === false || strlen($header) !== 4) { throw new RuntimeException('cannot read Bridge packet header'); }
        $length = unpack('Nlength', $header)['length'];
        if ($length <= 0 || $length > $maxBytes) { throw new LengthException('invalid Bridge packet length'); }
        $json = $socket->recvAll($length, self::remaining($deadline));
        if ($json === false || strlen($json) !== $length) { throw new RuntimeException('incomplete Bridge packet'); }
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) { throw new UnexpectedValueException('invalid Bridge packet'); }
        return $data;
    }
}
