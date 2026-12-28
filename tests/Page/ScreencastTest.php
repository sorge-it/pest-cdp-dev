<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Playwright\Overlay;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Screencast;

/**
 * Whether the page shows the red overlay of a test.
 */
function isRedShown(Page $page): bool
{
    $image = imagecreatefromstring((string) base64_decode($page->picture(false), true));
    assert($image instanceof GdImage);

    return pixel($image, 100, 100) === '#ff0000';
}

/**
 * Answers each picture, and keeps its parameters.
 *
 * @param  ArrayObject<int, mixed>  $pictures
 * @return Closure(array<string, mixed>): void
 */
function takePictures(Page $page, ArrayObject $pictures): Closure
{
    return static function (array $event) use ($page, $pictures): void {
        if ($event['method'] === 'screencastFrame') {
            $pictures[] = $event['params'];
            ran($page, 'screencastFrameAck', ['frameId' => data_get($event, 'params.frameId')]);
        }
    };
}

/** Changes the page all the time. */
const TICK = 'setInterval(() => { document.body.style.background = `rgb(${Math.random() * 255}, 0, 0)`; }, 30)';

it('gives the pictures of a page to the test until it stops them', function (): void {
    $page = opened(site().'/index.html', ['viewport' => ['width' => 400, 'height' => 300]])->page();
    $page->evaluate(TICK);
    /** @var ArrayObject<int, mixed> $pictures */
    $pictures = new ArrayObject;
    $take = takePictures($page, $pictures);
    // As Playwright: this starts nothing.
    ran($page, 'screencastStart');
    ran($page, 'screencastStart', ['size' => ['width' => 201, 'height' => 151], 'quality' => 50, 'fps' => 60, 'sendFrames' => true]);
    $twice = failure(static fn (): mixed => execute($page, 'screencastStart', ['sendFrames' => true]));
    messagesFor($page, 600, $take);
    $data = data_get($pictures, '0.data');
    assert(is_string($data));
    $size = getimagesizefromstring((string) base64_decode($data, true));
    // Without an answer, Chrome sends no more than it lets fly.
    $unanswered = told(messagesFor($page, 1_500), 'screencastFrame');
    ran($page, 'screencastStop');
    ran($page, 'screencastStop');
    ran($page, 'screencastFrameAck', ['frameId' => 1]);

    expect($twice)->toContain('Screencast is already running')
        ->and(count($pictures))->toBeGreaterThan(3)
        ->and(data_get($pictures, '0'))->toMatchArray(['frameId' => 1, 'viewportWidth' => 400, 'viewportHeight' => 300])
        ->and(data_get($pictures, '0.timestamp'))->toBeGreaterThan(1e12)
        ->and(is_array($size) ? [$size[0], $size[1], $size['mime']] : null)->toBe([200, 150, 'image/jpeg'])
        ->and(count($unanswered))->toBeLessThan(20)
        ->and(told(messagesFor($page, 300), 'screencastFrame'))->toBe([]);
});

it('shares the pictures of a page between a trace and the test', function (): void {
    $page = opened(site().'/index.html')->page();
    $screencast = $page->context()->events()->screencast($page);
    assert($screencast instanceof Screencast);
    /** @var ArrayObject<int, mixed> $traced */
    $traced = new ArrayObject;
    /** @var ArrayObject<int, mixed> $pictures */
    $pictures = new ArrayObject;
    $trace = static function (array $params) use ($traced): void {
        $traced[] = $params['sessionId'] ?? null;
    };
    $page->evaluate(TICK);
    $screencast->startTrace($trace);
    messagesFor($page, 300);
    $page->evaluate('Array.from({ length: 1000 }, (_, id) => clearInterval(id)).length');
    messagesFor($page, 300);
    $before = count($traced);
    // The page does not change any more: each gets the last picture.
    $first = messages($page, 'screencastStart', ['sendFrames' => true], takePictures($page, $pictures));
    $screencast->stopTrace();
    $screencast->startTrace($trace);

    expect($before)->toBeGreaterThan(1)
        ->and(told($first, 'screencastFrame'))->toHaveCount(1)
        ->and(count($traced))->toBe($before + 1);

    $screencast->stopTrace();
    ran($page, 'screencastStop');
});

