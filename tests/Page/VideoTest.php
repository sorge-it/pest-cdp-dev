<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Playwright\Client;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Screencast;

const RED_PAGE = '<body style="background: #ff0000; margin: 0">';

const BLUE_PAGE = '<body style="background: #0000ff; margin: 0">';

/**
 * What Chrome shows of the video: its size, its seconds, whether its first and its last picture are
 * red, blue, green, white or gray, and the same for the last corner of the last one.
 *
 * @return array{int, int, float, string, string, string}
 */
function videoIn(string $file): array
{
    /** @var array{int, int, float, string, string, string} $video */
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
            // `seeked` can come before Chrome shows the picture. That of a time near the end is not one of the start.
            const show = async (time) => {
                video.currentTime = time;

                while (await new Promise((resolve) => { video.requestVideoFrameCallback((now, { mediaTime }) => resolve(mediaTime)); }) < time - 0.5) {}

                context.drawImage(video, 0, 0);
            };
            const colorAt = (x, y) => {
                const [red, green, blue] = context.getImageData(x, y, 1, 1).data;

                return Math.max(red, green, blue) - Math.min(red, green, blue) < 50 ? (green > 200 ? 'white' : 'gray') : green > 200 ? 'green' : red > blue ? 'red' : 'blue';
            };

            await show(0.01);
            const first = colorAt(20, 20);
            await show(video.duration - 0.05);

            return [video.videoWidth, video.videoHeight, video.duration, first, colorAt(20, 20), colorAt(video.videoWidth - 20, video.videoHeight - 20)];
        }
        JS, base64_encode((string) file_get_contents($file)));

    return $video;
}

/**
 * Waits until the running video of the page has a picture in the colour, however slow the machine is.
 *
 * @param  'red'|'blue'  $color
 */
function untilPicture(Page $page, string $color): void
{
    $screencast = $page->context()->events()->screencast($page);
    assert($screencast instanceof Screencast);
    $reader = opened(site().'/index.html')->page();
    $picture = '';
    $screencast->add('check', static function (array $params) use (&$picture): bool {
        $picture = traceText($params['data'] ?? null);

        return true;
    });
    $isShown = within(5, static function () use ($reader, $color, &$picture): bool {
        return $picture !== '' && $reader->evaluate(<<<'JS'
            async (data) => {
                const picture = await createImageBitmap(await (await fetch(`data:image/jpeg;base64,${data}`)).blob());
                const context = new OffscreenCanvas(picture.width, picture.height).getContext('2d');
                context.drawImage(picture, 0, 0);
                const [red, green, blue] = context.getImageData(20, 20, 1, 1).data;

                return green > 128 ? 'another' : blue > red ? 'blue' : 'red';
            }
            JS, $picture) === $color;
    });
    $screencast->remove('check');

    expect($isShown)->toBeTrue('The video has no '.$color.' picture.');
}

/**
 * The ids of the tabs that encode the videos.
 *
 * @return list<string>
 */
function encoders(): array
{
    return array_keys(targetUrls(), 'file:///', true);
}

function closeEncoders(): void
{
    foreach (encoders() as $target) {
        workerChrome()->send('Target.closeTarget', ['targetId' => $target]);
    }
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
    untilPicture($page, 'blue');
    ran($page, 'screencastStop');
    $small = guidIn(execute($page, 'screencastStart', ['record' => true, 'fps' => 50, 'size' => ['width' => 301, 'height' => 401]]), 'artifact');
    ran($page, 'screencastStop');
    [$width, $height, $seconds, $first, $last] = videoIn(traceText(called($video, 'pathAfterFinished')));

    expect($twice)->toContain('Screencast is already running')
        ->and([$width, $height, $first, $last])->toBe([800, 516, 'red', 'blue'])
        ->and($seconds)->toBeGreaterThan(1.4)->toBeLessThan(5)
        ->and(array_slice(videoIn(traceText(called($small, 'pathAfterFinished'))), 0, 2))->toBe([300, 400])
        ->and(failure(static fn (): mixed => execute($video, 'cancel')))->toContain('Assertion error');
});

