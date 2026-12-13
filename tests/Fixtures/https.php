<?php

declare(strict_types=1);

// A server of HTTPS on the address of the first argument, with a certificate that it signs itself,
// so no browser trusts it. It answers each request with one small page.
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$csr = $key === false ? false : openssl_csr_new(['commonName' => '127.0.0.1'], $key);
$certificate = $csr === false || $csr === true ? false : openssl_csr_sign($csr, null, $key, 1);

if ($certificate === false || ! openssl_x509_export($certificate, $pem) || ! openssl_pkey_export($key, $privateKey) || ! is_string($pem) || ! is_string($privateKey)) {
    fwrite(STDERR, "No certificate.\n");

    exit(1);
}

$file = tempnam(sys_get_temp_dir(), 'https-');
file_put_contents($file, $pem.$privateKey);
register_shutdown_function(static fn (): bool => unlink($file));
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static fn (): never => exit(0));

$context = stream_context_create(['ssl' => ['local_cert' => $file, 'verify_peer' => false]]);
$server = stream_socket_server('tcp://'.($argv[1] ?? ''), $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, $message."\n");

    exit(1);
}

$body = "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>Secure</title></head><body><h1>Over HTTPS</h1></body></html>\n";

for (; ;) {
    $client = @stream_socket_accept($server, -1);

    if ($client === false) {
        continue;
    }

    // A connection that the browser opens ahead and never uses holds no other.
    stream_set_timeout($client, 2);

    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
        while (($line = fgets($client)) !== false && trim($line) !== '') {
            // The headers of the request; the page is the same for each.
        }

        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
    }

    fclose($client);
}