it('leaves out a picture that comes after a newer one', function (): void {
    $page = opened(site().'/index.html')->page();
    $screencast = $page->context()->events()->screencast($page);
    assert($screencast instanceof Screencast);
    /** @var ArrayObject<int, mixed> $pictures */
    $pictures = new ArrayObject;
    $screencast->add('check', static function (array $params) use ($pictures): bool {
        $pictures[] = $params['data'] ?? null;

        return true;
    });
    $before = count($pictures);

    foreach (['first' => 1, 'second' => 3, 'late' => 2, 'third' => 3] as $data => $second) {
        $page->frames()->session($page->frames()->main()->id())?->emit('method:Page.screencastFrame', [['data' => $data, 'metadata' => ['timestamp' => 4_000_000_000 + $second], 'sessionId' => 0]]);
    }

    $screencast->remove('check');

    expect(array_slice($pictures->getArrayCopy(), $before))->toBe(['first', 'second', 'third']);
});

it('shows the HTML of the test over a page, also after a navigation', function (): void {
    $page = opened(site().'/index.html')->page();
    $html = '<b style="position: absolute; inset: 0; background: rgb(255, 0, 0)" onclick="window.ran = true">Hello</b><script>window.ran = true</script>';
    ran($page, 'screencastSetOverlayVisible', ['visible' => false]);
    $id = data_get(execute($page, 'screencastShowOverlay', ['html' => $html]), 'id');
    $shown = [isRedShown($page)];
    ran($page, 'screencastSetOverlayVisible', ['visible' => false]);
    $shown[] = isRedShown($page);
    ran($page, 'screencastSetOverlayVisible', ['visible' => true]);
    $page->goto(site().'/second.html');
    $restored = within(5, static fn (): bool => isRedShown($page));
    ran($page, 'screencastRemoveOverlay', ['id' => $id]);
    $shown[] = isRedShown($page);
    $start = hrtime(true);
    $brief = execute($page, 'screencastShowOverlay', ['html' => $html, 'duration' => 300]);
    $milliseconds = (hrtime(true) - $start) / 1e6;

    expect($id)->toBeString()
        ->and($shown)->toBe([true, false, false])
        ->and($restored)->toBeTrue()
        ->and($brief)->not->toBe(['id' => $id])
        ->and($milliseconds)->toBeGreaterThan(300)
        ->and(isRedShown($page))->toBeFalse()
        ->and($page->evaluate('window.ran ?? null'))->toBeNull();
});

it('shows a chapter for its time', function (): void {
    $page = opened(site().'/index.html')->page();
    $start = hrtime(true);
    $calls = sentDuring(['Runtime.evaluate'], static function () use ($page): void {
        ran($page, 'screencastChapter', ['title' => 'One <b>', 'description' => 'More', 'duration' => 200]);
        ran($page, 'screencastChapter', ['title' => 'Two', 'duration' => 100]);
    });
    $expressions = implode("\n", array_filter(array_map(static fn (mixed $call): mixed => data_get($call, '1.expression'), $calls), is_string(...)));

    expect((hrtime(true) - $start) / 1e6)->toBeGreaterThan(900)
        ->and($expressions)->toContain('One &lt;b&gt;')->toContain('<div id=\"description\">More<')->toContain('Two')->toContain('fadeOut');
});

