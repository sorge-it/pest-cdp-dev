<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Memory;
use SorgeIt\PestPluginBrowserCdp\Cdp\Pipe;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * A reader in place of the browser: it takes 4 KB, then sleeps for the given milliseconds, until
 * the pipe closes; it writes the bytes it read to stderr. A stopped Chrome is not a steady reader:
 * under load it may get no time to read at all.
 *
 * @return array{resource, Pipe, resource} the process, the pipe to it, and its stderr
 */
function slowReader(int $pause): array
{
    $code = sprintf('$n = 0; while (($c = fread(STDIN, 4096)) !== false && $c !== "") { $n += strlen($c); usleep(%d); } fwrite(STDERR, (string) $n);', $pause * 1_000);
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    assert(is_resource($process) && is_resource($pipes[2]));

    return [$process, new Pipe($pipes[0], $pipes[1]), $pipes[2]];
}

/**
 * A pipe as the one to the browser, over two socket pairs in place of the browser.
 *
 * @return array{Pipe, resource, resource} the pipe, the end the browser reads, and the end it writes
 */
function socketPipe(): array
{
    [$ours, $browserReads] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: [null, null];
    [$browserWrites, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: [null, null];
    assert(is_resource($ours) && is_resource($browserReads) && is_resource($browserWrites) && is_resource($theirs));

    return [new Pipe($ours, $theirs), $browserReads, $browserWrites];
}

it('drops a message over the limit as it arrives, and fails the call it answers', function (): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    Limits::setMessage(1 << 20);
    $bytes = '{"method":"Runtime.consoleAPICalled","params":{"v":"'.str_repeat('x', 3 << 20)."\"}}\0"
        .'{"id":7,"result":{"v":"'.str_repeat('y', 3 << 20)."\"}}\0"
        ."{\"method\":\"Page.loadEventFired\",\"params\":{}}\0";
    stream_set_blocking($browserWrites, false);
    $messages = [];
    $before = memory_get_usage();
    memory_reset_peak_usage();

    try {
        for ($offset = 0; $offset < strlen($bytes);) {
            $offset += (int) fwrite($browserWrites, substr($bytes, $offset, 1 << 16));
            array_push($messages, ...$pipe->receiveData());
        }

        array_push($messages, ...$pipe->receiveData());

        expect($messages)->toHaveCount(2)
            ->and(json_decode($messages[0], true))->toMatchArray(['id' => 7])
            ->and($messages[0])->toContain('larger than 1048576 bytes')
            ->and($messages[1])->toContain('Page.loadEventFired')
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 << 20);
    } finally {
        Limits::setMessage(16 << 20);
        $pipe->disconnect();
        fclose($browserReads);
        fclose($browserWrites);
    }
});

