<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * Downloads the path by a click on a link, and gives the messages up to the event.
 *
 * @return list<array<string, mixed>>
 */
function downloaded(Page $page, string $path = '/download.php'): array
{
    $page->evaluate("(path) => { const link = document.createElement('a'); link.id = 'download'; link.href = path; link.textContent = 'Download'; document.querySelector('#download')?.remove(); document.body.prepend(link); }", $path);

    return messagesUntil($page, 'download', messages(mainFrame($page), 'click', ['selector' => '#download']));
}

/**
 * The guid of the file that the page downloads.
 */
function artifactOf(Page $page, string $path = '/download.php'): string
{
    return toldGuid(downloaded($page, $path), 'download', 'artifact');
}

it('gives a download with its file', function (): void {
    $page = opened(site().'/index.html')->page();
    $messages = downloaded($page);
    $artifact = toldGuid($messages, 'download', 'artifact');
    $path = traceText(called($artifact, 'pathAfterFinished'));
    $saved = userDataDirectories().'/deep/saved.txt';
    ran($artifact, 'saveAs', ['path' => $saved]);
    $stream = guidIn(execute($artifact, 'saveAsStream'), 'stream');
    $read = [data_get(execute($stream, 'read', ['size' => 3]), 'binary'), data_get(execute($stream, 'read'), 'binary'), data_get(execute($stream, 'read'), 'binary')];
    ran($stream, 'close');
    ran($stream, 'close');

    expect(told($messages, 'download'))->toBe([['url' => site().'/download.php', 'suggestedFilename' => 'cv.txt', 'artifact' => ['guid' => $artifact]]])
        ->and(array_find(told($messages, '__create__'), static fn (mixed $params): bool => data_get($params, 'guid') === $artifact))->toBe(['type' => 'Artifact', 'initializer' => ['absolutePath' => $path], 'guid' => $artifact])
        ->and((string) file_get_contents($path))->toBe('Ada Lovelace')
        ->and((string) file_get_contents($saved))->toBe('Ada Lovelace')
        ->and($read)->toBe([base64_encode('Ada'), base64_encode(' Lovelace'), ''])
        ->and(execute($stream, 'read'))->toBe(['binary' => ''])
        ->and(execute($artifact, 'failure'))->toBe([])
        // As Playwright: what is complete stays so.
        ->and(execute($artifact, 'cancel'))->toBe([])
        ->and(execute($artifact, 'failure'))->toBe([])
        ->and(static fn (): mixed => execute($artifact, 'contents'))->toThrow(NotImplementedException::class, '`Artifact.contents` of `Playwright\Client::execute()`')
        ->and(static fn (): mixed => execute($stream, 'write'))->toThrow(NotImplementedException::class, '`Stream.write` of `Playwright\Client::execute()`');

    ran($artifact, 'delete');

    expect($path)->not->toBeFile()
        ->and(failure(static fn (): mixed => execute($artifact, 'failure')))->toBe('Target page, context or browser has been closed');
});

it('names a file that it cannot read or write', function (): void {
    $page = opened(site().'/index.html')->page();
    $artifact = artifactOf($page);
    $path = traceText(called($artifact, 'pathAfterFinished'));
    $taken = failure(static fn (): mixed => execute($artifact, 'saveAs', ['path' => dirname($path)]));
    unlink($path);

    expect($taken)->toBe('The file '.$path.' could not be saved as '.dirname($path).'.')
        ->and(failure(static fn (): mixed => execute($artifact, 'stream')))->toBe('The file '.$path.' could not be read.')
        ->and(execute($artifact, 'delete'))->toBe([]);
});

it('waits for the end of a download, which the test can cancel', function (): void {
    $page = opened(site().'/index.html')->page();
    $artifact = artifactOf($page, '/download.php?ms=4000');
    Playwright::setTimeout(200);
    $timedOut = failure(static fn (): mixed => execute($artifact, 'pathAfterFinished'));
    Playwright::setTimeout(5_000);
    ran($artifact, 'cancel');

    expect($timedOut)->toContain('The end of the file did not happen within 200 ms')
        ->and(execute($artifact, 'failure'))->toBe(['error' => 'canceled'])
        ->and(failure(static fn (): mixed => execute($artifact, 'pathAfterFinished')))->toBe('canceled');
});

it('names the option that denies a download', function (): void {
    $artifact = artifactOf(opened(site().'/index.html', ['acceptDownloads' => 'deny'])->page());
    $message = 'Pass { acceptDownloads: true } when you are creating your browser context.';

    expect(failure(static fn (): mixed => execute($artifact, 'pathAfterFinished')))->toBe($message)
        ->and(execute($artifact, 'failure'))->toBe(['error' => $message])
        ->and(execute($artifact, 'delete'))->toBe([]);
});

it('gives the download of a window to the page that opened it', function (): void {
    $page = opened(site().'/index.html')->page();
    $messages = messagesUntil($page, 'download', messagesOf($page, "window.open('/download.php'); 1"));

    expect(valueOf([array_find($messages, static fn (array $message): bool => isset($message['result'])) ?? []]))->toBe(['n' => 1])
        ->and(array_find($messages, static fn (array $message): bool => ($message['method'] ?? null) === 'download')['guid'] ?? null)->toBe('page@'.$page->frames()->main()->id())
        ->and(called(toldGuid($messages, 'download', 'artifact'), 'pathAfterFinished'))->toBeString();
});

it('ends the downloads of a context with it, but a stream goes on', function (): void {
    $page = opened(site().'/index.html')->page();
    $connection = workerChrome()->connection();
    $done = artifactOf($page);
    $stream = guidIn(execute($done, 'stream'), 'stream');
    $running = artifactOf($page, '/download.php?ms=4000');
    // Neither belongs to a page of the test.
    $connection->emit('method:Browser.downloadWillBegin', [['frameId' => 'unknown', 'guid' => 'unknown', 'url' => 'https://example.com', 'suggestedFilename' => 'a']]);
    $connection->emit('method:Browser.downloadProgress', [['guid' => 'unknown', 'state' => 'completed']]);
    ran($page->context()->guid(), 'close');

    expect(data_get(execute($stream, 'read'), 'binary'))->toBe(base64_encode('Ada Lovelace'))
        ->and(failure(static fn (): mixed => execute($done, 'failure')))->toBe('Target page, context or browser has been closed')
        ->and(failure(static fn (): mixed => execute($running, 'failure')))->toBe('Target page, context or browser has been closed');
});
