<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use Fiber;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use WeakReference;

/**
 * What the test shows over the page in a screencast: its own HTML, and each action that runs, as
 * `Overlay` and `Screencast` of Playwright 1.65.1.
 *
 * @internal
 *
 * @phpstan-type Actions array{duration: ?float, position: ?string, fontSize: ?int, cursor: ?string, style: array{point: ?string, highlight: ?string, title: ?string}|null}
 * @phpstan-type Point array{x: float, y: float}
 */
final class Overlay
{
    /** The milliseconds in which a chapter comes and goes. */
    private const int FADE = 300;

    private const string CHAPTER = <<<'CSS'
        @keyframes pw-chapter-fade-in { from { opacity: 0; } to { opacity: 1; } }
        @keyframes pw-chapter-fade-out { from { opacity: 1; } to { opacity: 0; } }
        div#background { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px); animation: pw-chapter-fade-in 300ms ease-out forwards; }
        div#background.fade-out { animation: pw-chapter-fade-out 300ms ease-in forwards; }
        div#content { background: rgba(0, 0, 0, 0.7); border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 16px; padding: 40px 56px; max-width: 560px; box-shadow: 0 8px 32px rgba(0, 0, 0, 0.4); }
        div#title { color: white; font-family: system-ui, -apple-system, sans-serif; font-size: 28px; font-weight: 600; line-height: 1.3; text-align: center; letter-spacing: -0.01em; }
        div#description { color: rgba(255, 255, 255, 0.7); font-family: system-ui, -apple-system, sans-serif; font-size: 15px; line-height: 1.5; margin-top: 12px; text-align: center; }
        CSS;

    /** The titles of the actions that reach the page, with their parameter, as `protocolMetainfo.ts`. */
    private const array TITLES = [
        'check' => 'Check',
        'click' => 'Click',
        'dblclick' => 'Double click',
        'dragAndDrop' => 'Drag and drop',
        'drop' => 'Drop files or data onto an element',
        'fill' => 'Fill "{value}"',
        'hover' => 'Hover',
        'press' => 'Press "{key}"',
        'selectOption' => 'Select option',
        'setInputFiles' => 'Set input files',
        'tap' => 'Tap',
        'type' => 'Type "{text}"',
        'uncheck' => 'Uncheck',
        'keyboardDown' => 'Key down "{key}"',
        'keyboardUp' => 'Key up "{key}"',
        'keyboardInsertText' => 'Insert "{text}"',
        'keyboardType' => 'Type "{text}"',
        'keyboardPress' => 'Press "{key}"',
        'mouseMove' => 'Mouse move',
        'mouseDown' => 'Mouse down',
        'mouseUp' => 'Mouse up',
        'mouseClick' => 'Click',
        'mouseWheel' => 'Mouse wheel',
        'touchscreenTap' => 'Tap',
    ];

    private static int $last = 0;

    /** The function of `overlay.js`, read once for the process. */
    private static ?string $source = null;

    /**
     * The HTML of the test by its id.
     *
     * @var array<string, string>
     */
    private array $overlays = [];

    /** @var Actions|null how each action shows itself; null for not at all */
    private ?array $actions = null;

    /** @var Point|null where the cursor of the last action is */
    private ?array $cursor = null;

    /**
     * The class, the method and the parameters of the action that runs, and its fiber, which this
     * does not keep: a call that the test leaves ends at once.
     *
     * @var array{string, string, array<string, mixed>, WeakReference<object>|null}|null
     */
    private ?array $running = null;

    public function __construct(private readonly Page $page) {}

    /**
     * Shows the HTML, for the milliseconds or else until `remove()`.
     *
     * @return string its id
     */
    public function show(string $html, float $duration = 0.0): string
    {
        $id = 'overlay@'.++self::$last;
        $this->overlays[$id] = $html;
        $this->run('add', $id, $html);

        if ($duration > 0) {
            $this->page->wait($duration / 1_000);
            $this->remove($id);
        }

        return $id;
    }

    public function remove(string $id): void
    {
        unset($this->overlays[$id]);
        $this->run('remove', $id);
    }

