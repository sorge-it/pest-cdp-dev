<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Events;

/**
 * What the messages tell of each WebSocket, by its URL: the names of its events with their parameters.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return array<string, list<array{mixed, mixed}>>
 */
function webSocketEvents(array $messages): array
{
    $told = [];

    foreach (told($messages, '__create__') as $created) {
        if (data_get($created, 'type') === 'WebSocket') {
            $guid = data_get($created, 'guid');
            $told[traceText(data_get($created, 'initializer.url'))] = array_values(array_map(
                static fn (array $message): array => [$message['method'] ?? null, $message['params'] ?? null],
                array_filter($messages, static fn (array $message): bool => ($message['guid'] ?? null) === $guid),
            ));
        }
    }

    return $told;
}

it('tells the WebSockets of a page with their frames and their end', function (): void {
    fixtureServer('websocket.php', static function (string $address): void {
        $page = opened(site().'/index.html')->page();
        $opened = [];
        $isTold = static function () use (&$opened): bool {
            return count(webSocketEvents($opened)) === 2 && count(told($opened, 'frameReceived')) === 2;
        };

        // On a slow machine, Chrome can leave out `Network.webSocketCreated` while a document loads.
        for ($visit = 0; $visit < 5 && ! $isTold(); $visit++) {
            $opened = messages(mainFrame($page), 'goto', ['url' => site().'/websocket.html?ws='.$address]);

            for ($wait = 0; $wait < 30 && ! $isTold(); $wait++) {
                $opened = [...$opened, ...messagesFor($page, 100)];
            }
        }

        $closed = messagesUntil($page, 'close', messages(mainFrame($page), 'click', ['selector' => '#close']));
        $guids = array_map(static fn (mixed $params): string => guidIn($params, 'webSocket'), told($opened, 'webSocket'));

        expect(webSocketEvents($opened))->toEqualCanonicalizing([
            'ws://'.$address.'/echo?probe=1' => [
                ['frameSent', ['opcode' => 1, 'data' => 'Hello']],
                ['frameSent', ['opcode' => 2, 'data' => 'AQIDBA==']],
                ['frameReceived', ['opcode' => 1, 'data' => 'echo Hello']],
                ['frameReceived', ['opcode' => 2, 'data' => 'AQIDBA==']],
            ],
            'ws://'.$address.'/idle' => [],
        ])->and($guids)->toHaveCount(2)
            ->and($guids)->toContain(array_find($closed, static fn (array $message): bool => ($message['method'] ?? null) === 'close')['guid'] ?? null)
            ->and(static fn (): mixed => execute($guids[0], 'close'))->toThrow(NotImplementedException::class, '`WebSocket.close` of `Playwright\Client::execute()`');
    });
});

it('tells a WebSocket that the server refuses', function (): void {
    $page = opened(site().'/index.html')->page();
    $url = str_replace('http://', 'ws://', site()).'/missing.php';

    expect(webSocketEvents(messagesUntil($page, 'close', messagesOf($page, sprintf("new WebSocket('%s'); 1", $url)))))->toBe([
        $url => [['socketError', ['error' => 'Error during WebSocket handshake: Unexpected response code: 404']], ['close', []]],
    ]);
});

it('takes what Chrome tells of a WebSocket in a rare order', function (): void {
    $page = opened(site().'/index.html')->page();
    expect(messagesFor($page, 1))->not->toBeEmpty();
    $session = $page->frames()->session($page->frames()->main()->id());
    assert($session instanceof Session);
    $tell = static function (string $method, string $id, array $params = []) use ($session): void {
        $session->emit('method:Network.webSocket'.$method, [['requestId' => $id, ...$params]]);
    };
    $messages = iterator_to_array(Events::read(static function () use ($tell): array {
        $tell('Created', 'twice', ['url' => 'ws://example.com/a#b']);
        $tell('WillSendHandshakeRequest', 'twice');
        $tell('WillSendHandshakeRequest', 'twice');
        $tell('HandshakeResponseReceived', 'twice', ['response' => ['status' => 101, 'statusText' => 'Switching Protocols']]);
        $tell('HandshakeResponseReceived', 'twice', ['response' => ['status' => 404, 'statusText' => 'Not Found']]);
        $tell('FrameSent', 'twice', ['response' => ['opcode' => 1, 'payloadData' => '']]);
        $tell('Closed', 'twice');
        // One that opened before the first call of the test.
        $tell('FrameSent', 'unknown', ['response' => ['opcode' => 1, 'payloadData' => 'a']]);
        $tell('Closed', 'unknown');

        return [];
    }), false);

    expect(webSocketEvents($messages))->toBe(['ws://example.com/a' => [['socketError', ['error' => 'Not Found: 404']], ['close', []]]])
        ->and(told($messages, 'webSocket'))->toHaveCount(1);
});
