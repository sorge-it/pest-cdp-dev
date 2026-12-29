<?php

declare(strict_types=1);

/**
 * The methods of each class of the protocol of Playwright, without those of `EventTarget`.
 *
 * @return array<string, list<string>>
 */
function protocolMethods(): array
{
    /** @var array<string, list<string>> $methods */
    $methods = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/protocol-methods.json'), true, flags: JSON_THROW_ON_ERROR);

    return $methods;
}

it('names each method of the protocol in the README', function (): void {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/README.md');
    $start = (int) strpos($text, "\n#### Methods of `Playwright\Client`\n");
    preg_match_all('/^- `(Page|Frame|ElementHandle|BrowserContext)`, with .*?:\s(.*?)\.\s/ms', substr($text, $start), $lists, PREG_SET_ORDER);
    $named = [];

    foreach ($lists as [, $class, $list]) {
        preg_match_all('/`(\w+)`/', $list, $methods);
        $named[$class] = $methods[1];
    }

    expect($start)->toBeGreaterThan(0)
        ->and($named)->toBe(protocolMethods())
        ->and(array_map(count(...), $named))->toBe(['Page' => 59, 'Frame' => 52, 'ElementHandle' => 42, 'BrowserContext' => 38]);
});

it('runs each method of the protocol', function (string $class, string $calls, string $shared): void {
    $source = '';

    foreach ([$calls, $shared] as $file) {
        $source .= file_get_contents(sprintf('%s/src/Playwright/%s.php', dirname(__DIR__, 2), $file));
    }

    // Each method is an arm of the `match` that runs it.
    expect(array_filter(protocolMethods()[$class], static fn (string $method): bool => preg_match(sprintf("/^ +(?:'\w+', )*'%s'(?:, '\w+')* => /m", $method), $source) !== 1))->toBe([]);
})->with([
    'Page' => ['Page', 'PageCalls', 'EventCalls'],
    'Frame' => ['Frame', 'FrameCalls', 'ElementCalls'],
    'ElementHandle' => ['ElementHandle', 'HandleCalls', 'ElementCalls'],
    'BrowserContext' => ['BrowserContext', 'ContextCalls', 'EventCalls'],
]);