    /** Shows the title over the whole page for the milliseconds. */
    public function showChapter(string $title, string $description, float $duration): void
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE);
        $id = $this->show(sprintf(
            '<style>%s</style><div id="background"><div id="content"><div id="title">%s</div>%s</div></div>',
            self::CHAPTER,
            $escape($title),
            $description === '' ? '' : sprintf('<div id="description">%s</div>', $escape($description)),
        ));
        $this->page->wait($duration / 1_000);
        $this->run('fadeOut', $id);
        $this->page->wait(self::FADE / 1_000);
        $this->remove($id);
    }

    /** Hides the HTML of the test, or shows it again. */
    public function setVisible(bool $visible): void
    {
        if ($this->overlays !== []) {
            $this->run('setVisible', $visible);
        }
    }

    /** @param  Actions  $options */
    public function showActions(array $options): void
    {
        $this->actions = $options;

        if ($options['cursor'] === 'none') {
            $this->hideCursor();
        }
    }

    public function hideActions(): void
    {
        $this->actions = null;
        $this->hideCursor();
    }

    public function isShowingActions(): bool
    {
        return $this->actions !== null;
    }

    /**
     * Runs the call as the action that `annotate()` names. A call inside it is a part of it.
     *
     * @template T
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(): T  $call
     * @return T
     */
    public function during(string $class, string $method, array $params, Closure $call): mixed
    {
        $outer = $this->running;

        if ($this->actions === null || ($outer !== null && $outer[3]?->get() === Fiber::getCurrent())) {
            return $call();
        }

        $fiber = Fiber::getCurrent();
        $this->running = [$class, $method, $params, $fiber instanceof Fiber ? WeakReference::create($fiber) : null];
        unset($fiber);

        try {
            return $call();
        } finally {
            $this->running = $outer;
        }
    }

    /**
     * The action reaches the page now: shows its title and its point for a while, as
     * `onBeforeInputAction()` of `Screencast`.
     *
     * @param  string|null  $method  null for each one of the class
     * @param  Point|null  $point
     * @param  (Closure(): (array{x: float, y: float, width: float, height: float}|null))|null  $box  gives the box of the element
     */
    public function annotate(string $class, ?string $method, ?array $point, ?Closure $box): void
    {
        [$runningClass, $name, $params] = $this->running ?? ['', '', []];

        if ($this->actions === null || $class !== $runningClass || ! in_array($method, [null, $name], true) || ! isset(self::TITLES[$name])) {
            return;
        }

        $duration = $this->actions['duration'] ?? 500.0;
        $style = $this->actions['style'] ?? ['point' => null, 'highlight' => null, 'title' => null];
        $size = $this->actions['fontSize'];
        $lastPoint = $this->cursor;

        if ($point !== null && $this->actions['cursor'] !== 'none') {
            $this->cursor = $point;
        }

        $this->run('annotate', [
            'title' => $this->title($class, $name, $params),
            'duration' => $duration,
            'position' => $this->actions['position'] ?? 'top-right',
            'cursor' => $this->actions['cursor'] ?? 'pointer',
            'style' => [...$style, 'title' => ($size === null ? '' : sprintf('font-size: %dpx; ', $size)).$style['title']],
            'point' => $point,
            'box' => ($style['highlight'] ?? '') !== '' && $box instanceof Closure ? $this->attempt($box) : null,
            'lastPoint' => $lastPoint,
        ]);
        $this->page->wait($duration / 1_000);
    }

    /** The page has a new document, which gets the HTML and the cursor again. Nothing waits for it. */
    public function restore(): void
    {
        $calls = array_map(static fn (string $id, string $html): array => ['add', $id, $html], array_keys($this->overlays), $this->overlays);

        if ($this->cursor !== null) {
            $calls[] = ['restoreCursor', $this->cursor];
        }

        if ($calls === []) {
            return;
        }

        $this->page->ask('Page.createIsolatedWorld', ['frameId' => $this->page->frames()->main()->id(), 'worldName' => Frame::ISOLATED_WORLD], function (?array $answer) use ($calls): void {
            foreach ($answer === null ? [] : $calls as $call) {
                $this->page->notify('Runtime.evaluate', [
                    'expression' => sprintf('(%s)(...%s)', $this->source(), json_encode($call, JSON_THROW_ON_ERROR)),
                    'contextId' => $answer['executionContextId'] ?? null,
                ]);
            }
        });
    }

    private function source(): string
    {
        return self::$source ??= rtrim((string) file_get_contents(__DIR__.'/overlay.js'));
    }

    private function hideCursor(): void
    {
        if ($this->cursor !== null) {
            $this->cursor = null;
            $this->run('hideCursor');
        }
    }

    /**
     * As `renderFullTitleForCall()`, but with the selector as the test gave it.
     *
     * @param  array<string, mixed>  $params
     */
    private function title(string $class, string $method, array $params): string
    {
        $title = (string) preg_replace_callback('/\{(\w+)}/', static function (array $match) use ($params): string {
            $value = $params[$match[1]] ?? null;

            return is_string($value) ? str_replace("\n", '\n', $value) : $match[0];
        }, $class === 'ElementHandle' && $method === 'type' ? 'Type' : self::TITLES[$method]);
        $selector = $class === 'Frame' ? $params['selector'] ?? null : null;

        return is_string($selector) ? sprintf("%s locator('%s')", $title, addcslashes($selector, "'\\")) : $title;
    }

    private function run(string $operation, mixed ...$values): void
    {
        $this->attempt(fn (): mixed => $this->page->frames()->main()->call($this->source(), [$operation, ...array_values($values)]));
    }

    /**
     * As Playwright: a failure does not count, such as that of a page that goes meanwhile.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T|null
     */
    private function attempt(Closure $call): mixed
    {
        try {
            return $call();
        } catch (BrowserException|GoneException) {
            return null;
        }
    }
}