it('shows each action with its title, its point and its element', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent('<button onclick="document.title = \'clicked\'">Go</button><input id="i"><input id="c" type="checkbox">');

    $main = mainFrame($page);
    $overlays = [];
    $annotated = static function (Closure $call) use (&$overlays): array {
        $overlays = [];

        foreach (sentDuring(['Runtime.evaluate'], $call) as $sent) {
            $expression = data_get($sent, '1.expression');

            if (is_string($expression) && preg_match('/\("annotate", (\{.*\})\)$/s', $expression, $match) === 1) {
                $overlays[] = json_decode($match[1], true);
            }
        }

        return $overlays;
    };
    $before = $annotated(static fn (): mixed => execute($main, 'click', ['selector' => 'button']));
    ran($page, 'screencastShowActions', ['duration' => 100, 'fontSize' => 20, 'position' => 'bottom', 'style' => ['highlight' => 'border: 1px solid red', 'title' => 'color: red']]);
    $start = hrtime(true);
    $click = $annotated(static fn (): mixed => execute($main, 'click', ['selector' => 'button']));
    $milliseconds = (hrtime(true) - $start) / 1e6;
    $fill = $annotated(static fn (): mixed => execute($main, 'fill', ['selector' => '#i', 'value' => "a\nb"]));
    $input = elementIn($main, '#i');
    $type = $annotated(static fn (): mixed => execute($input, 'type', ['text' => 'c']));
    ran($page, 'screencastShowActions', ['duration' => 0, 'cursor' => 'none']);
    $move = $annotated(static fn (): mixed => execute($page, 'mouseMove', ['x' => 5, 'y' => 6]));
    ran($page, 'screencastHideActions');

    expect($before)->toBe([])
        ->and($click)->toHaveCount(1)
        ->and($milliseconds)->toBeGreaterThan(100)
        ->and($click[0])->toMatchArray(['title' => "Click locator('button')", 'duration' => 100, 'position' => 'bottom', 'cursor' => 'pointer', 'lastPoint' => null])
        ->and(data_get($click, '0.style'))->toBe(['point' => null, 'highlight' => 'border: 1px solid red', 'title' => 'font-size: 20px; color: red'])
        ->and(data_get($click, '0.box.width'))->toBeGreaterThan(10)
        ->and(data_get($click, '0.point.x'))->toBeGreaterThan(5)
        ->and(data_get($fill, '0.title'))->toBe('Fill "a\nb" locator(\'#i\')')
        ->and(data_get($fill, '0.box.width'))->toBeGreaterThan(10)
        ->and(data_get($type, '*.title'))->toBe(['Type'])
        ->and(data_get($move, '0'))->toMatchArray(['title' => 'Mouse move', 'cursor' => 'none', 'position' => 'top-right', 'point' => ['x' => 5, 'y' => 6]])
        ->and($annotated(static fn (): mixed => execute($main, 'click', ['selector' => 'button'])))->toBe([]);
});

it('keeps the cursor of the last action in the next document, until the actions hide', function (): void {
    $page = opened(site().'/index.html')->page();
    ran($page, 'screencastShowActions', ['duration' => 50]);
    ran($page, 'mouseMove', ['x' => 50, 'y' => 60]);
    $restored = sentDuring(['Runtime.evaluate'], static function () use ($page): void {
        $page->goto(site().'/second.html');
        messagesFor($page, 200);
    });
    $hide = static fn (): array => sentDuring(['Runtime.evaluate'], static function () use ($page): void {
        ran($page, 'screencastHideActions');
    });

    expect(json_encode($restored))->toContain('restoreCursor')
        ->and(json_encode($hide()))->toContain('(\\"hideCursor\\")')
        ->and($hide())->toBe([]);
});

it('goes on without the overlay of a page that refuses it', function (): void {
    $page = opened(site().'/index.html')->page();
    $page->setContent('<meta http-equiv="Content-Security-Policy" content="require-trusted-types-for \'script\'"><button onclick="document.title = \'clicked\'">Go</button>');

    $id = data_get(execute($page, 'screencastShowOverlay', ['html' => '<b>Hello</b>']), 'id');
    $overlay = $page->context()->events()->overlay($page);
    assert($overlay instanceof Overlay);

    expect($id)->toBeString()
        ->and(execute($page, 'screencastRemoveOverlay', ['id' => $id]))->toBe([])
        ->and($overlay->isShowingActions())->toBeFalse();
});
