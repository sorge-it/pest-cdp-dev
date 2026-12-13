<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The message that Pest gives when the list is not empty.
 *
 * @param  array<array-key, mixed>  $found
 */
function notEmpty(array $found, string $message): string
{
    return failure(fn (): mixed => expect($found)->toBeEmpty($message));
}

it('asserts no console logs, and names each log of the tab, also of a document before a navigation', function (): void {
    // First: the flags of `framesPage()` start the browser again, which closes each page before.
    $frames = framesPage();
    visit(site().'/second.html')->assertNoConsoleLogs();
    $page = opened(site().'/smoke.html')->refresh()->navigate(site().'/second.html')->assertSee('The second page');
    Playwright::setTimeout(500);
    $logs = [['message' => 'logged by the page'], ['message' => 'logged 2 times']];
    $inFrame = '';

    // A log of an `iframe` counts in the callback of `withinFrame()`, not on the tab, as in 5.3.0.
    $frames->withinFrame('#same', function (AwaitableWebpage $frame) use (&$inFrame): void {
        $frame->assertNoConsoleLogs()->script("console.log('logged by the frame')");
        $inFrame = withoutPicture(failure(fn (): mixed => $frame->assertNoConsoleLogs()));
    });
    $frames->assertNoConsoleLogs();

    // The logs of the document before the reload and of the one after it, both before the navigation.
    expect(withoutPicture(failure(fn (): mixed => $page->assertNoConsoleLogs())))
        ->toBe(notEmpty([...$logs, ...$logs], sprintf('Expected no console logs on the page initially with the url [%s/smoke.html], but found 4: logged by the page, logged 2 times, logged by the page, logged 2 times', site())))
        ->and($inFrame)
        ->toBe(notEmpty([['message' => 'logged by the frame']], sprintf('Expected no console logs on the page initially with the url [%s/frames.html], but found 1: logged by the frame', site())));
});

it('asserts no smoke, first no console logs, then no JavaScript errors, also on each page of a list', function (): void {
    visit([site().'/index.html', site().'/second.html'])->assertNoSmoke();
    $smoke = opened(site().'/smoke.html');
    $error = opened(site().'/error.html');
    $list = visit([site().'/second.html', site().'/error.html']);
    $logList = visit([site().'/log.html', site().'/second.html']);

    foreach ([...$list, ...$logList] as $page) {
        $page->url();
    }

    Playwright::setTimeout(500);
    $errors = [['message' => 'Uncaught Error: broken by the page']];

    // The page with a log and an error fails on the log; the page with an error alone on the error.
    expect(withoutPicture(failure(fn (): mixed => $smoke->assertNoSmoke())))
        ->toBe(notEmpty([['message' => 'logged by the page'], ['message' => 'logged 2 times']], sprintf('Expected no console logs on the page initially with the url [%s/smoke.html], but found 2: logged by the page, logged 2 times', site())))
        ->and(withoutPicture(failure(fn (): mixed => $error->assertNoSmoke())))
        ->toBe(notEmpty($errors, sprintf('Expected no JavaScript errors on the page initially with the url [%s/error.html], but found 1: Uncaught Error: broken by the page', site())))
        // The first page of the list passes, the second fails.
        ->and(withoutPicture(failure(fn (): mixed => $list->assertNoSmoke())))
        ->toBe(notEmpty($errors, sprintf('Expected no JavaScript errors on the page initially with the url [%s/error.html], but found 1: Uncaught Error: broken by the page', site())))
        // The first page of the list fails on its log.
        ->and(withoutPicture(failure(fn (): mixed => $logList->assertNoSmoke())))
        ->toBe(notEmpty([['message' => 'logged without an error']], sprintf('Expected no console logs on the page initially with the url [%s/log.html], but found 1: logged without an error', site())));
});

it('asserts no broken or missing images, and names the source of each broken one', function (): void {
    // The page has a valid image, an image without a file, an image whose answer is not an image
    // and comes 200 ms after the commit, an `img` without `src`, and a lazy image without a file
    // far below the viewport, which does not load.
    $timeout = Playwright::timeout();
    $sources = [site().'/missing.png', site().'/hang.php?ms=200', ''];
    $message = notEmpty($sources, sprintf('Expected no broken images on the page initially with the url [%s/images.html], but found 3: %s', site(), implode(', ', $sources)));

    // Not repeated: only the wait for `load` of each method finds the late image broken.
    $missing = opened(site().'/images.html', ['waitUntil' => 'commit']);
    Playwright::setTimeout(1_000);
    $missingFirst = withoutPicture(failure(fn (): mixed => $missing->assertNoMissingImages()));
    Playwright::setTimeout($timeout);
    $page = opened(site().'/images.html', ['waitUntil' => 'commit']);
    Playwright::setTimeout(1_000);

    expect(withoutPicture(failure(fn (): mixed => $page->assertNoBrokenImages())))->toBe($message)
        ->and(withoutPicture(failure(fn (): mixed => $page->assertNoMissingImages())))->toBe($message)
        ->and($missingFirst)->toBe($message);

    // As in 5.3.0, the call is repeated: images that a script replaces later pass, and the lazy
    // image, which is still loading, does not count.
    Playwright::setTimeout(3_000);
    $page->script(<<<'JS'
        setTimeout(() => {
            for (const image of document.querySelectorAll('#missing, #late, #empty')) {
                image.src = document.getElementById('valid').src;
            }
        }, 300);
        JS);

    $page->assertNoBrokenImages()->assertNoMissingImages();

    // In view, the lazy image loads, and is broken.
    $page->script(<<<'JS'
        new Promise((resolve) => {
            const image = document.getElementById('lazy');
            image.scrollIntoView();

            if (image.complete) {
                resolve();
            } else {
                image.addEventListener('load', resolve, {once: true});
                image.addEventListener('error', resolve, {once: true});
            }
        })
        JS);
    Playwright::setTimeout(1_000);

    expect(withoutPicture(failure(fn (): mixed => $page->assertNoBrokenImages())))
        ->toBe(notEmpty([site().'/lazy.png'], sprintf('Expected no broken images on the page initially with the url [%s/images.html], but found 1: %s/lazy.png', site(), site())));
});
