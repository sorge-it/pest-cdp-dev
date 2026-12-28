<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * @param  list<array<string, mixed>>  $patterns
 */
function interceptWebSockets(Page $page, array $patterns): void
{
    ran($page, 'setWebSocketInterceptionPatterns', ['patterns' => $patterns]);
}

it('lets a test take the place of the server of a WebSocket', function (): void {
    $page = opened(site().'/index.html')->page();
    interceptWebSockets($page, [['glob' => '**/chat']]);
    $route = '';
    $answer = static function (array $event) use (&$route): void {
        $route = $event['method'] === 'webSocketRoute' ? guidOf($event, 'webSocketRoute') : $route;

        match ($event['method']) {
            'webSocketRoute' => execute($route, 'ensureOpened'),
            'messageFromPage' => execute($route, 'sendToPage', ['message' => 'Hello page', 'isBase64' => false]),
            'closePage' => execute($route, 'closePage', ['code' => 3_001, 'reason' => 'Bye', 'wasClean' => true]),
            default => null,
        };
    };
    $messages = messagesOf($page, <<<'JS'
        new Promise((resolve) => {
            const socket = new WebSocket('ws://127.0.0.1:1/chat', ['first', 'second']);
            const log = [];
            socket.onopen = () => socket.send('Hello test');
            socket.onmessage = ({ data }) => { log.push(data); socket.close(3001, 'Bye'); };
            socket.onclose = ({ code, reason }) => resolve([...log, code, reason].join());
        })
        JS, $answer);

    expect(array_find(told($messages, '__create__'), static fn (mixed $params): bool => data_get($params, 'type') === 'WebSocketRoute'))
        ->toBe(['type' => 'WebSocketRoute', 'initializer' => ['url' => 'ws://127.0.0.1:1/chat', 'protocols' => ['first', 'second']], 'guid' => $route])
        ->and(told($messages, 'messageFromPage'))->toBe([['message' => 'Hello test', 'isBase64' => false]])
        ->and(told($messages, 'closePage'))->toBe([$end = ['code' => 3_001, 'reason' => 'Bye', 'wasClean' => true], $end])
        ->and(valueOf($messages))->toBe(['s' => 'Hello page,3001,Bye'])
        ->and(static fn (): mixed => execute($route, 'close'))->toThrow(NotImplementedException::class)
        ->and(static fn (): mixed => execute($route, 'sendToPage', ['message' => 'a']))->toThrow(ExpectationFailedException::class, 'isBase64: expected boolean, got undefined');
});

it('lets a test stand between a page and the server of a WebSocket', function (): void {
    fixtureServer('websocket.php', static function (string $address): void {
        $page = opened(site().'/index.html')->page();
        // The pattern of the page goes before that of its context, and leaves `/idle` alone.
        execute($page->context(), 'setWebSocketInterceptionPatterns', ['patterns' => [['glob' => '**/other']]]);
        interceptWebSockets($page, [['glob' => '**/other']]);
        interceptWebSockets($page, [['glob' => '**/echo*']]);
        $route = '';
        $between = static function (array $event) use (&$route): void {
            $route = $event['method'] === 'webSocketRoute' ? guidOf($event, 'webSocketRoute') : $route;
            /** @var array<string, mixed> $params */
            $params = $event['params'];

            match ($event['method']) {
                'webSocketRoute' => execute($route, 'connect'),
                'messageFromPage' => execute($route, 'sendToServer', $params),
                'messageFromServer' => execute($route, 'sendToPage', ($params['isBase64'] ?? null) === true ? $params : ['message' => 'changed', 'isBase64' => false]),
                'closePage' => execute($route, 'closeServer', $params),
                'closeServer' => execute($route, 'closePage', $params),
                default => null,
            };
        };
        $opened = messages(mainFrame($page), 'goto', ['url' => site().'/websocket.html?ws='.$address], $between);
        $used = messagesFor($page, 1_000, $between);

        expect($page->context()->guid())->not->toBe($opened[0]['guid'] ?? null)
            ->and(told([...$opened, ...$used], 'webSocketRoute'))->toHaveCount(1)
            ->and(told([...$opened, ...$used], 'messageFromServer'))->toBe([['message' => 'echo Hello', 'isBase64' => false], ['message' => 'AQIDBA==', 'isBase64' => true]])
            ->and($page->locator('#log')->textContent())->toContain('changed;')->toContain('4 bytes;')->toContain('idle open;');

        $closed = [...messages(mainFrame($page), 'click', ['selector' => '#close'], $between), ...messages(mainFrame($page), 'waitForSelector', ['selector' => 'text=closed', 'timeout' => 10_000], $between)];

        expect(told($closed, 'closePage'))->not->toBeEmpty()
            ->and(told($closed, 'closeServer'))->not->toBeEmpty()
            ->and($page->locator('#state')->textContent())->toBe('closed');
    });
});

it('ends the WebSockets of a document that goes, and leaves the next ones to the browser', function (): void {
    $page = opened(site().'/index.html')->page();
    interceptWebSockets($page, [[]]);
    $created = messagesOf($page, "(window.socket = new WebSocket('ws://127.0.0.1:1/chat')) && __pwWebSocketBinding('no JSON')");
    $left = messages(mainFrame($page), 'goto', ['url' => site().'/second.html']);
    $route = guidIn(told($created, 'webSocketRoute')[0] ?? null, 'webSocketRoute');
    $ends = array_values(array_filter($left, static fn (array $message): bool => ($message['guid'] ?? null) === $route));

    expect(array_column($ends, 'method'))->toContain('closePage', 'closeServer')
        ->and(execute($route, 'sendToPage', ['message' => 'late', 'isBase64' => false]))->toBe([]);

    interceptWebSockets($page, []);
    interceptWebSockets($page, []);
    $page->goto(site().'/index.html');

    expect(told(messagesOf($page, "new Promise((resolve) => { new WebSocket('ws://127.0.0.1:1/chat').onerror = () => resolve(1); })"), 'webSocketRoute'))->toBe([]);
});
