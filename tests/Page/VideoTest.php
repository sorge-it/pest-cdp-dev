<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

const RED_PAGE = '<body style="background: #ff0000; margin: 0">';

const BLUE_PAGE = '<body style="background: #0000ff; margin: 0">';

/**
 * What Chrome shows of the video: its size, its seconds, and whether its first and its last picture
 * are red, blue or white.
 *
 * @return array{int, int, float, string, string}
 */
function videoIn(string $file): array
{
    /** @var array{int, int, float, string, string} $video */
    $video = opened(site().'/index.html')->page()->evaluate(<<<'JS'
        async (data) => {
            const video = document.createElement('video');
            video.muted = true;
            const bytes = Uint8Array.from(atob(data), (character) => character.charCodeAt(0));
            await new Promise((resolve, reject) => {
                video.onloadeddata = resolve;
                video.onerror = () => reject(new Error(video.error.message));
                video.src = URL.createObjectURL(new Blob([bytes], { type: 'video/webm' }));
            });
            const context = new OffscreenCanvas(video.videoWidth, video.videoHeight).getContext('2d');
            const colorAt = async (time) => {
                await new Promise((resolve) => { video.onseeked = resolve; video.currentTime = time; });
                context.drawImage(video, 0, 0);
                const [red, green, blue] = context.getImageData(20, 20, 1, 1).data;

                return green > 200 ? 'white' : red > blue ? 'red' : 'blue';
            };

            return [video.videoWidth, video.videoHeight, video.duration, await colorAt(0.01), await colorAt(video.duration - 0.05)];
        }
        JS, base64_encode((string) file_get_contents($file)));

    return $video;
}

/**
 * The guid of the video of the option `recordVideo`, and its page.
 *
 * @return array{string, Page}
 */
function videoOf(Context $context): array
{
    $page = array_find(told(messages($context, 'newPage'), '__create__'), static fn (mixed $params): bool => data_get($params, 'type') === 'Page');
    $pages = $context->pages();

    return [guidIn(data_get($page, 'initializer'), 'video'), $pages[count($pages) - 1]];
}

it('records a page until the test stops it', function (): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    $video = guidIn(execute($page, 'screencastStart', ['record' => true]), 'artifact');
    messagesFor($page, 500);
    $twice = failure(static fn (): mixed => execute($page, 'screencastStart', ['sendFrames' => true]));
    execute(mainFrame($page), 'setContent', ['html' => BLUE_PAGE]);
    messagesFor($page, 500);
    ran($page, 'screencastStop');
    $small = guidIn(execute($page, 'screencastStart', ['record' => true, 'fps' => 50, 'size' => ['width' => 301, 'height' => 401]]), 'artifact');
    ran($page, 'screencastStop');
    [$width, $height, $seconds, $first, $last] = videoIn(traceText(called($video, 'pathAfterFinished')));

    expect($twice)->toContain('Screencast is already running')
        ->and([$width, $height, $first, $last])->toBe([800, 450, 'red', 'blue'])
        ->and($seconds)->toBeGreaterThan(1.4)->toBeLessThan(5)
        ->and(array_slice(videoIn(traceText(called($small, 'pathAfterFinished'))), 0, 2))->toBe([300, 400])
        ->and(failure(static fn (): mixed => execute($video, 'cancel')))->toContain('Assertion error');
});

it('records each page of a context into the directory of the option', function (): void {
    $directory = userDataDirectories().'/videos';
    $context = opened(site().'/index.html', ['recordVideo' => ['dir' => $directory, 'size' => ['width' => 640, 'height' => 480], 'showActions' => ['duration' => 1]]])->page()->context();
    [, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => BLUE_PAGE]);
    messagesFor($page, 300);
    ran($page, 'close');
    $file = $directory.'/page@'.$page->frames()->main()->id().'.webm';
    // The file of a closed page is there before the context closes.
    $isWritten = is_file($file);
    $context->close();

    expect($isWritten)->toBeTrue()
        ->and(entries($directory))->toHaveCount(2)
        ->and(array_slice(videoIn($file), 0, 2))->toBe([640, 480])
        ->and(videoIn($file)[4])->toBe('blue')
        ->and(array_filter(targetUrls(), static fn (string $url): bool => $url === 'file:///'))->toBe([]);
});

it('gives the video of the option as a file that stays after the context', function (): void {
    $context = opened(site().'/index.html', ['recordVideo' => []])->page()->context();
    [$video, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    Playwright::setTimeout(200);
    $running = failure(static fn (): mixed => execute($video, 'pathAfterFinished'));
    Playwright::setTimeout(5_000);
    ran($context->guid(), 'close');
    $saved = userDataDirectories().'/saved.webm';
    ran($video, 'saveAs', ['path' => $saved]);
    ran($video, 'delete');

    expect($running)->toContain('The end of the file did not happen within 200 ms')
        ->and(videoIn($saved)[4])->toBe('red')
        ->and(failure(static fn (): mixed => execute($video, 'failure')))->toBe('Target page, context or browser has been closed');
});

it('ends the video of a page that closes itself', function (): void {
    $context = opened(site().'/index.html', ['recordVideo' => []])->page()->context();
    [$video, $page] = videoOf($context);
    $page->evaluate('setTimeout(() => window.close(), 100)');

    expect(videoIn(traceText(called($video, 'pathAfterFinished')))[2])->toBeGreaterThanOrEqual(1);
});

it('names a video that it cannot write', function (Closure $break): void {
    $directory = userDataDirectories().'/videos';
    $context = opened(site().'/index.html', ['recordVideo' => ['dir' => $directory]])->page()->context();
    videoOf($context);
    $break($directory);

    expect(failure($context->close(...)))->toContain('The video '.$directory.'/page@')->toContain('.webm could not be written.')
        ->and($context->isClosed())->toBeTrue();
})->with([
    'no directory' => [static function (string $directory): void {
        removeTree($directory);
    }],
    'no tab' => [static function (): void {
        foreach (array_keys(targetUrls(), 'file:///', true) as $target) {
            workerChrome()->send('Target.closeTarget', ['targetId' => $target]);
        }
    }],
]);
