<?php

declare(strict_types=1);

/**
 * What a `fetch()` of the page gives: `loaded`, or the message of its failure.
 */
const FETCH = "fetch('/second.html').then(() => 'loaded', (error) => error.message)";

it('takes the page offline and online again, also with the option offline of visit(), and names a navigation that fails offline', function (): void {
    $page = visit(site().'/index.html');
    $page->script("window.events = []; addEventListener('offline', () => events.push('offline')); addEventListener('online', () => events.push('online'))");

    // A second call with the same state changes nothing, as in Playwright.
    $page->offline()->offline();
    $offline = $page->script('Promise.all([navigator.onLine, '.FETCH.'])');
    // A later page of the context starts without the network as well.
    $later = $page->page()->context()->newPage()->evaluate('navigator.onLine');
    $page->online();
    // A navigation that fails leaves the error page of Chrome, so it gets a page of its own.
    $cut = visit(site().'/index.html')->offline();
    $navigation = withoutPicture(failure(fn (): mixed => $cut->navigate(site().'/second.html')));

    expect($offline)->toBe([false, 'Failed to fetch'])
        ->and($later)->toBeFalse()
        ->and($navigation)->toStartWith('net::ERR_INTERNET_DISCONNECTED at '.site().'/second.html')
        ->and($page->script('Promise.all([navigator.onLine, '.FETCH.', events])'))->toBe([true, 'loaded', ['offline', 'online']])
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['offline' => true])->url()))->toBe('net::ERR_INTERNET_DISCONNECTED at '.site().'/index.html')
        ->and(failure(fn (): mixed => visit(site().'/index.html', ['offline' => 'yes'])->url()))->toBe('offline: expected boolean, got string');

    $online = visit(site().'/index.html', ['offline' => false]);

    expect($online->script('Promise.all([navigator.onLine, '.FETCH.'])'))->toBe([true, 'loaded']);
});
