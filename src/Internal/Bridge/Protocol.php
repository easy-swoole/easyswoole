<?php

declare(strict_types=1);

namespace EasySwoole\EasySwoole\Internal\Bridge;

use EasySwoole\EasySwoole\Internal\Deadline;
use LengthException;
use RuntimeException;
use Swoole\Coroutine\Socket;
use UnexpectedValueException;

/** 四字节长度头加 JSON，完整收发共用单调时钟预算。 */
final class Protocol
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public static function send(Socket $socket, array $data, Deadline $deadline, int $maxBytes = self::MAX_BYTES): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > $maxBytes) {
            throw new LengthException('Bridge packet is too large');
        }
        $packet = pack('N', strlen($json)) . $json;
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
        $json = $socket->recvAll($length, $deadline->remaining());
        if ($json === false || strlen($json) !== $length) {
            throw new RuntimeException('incomplete Bridge packet');
        }
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new UnexpectedValueException('invalid Bridge packet');
        }
        return $data;
    }
}