it('keeps what the answer of a paused request or a request for credentials over the limit needs, so the request goes on', function (): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    Limits::setMessage(1 << 20);
    $paused = static fn (string $id, string $session): string => '{"method":"Fetch.requestPaused","params":{"requestId":"'.$id.'","request":{"postData":"'.str_repeat('x', 2 << 20).'"}}'.$session."}\0";
    $realm = 'the \\"shop\\" '.str_repeat('r', 1000);
    $asked = static fn (string $id, string $realm): string => '{"method":"Fetch.authRequired","params":{"requestId":"'.$id.'","request":{"postData":"'.str_repeat('x', 2 << 20).'"},"authChallenge":{"source":"Server","origin":"http://127.0.0.1:8000","scheme":"basic","realm":"'.$realm.'"}},"sessionId":"PAGE"}'."\0";
    // A realm longer than the end kept leaves the challenge out, so no credentials answer it.
    $bytes = $paused('job-1.0', ',"sessionId":"PAGE"').$paused('job-2.0', '').$asked('job-3.0', $realm).$asked('job-4.0', str_repeat('r', 5000));
    stream_set_blocking($browserWrites, false);
    $messages = [];

    try {
        for ($offset = 0; $offset < strlen($bytes);) {
            $offset += (int) fwrite($browserWrites, substr($bytes, $offset, 1 << 16));
            array_push($messages, ...$pipe->receiveData());
        }

        array_push($messages, ...$pipe->receiveData());

        expect(array_map(static fn (string $message): mixed => json_decode($message, true), $messages))->toBe([
            ['method' => 'Fetch.requestPaused', 'params' => ['requestId' => 'job-1.0'], 'sessionId' => 'PAGE'],
            ['method' => 'Fetch.requestPaused', 'params' => ['requestId' => 'job-2.0']],
            ['method' => 'Fetch.authRequired', 'params' => [
                'requestId' => 'job-3.0',
                'request' => ['url' => 'http://127.0.0.1:8000'],
                'authChallenge' => ['source' => 'Server', 'origin' => 'http://127.0.0.1:8000', 'scheme' => 'basic', 'realm' => 'the "shop" '.str_repeat('r', 1000)],
            ], 'sessionId' => 'PAGE'],
            ['method' => 'Fetch.authRequired', 'params' => ['requestId' => 'job-4.0', 'request' => ['url' => ''], 'authChallenge' => []], 'sessionId' => 'PAGE'],
        ]);
    } finally {
        Limits::setMessage(16 << 20);
        $pipe->disconnect();
        fclose($browserReads);
        fclose($browserWrites);
    }
});

it('drops a message one byte over the limit that ends in the same read, and keeps one at the limit', function (): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    // The smallest limit there is.
    Limits::setMessage(1 << 20);
    $message = static fn (int $id, int $length): string => '{"id":'.$id.',"result":{"v":"'.str_repeat('x', $length - strlen('{"id":'.$id.',"result":{"v":""}}')).'"}}';

    $bytes = $message(7, 1 << 20)."\0".$message(8, (1 << 20) + 1)."\0";
    stream_set_blocking($browserWrites, false);
    $messages = [];

    try {
        // Each message ends within one read of the pipe.
        for ($offset = 0; $offset < strlen($bytes);) {
            $offset += (int) fwrite($browserWrites, substr($bytes, $offset, 1 << 16));
            array_push($messages, ...$pipe->receiveData());
        }

        array_push($messages, ...$pipe->receiveData());

        expect($messages)->toHaveCount(2)
            ->and(strlen($messages[0]))->toBe(1 << 20)
            ->and(json_decode($messages[1], true))->toMatchArray(['id' => 8])
            ->and($messages[1])->toContain('larger than 1048576 bytes');
    } finally {
        Limits::setMessage(16 << 20);
        $pipe->disconnect();
        fclose($browserReads);
        fclose($browserWrites);
    }
});

it('fails a call whose answer would not fit in the memory left, under a memory_limit in kilobytes', function (): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    // 800 KB with 100 000 objects take about 60 MB to read; 32 MB are left.
    $bytes = '{"id":9,"result":{"rows":['.rtrim(str_repeat('{"a":1},', 100_000), ',')."]}}\0";
    $limit = ini_get('memory_limit');
    $kilobytes = (memory_get_usage() >> 10) + (32 << 10);
    ini_set('memory_limit', $kilobytes.'K');
    stream_set_blocking($browserWrites, false);
    $messages = [];

    try {
        for ($offset = 0; $offset < strlen($bytes);) {
            $offset += (int) fwrite($browserWrites, substr($bytes, $offset, 1 << 16));
            array_push($messages, ...$pipe->receiveData());
        }

        array_push($messages, ...$pipe->receiveData());
    } finally {
        ini_set('memory_limit', $limit);
        $pipe->disconnect();
        fclose($browserReads);
        fclose($browserWrites);
    }

    expect($messages)->toHaveCount(1)
        ->and(json_decode($messages[0], true))->toMatchArray(['id' => 9])
        ->and($messages[0])->toContain('more than the memory_limit of '.($kilobytes >> 10).' MB leaves.');
});

