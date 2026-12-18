<?php

declare(strict_types=1);

// A WebSocket server on the address of the first argument (RFC 6455). It echoes each text frame
// with `echo ` before it and each binary frame as it is, answers a ping with a pong and a close
// with a close.
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static fn (): never => exit(0));

$server = stream_socket_server('tcp://'.($argv[1] ?? ''), $code, $message);

if ($server === false) {
    fwrite(STDERR, $message."\n");

    exit(1);
}

// A frame of the server, without a mask.
$frame = static function (int $opcode, string $payload): string {
    $length = strlen($payload);
    $head = pack('C', 0x80 | $opcode);

    return $head.match (true) {
        $length < 126 => pack('C', $length),
        $length < 65_536 => chr(126).pack('n', $length),
        default => chr(127).pack('J', $length),
    }.$payload;
};

/** @var array<int, array{resource, string, bool}> $clients */
$clients = [];

for (; ;) {
    $read = [$server, ...array_column($clients, 0)];
    $write = null;
    $except = null;

    if (@stream_select($read, $write, $except, null) === false) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = @stream_socket_accept($server, 0);

            if ($client !== false) {
                $clients[get_resource_id($client)] = [$client, '', false];
            }

            continue;
        }

        $id = get_resource_id($stream);
        $chunk = fread($stream, 65_536);

        if ($chunk === false || $chunk === '') {
            fclose($stream);
            unset($clients[$id]);

            continue;
        }

        [, $buffer, $open] = $clients[$id] ?? [$stream, '', false];
        $buffer .= $chunk;

        if (! $open) {
            $end = strpos($buffer, "\r\n\r\n");

            if ($end === false) {
                $clients[$id] = [$stream, $buffer, false];

                continue;
            }

            preg_match('/^Sec-WebSocket-Key:\s*(\S+)/mi', substr($buffer, 0, $end), $matches);
            $accept = base64_encode(sha1(($matches[1] ?? '').'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($stream, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ".$accept."\r\n\r\n");
            [$buffer, $open] = [substr($buffer, $end + 4), true];
        }

        // Each whole frame of the client, which always has a mask.
        while (strlen($buffer) >= 2) {
            $opcode = ord($buffer[0]) & 0x0F;
            $length = ord($buffer[1]) & 0x7F;
            $offset = 2;

            if ($length === 126 && strlen($buffer) >= 4) {
                $length = (ord($buffer[2]) << 8) | ord($buffer[3]);
                $offset = 4;
            } elseif ($length === 127 && strlen($buffer) >= 10) {
                $length = array_sum(array_map(static fn (int $index): int => ord($buffer[$index]) << (8 * (9 - $index)), range(2, 9)));
                $offset = 10;
            }

            if (strlen($buffer) < $offset + 4 + $length) {
                break;
            }

            $mask = substr($buffer, $offset, 4);
            $payload = substr($buffer, $offset + 4, $length);
            $payload ^= str_repeat($mask, intdiv($length, 4) + 1);
            $payload = substr($payload, 0, $length);
            $buffer = substr($buffer, $offset + 4 + $length);

            match ($opcode) {
                1 => fwrite($stream, $frame(1, 'echo '.$payload)),
                2 => fwrite($stream, $frame(2, $payload)),
                8 => fwrite($stream, $frame(8, substr($payload, 0, 2))),
                9 => fwrite($stream, $frame(10, $payload)),
                default => null,
            };
        }

        $clients[$id] = [$stream, $buffer, $open];
    }
}
