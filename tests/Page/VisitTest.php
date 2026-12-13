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

it('visits a list of URLs and sends each call to each page, and names a call that reads from several pages', function (): void {
    $pages = visit([site().'/index.html', site().'/second.html']);
    $pages->on()->mobile()->withLocale('de-DE');
    $pages->resize(400, 700);
    [$first, $second] = $pages;
    $read = "[screen.width, 'ontouchstart' in window, navigator.language, performance.timeOrigin]";
    [$firstWidth, $firstTouch, $firstLocale, $firstOrigin] = (array) $first->script($read);
    [$secondWidth, $secondTouch, $secondLocale, $secondOrigin] = (array) $second->script($read);
    // Each page has a context of its own: the second does not see the cookie of the first.
    $first->script("document.cookie = 'only=first'");
    /** @var list<string> $none */
    $none = [];

    expect([$firstWidth, $secondWidth, $firstTouch, $secondTouch, $firstLocale, $secondLocale])->toBe([400, 400, true, true, 'de-DE', 'de-DE'])
        ->and($first->page()->context())->not->toBe($second->page()->context())
        ->and([$first->script('document.cookie'), $second->script('document.cookie')])->toBe(['only=first', ''])
        // In the order of the list: the first page opened first.
        ->and(is_numeric($firstOrigin) && is_numeric($secondOrigin) && $firstOrigin < $secondOrigin)->toBeTrue()
        ->and([$first->url(), $second->url()])->toBe([site().'/index.html', site().'/second.html'])
        ->and(visit($none)->assertSee('Hello'))->toHaveCount(0)
        ->and(failure(fn (): mixed => visit([site().'/index.html', site().'/second.html'])->url()))
        ->toBe('Attempted to fetch page information in multiple pages. Array destructuring is required to access the page information. Example: [$page1, $page2] = visit(...);')
        // PHP turns a number into a string here, as in 5.3.0, but not null.
        // @phpstan-ignore argument.type, argument.templateType
        ->and(fn (): mixed => visit([site().'/index.html', null]))->toThrow(TypeError::class);
});

it('gives each page of the list by its key, in a loop and by its count, and names a key that does not exist', function (): void {
    $pages = visit([site().'/index.html', site().'/second.html']);
    $titles = [];

    foreach ($pages as $key => $page) {
        $titles[$key] = $page->script('document.title');
    }

    $pages[] = visit(site().'/index.html');
    $pages[7] = visit(site().'/second.html');
    unset($pages[0]);

    expect($titles)->toBe(['Fixture', 'Second'])
        ->and(count($pages))->toBe(3)
        ->and(isset($pages[1], $pages[2], $pages[7]))->toBeTrue()
        ->and(isset($pages[0]))->toBeFalse()
        ->and($pages[7]->script('document.title'))->toBe('Second')
        ->and(fn (): mixed => $pages[0])->toThrow(OutOfBoundsException::class, 'Offset 0 does not exist.');
});