it('records each page of a context into the directory of the option', function (): void {
    $directory = userDataDirectories().'/videos';
    $context = opened(site().'/index.html', ['recordVideo' => ['dir' => $directory, 'size' => ['width' => 640, 'height' => 480], 'showActions' => ['duration' => 1]]])->page()->context();
    [, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => BLUE_PAGE]);
    untilPicture($page, 'blue');
    ran($page, 'close');
    $file = $directory.'/'.$page->guid().'.webm';
    // The file of a closed page is there before the context closes.
    $isWritten = is_file($file);
    $context->close();

    expect($isWritten)->toBeTrue()
        ->and(entries($directory))->toHaveCount(2)
        ->and(array_slice(videoIn($file), 0, 2))->toBe([640, 480])
        ->and(videoIn($file)[4])->toBe('blue')
        ->and(within(5, static fn (): bool => encoders() === []))->toBeTrue();
});

it('gives the video of the option as a file that stays after the context', function (): void {
    $context = opened(site().'/index.html', ['recordVideo' => []])->page()->context();
    [$video, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    untilPicture($page, 'red');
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

    expect(thrownMessage($context->close(...)))->toContain('The video '.$directory.'/page@')->toContain('.webm could not be written.')
        ->and($context->isClosed())->toBeTrue();
})->with([
    'no directory' => [static function (string $directory): void {
        removeTree($directory);
    }],
    'no tab' => [static function (): void {
        closeEncoders();
    }],
]);

it('keeps the states of a page that changed while the test did something else', function (int $changes, string $end): void {
    $page = opened(site().'/index.html')->page();
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    $video = guidIn(execute($page, 'screencastStart', ['record' => true]), 'artifact');
    messagesFor($page, 300);
    $page->evaluate(sprintf('let count = 0; const timer = setInterval(() => { count += 1; document.body.style.background = count > %1$d ? "#0000ff" : count %% 2 ? "#00ff00" : "#ff0000"; if (count > %1$d) clearInterval(timer); }, 60)', $changes));
    usleep(2_500_000);
    ran($page, $end);
    [, , $seconds, $first, $last] = videoIn(traceText(called($video, 'pathAfterFinished')));

    expect([$first, $last])->toBe(['red', 'blue'])
        ->and($seconds)->toBeGreaterThan(2.5);
})->with([
    'fewer pictures than Chrome sends at once' => [2, 'screencastStop'],
    'more, until the end of the video' => [20, 'screencastStop'],
    'more, until the end of the page' => [20, 'close'],
]);

it('waits only a moment for a last picture that Chrome does not have', function (): void {
    $page = opened(site().'/index.html')->page();
    $screencast = $page->context()->events()->screencast($page);
    assert($screencast instanceof Screencast);
    $screencast->add('test', static fn (): bool => true);
    messagesFor($page, 300);

    for ($picture = 0; $picture < 5; $picture++) {
        $page->frames()->session($page->frames()->main()->id())?->emit('method:Page.screencastFrame', [['data' => '', 'sessionId' => 0]]);
    }

    $start = microtime(true);
    $screencast->settle(workerChrome()->connection());

    expect(microtime(true) - $start)->toBeGreaterThan(0.4)->toBeLessThan(3);
});

it('begins a video with its start, not with the last picture before it', function (): void {
    $context = opened(site().'/index.html', ['recordVideo' => []])->page()->context();
    [, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    messagesFor($page, 3_000);
    $video = guidIn(execute($page, 'screencastStart', ['record' => true]), 'artifact');
    messagesFor($page, 300);
    ran($page, 'screencastStop');
    [, , $seconds, $first] = videoIn(traceText(called($video, 'pathAfterFinished')));

    expect($first)->toBe('red')
        ->and($seconds)->toBeLessThan(3);
});

it('fills the video of the option while a trace runs', function (): void {
    $context = opened(site().'/index.html', ['viewport' => ['width' => 1_280, 'height' => 720], 'recordVideo' => ['size' => ['width' => 1_280, 'height' => 720]]])->page()->context();
    $context->tracing()->start('video');
    [$video, $page] = videoOf($context);
    execute(mainFrame($page), 'setContent', ['html' => RED_PAGE]);
    untilPicture($page, 'red');
    ran($page, 'close');
    [$width, $height, , , $last, $corner] = videoIn(traceText(called($video, 'pathAfterFinished')));

    expect([$width, $height, $last, $corner])->toBe([1_280, 720, 'red', 'red']);
});

it('leaves no tab and no client of a video that does not start', function (): void {
    $page = opened(site().'/index.html')->page();
    $start = static fn (): mixed => execute($page, 'screencastStart', ['record' => true]);

    expect([refused('Page.startScreencast', $start), refused('Page.startScreencast', $start)])->each->toContain('Refused')
        ->and(within(5, static fn (): bool => encoders() === []))->toBeTrue();
});

it('records again after a video that failed, whose artifact names the failure', function (): void {
    $page = opened(site().'/index.html')->page();
    $video = guidIn(execute($page, 'screencastStart', ['record' => true, 'sendFrames' => true]), 'artifact');
    closeEncoders();
    $stop = failure(static fn (): mixed => execute($page, 'screencastStop'));
    execute($page, 'screencastStart', ['record' => true]);
    $refused = refused('Runtime.evaluate', static fn (): mixed => execute($page, 'screencastStop'));
    $again = guidIn(execute($page, 'screencastStart', ['record' => true, 'sendFrames' => true]), 'artifact');
    ran($page, 'screencastStop');

    expect($stop)->toContain('could not be written.')
        ->and($refused)->toContain('Refused')
        ->and(traceText(data_get(execute($video, 'failure'), 'error')))->toContain('could not be written.')
        ->and(is_file(traceText(called($again, 'pathAfterFinished'))))->toBeTrue();
});

it('ends a video whose call the test leaves', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->evaluate(TICK);

    $video = guidIn(execute($page, 'screencastStart', ['record' => true, 'sendFrames' => true]), 'artifact');
    usleep(500_000);

    foreach (Client::instance()->execute($page->guid(), 'screencastStop') as $message) {
        if (($message['method'] ?? null) === 'screencastFrame') {
            break;
        }
    }

    unset($message);
    gc_collect_cycles();

    expect(data_get(execute($video, 'failure'), 'error'))->toBe('The test left the call that ends the video.')
        ->and(within(5, static fn (): bool => encoders() === []))->toBeTrue();
});

it('gives the video of a page although that of another one failed', function (): void {
    $context = opened(site().'/index.html', ['recordVideo' => []])->page()->context();
    $before = encoders();
    [$first, $failing] = videoOf($context);
    $encoders = array_diff(encoders(), $before);
    [$second, $page] = videoOf($context);
    array_map(static fn (string $target): array => workerChrome()->send('Target.closeTarget', ['targetId' => $target]), $encoders);
    $failing->evaluate('setTimeout(() => window.close(), 100)');
    $page->evaluate('setTimeout(() => window.close(), 100)');

    expect($encoders)->toHaveCount(1)
        ->and(videoIn(traceText(called($second, 'pathAfterFinished')))[2])->toBeGreaterThanOrEqual(1)
        ->and(data_get(execute($first, 'failure'), 'error'))->toContain('could not be written.');
});

it('closes each context after a video that failed', function (): void {
    $contexts = [
        opened(site().'/index.html', ['recordVideo' => []])->page()->context(),
        opened(site().'/index.html')->page()->context(),
    ];
    closeEncoders();

    expect(thrownMessage(Worker::reset(...)))->toContain('could not be written.')
        ->and(array_map(static fn (Context $context): bool => $context->isClosed(), $contexts))->toBe([true, true])
        ->and(Worker::reset())->toBeFalse();
});