it('weighs a string in the JSON at twice its bytes, as reading it costs', function (): void {
    $json = '{"id":9,"result":{"text":"'.str_repeat('x', 8 << 20).'"}}';
    $limit = ini_get('memory_limit');
    // 12 MB left: more than the 8 MB of the string, less than the 16 MB that reading it takes.
    ini_set('memory_limit', (string) (memory_get_usage() + (12 << 20)));

    try {
        $why = Memory::unfit($json);
    } finally {
        ini_set('memory_limit', (string) $limit);
    }

    expect($why)->toStartWith('would take about 16 MB of memory to read');
});

it('keeps a large answer without a memory_limit, and under one in gigabytes', function (string $memoryLimit): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    // Over the 64 KB below which no answer is weighed.
    $bytes = '{"id":9,"result":{"text":"'.str_repeat('x', 1 << 20)."\"}}\0";
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', $memoryLimit);
    stream_set_blocking($browserWrites, false);
    $messages = [];

    try {
        for ($offset = 0; $offset < strlen($bytes);) {
            $offset += (int) fwrite($browserWrites, substr($bytes, $offset, 1 << 16));
            array_push($messages, ...$pipe->receiveData());
        }

        array_push($messages, ...$pipe->receiveData());
    } finally {
        ini_set('memory_limit', (string) $limit);
        $pipe->disconnect();
        fclose($browserReads);
        fclose($browserWrites);
    }

    expect($messages)->toHaveCount(1)
        ->and(strlen($messages[0]))->toBe(strlen($bytes) - 1);
})->with(['no memory_limit' => ['-1'], 'a memory_limit in gigabytes' => ['1G']]);

it('gives up a write at once when the reader has ended, and closes the pipe', function (): void {
    [$pipe, $browserReads, $browserWrites] = socketPipe();
    fclose($browserReads);
    $start = hrtime(true);

    // A failed write that goes unnoticed waits for the reader until the timeout of 2 s.
    expect(Playwright::usingTimeout(2_000, static fn (): bool => $pipe->sendData('{"id":1}')))->toBeFalse()
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(1_000)
        ->and($pipe->isConnected())->toBeFalse();

    fclose($browserWrites);
});

it('is connected from the start, as the browser opened the pipe', function (): void {
    [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: [null, null];
    assert(is_resource($ours) && is_resource($theirs));
    $pipe = new Pipe($ours, $theirs);

    expect($pipe->connect())->toBeTrue();

    $pipe->disconnect();

    expect($pipe->connect())->toBeFalse();
});

it('writes for as long as the reader takes the message, not within one timeout', function (): void {
    // 256 KB at 4 KB per 30 ms take about 2 s; each pause is a sixteenth of the 500 ms.
    [$process, $pipe, $count] = slowReader(30);
    $start = hrtime(true);

    expect(Playwright::usingTimeout(500, static fn (): bool => $pipe->sendData(str_repeat('x', 256 << 10))))->toBeTrue()
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThan(800);

    $pipe->disconnect();
    stream_set_blocking($count, true);

    // The message and its NUL byte.
    expect(stream_get_contents($count))->toBe((string) ((256 << 10) + 1));
    fclose($count);
    proc_close($process);
});

it('writes a message whole for a call with a short timeout, so the call does not end the browser', function (): void {
    [$process, $pipe, $count] = slowReader(30);

    expect(Playwright::usingTimeout(1, static fn (): bool => $pipe->sendData(str_repeat('x', 128 << 10))))->toBeTrue()
        ->and($pipe->isConnected())->toBeTrue();

    $pipe->disconnect();
    fclose($count);
    proc_close($process);
});

it('gives up a write the reader does not take within the timeout, and closes the pipe', function (): void {
    [$process, $pipe, $count] = slowReader(3_000);
    $start = hrtime(true);

    expect(Playwright::usingTimeout(500, static fn (): bool => $pipe->sendData(str_repeat('x', 1 << 20))))->toBeFalse()
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(2_000)
        ->and($pipe->isConnected())->toBeFalse();

    fclose($count);
    proc_terminate($process);
    proc_close($process);
});
