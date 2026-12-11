<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Plugin;

it('opens the page and gives its HTML with the doctype', function (): void {
    $page = visit(site().'/index.html');

    expect($page->content())->toStartWith('<!DOCTYPE html><html lang="en"><head>')
        ->toContain('<h1>Hello</h1>')
        ->and($page->url())->toBe(site().'/index.html');
});

it('collects cycles after a test with a page, and not after one without', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
    $runs = gc_status()['runs'];
    Plugin::afterEach();
    $afterPage = gc_status()['runs'] - $runs;
    // The second call is as after a test that opened no page.
    Plugin::afterEach();

    expect($afterPage)->toBe(1)
        ->and(gc_status()['runs'] - $runs)->toBe(1);
});

it('gives the same page through $this->visit()', function (): void {
    $page = $this->visit(site().'/index.html');

    expect($page->script('document.title'))->toBe('Fixture');
});

it('stays on the page through a chain', function (): void {
    $page = visit(site().'/index.html')->resize(390, 844)->waitForEvent('load');

    expect($page)->toBeInstanceOf(AwaitableWebpage::class)
        ->and($page->script('innerWidth'))->toBe(390);
});
