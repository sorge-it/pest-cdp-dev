<?php

declare(strict_types=1);

// A proxy of HTTP on the address of the first argument. It forwards nothing: it answers each
// request with a page that names the URL the browser asked for. With a second argument, such as
// `ada:secret`, it asks for these credentials first, as a proxy with Basic authentication does.
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static fn (): never => exit(0));

$server = stream_socket_server('tcp://'.($argv[1] ?? ''), $code, $message);

if ($server === false) {
    fwrite(STDERR, $message."\n");

    exit(1);
}

$credentials = $argv[2] ?? '';
/** @var array<int, array{resource, string}> $clients */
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
                $clients[get_resource_id($client)] = [$client, ''];
            }

            continue;
        }

        $id = get_resource_id($stream);
        $chunk = fread($stream, 8192);

        if ($chunk === false || $chunk === '') {
            fclose($stream);
            unset($clients[$id]);

            continue;
        }

        $request = $clients[$id][1].$chunk;
        $clients[$id][1] = $request;

        if (! str_contains($request, "\r\n\r\n")) {
            continue;
        }

        $lines = explode("\r\n", substr($request, 0, (int) strpos($request, "\r\n\r\n")));
        $target = explode(' ', $lines[0])[1] ?? '';
        $authorization = '';

        foreach ($lines as $line) {
            if (stripos($line, 'Proxy-Authorization:') === 0) {
                $authorization = trim(substr($line, strlen('Proxy-Authorization:')));
            }
        }

        if ($credentials !== '' && $authorization !== 'Basic '.base64_encode($credentials)) {
            $answer = "HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm=\"proxy\"\r\nContent-Type: text/plain\r\nContent-Length: 6\r\nConnection: close\r\n\r\nDenied";
        } else {
            $body = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Proxy</title></head><body><h1>Proxied</h1><p id="target">'.htmlspecialchars($target).'</p></body></html>';
            $answer = "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nCache-Control: no-store\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body;
        }

        fwrite($stream, $answer);
        fclose($stream);
        unset($clients[$id]);
    }
}
