<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\TargetDestroyed;
use HeadlessChromium\Frame as CdpFrame;
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use stdClass;
use Throwable;

/**
 * A frame of a page, as the `Frame` of Playwright: its calls, its navigations and its isolated
 * world, the utility context of Playwright. The main frame has no id of its own here. A call or a
 * wait fails at once when the page is closed or crashed.
 *
 * @internal
 */
final class Frame
{
    /** The errors of the browser for a call whose document a navigation replaced. */
    public const string DOCUMENT_LEFT = '/Inspected target navigated or closed|Execution context was destroyed|Cannot find context with specified id|Could not find object with given id/';

    /** The error of Playwright for a value of the page that another world holds. */
    public const string OTHER_WORLD = 'JSHandles can be evaluated only in the context they were created!';

    /** The error of Playwright for an element of another document. */
    public const string OTHER_DOCUMENT = 'Unable to adopt element handle from a different document';

    /** The name of the world that `call()` runs in. */
    public const string ISOLATED_WORLD = '__pest_browser_cdp';

    /** The load states of Playwright and the lifecycle events of Chrome that mark them. */
    private const array LOAD_STATES = [
        'load' => 'load',
        'domcontentloaded' => 'DOMContentLoaded',
        'networkidle' => 'networkIdle',
        'networkidle0' => 'networkIdle',
    ];

    /** The group of the handles that a call keeps only until its end. */
    private const string HANDLES = '__pest_browser_cdp_handles';

    /** As `setContent()` of Playwright. */
    private const string SET_CONTENT = <<<'JS'
        (html) => {
            document.open();
            document.write(html);
            document.close();
        }
        JS;

    /**
     * As `describeIFrameStyle()` and `expectHitTarget()` of Playwright, on the `iframe` of a frame:
     * the point in the parent, scrolled into view, and what gets it instead. A transform gives the
     * size of the content box.
     */
    private const string OWNER_POINT = <<<'JS'
        function (x, y, action, scroll, guarded) {
            const style = getComputedStyle(this);
            const at = () => {
                const box = this.getBoundingClientRect();

                return {
                    x: x + box.left + parseInt(style.borderLeftWidth || '', 10) + parseInt(style.paddingLeft || '', 10),
                    y: y + box.top + parseInt(style.borderTopWidth || '', 10) + parseInt(style.paddingTop || '', 10),
                };
            };
            const centre = (offset, start, size) => (offset < start || offset > start + size ? offset - (start + size / 2) : 0);

            for (let box = this.parentElement; scroll && box !== null && box !== document.body && box !== document.documentElement; box = box.parentElement) {
                const boxStyle = getComputedStyle(box);

                if (/auto|scroll|overlay/.test(boxStyle.overflowX + boxStyle.overflowY)) {
                    const rect = box.getBoundingClientRect();
                    const { x: left, y: top } = at();
                    box.scrollBy({ left: centre(left, rect.left, box.clientWidth), top: centre(top, rect.top, box.clientHeight), behavior: 'instant' });
                }
            }

            if (scroll) {
                const { x: left, y: top } = at();
                window.scrollBy({ left: centre(left, 0, innerWidth), top: centre(top, 0, innerHeight), behavior: 'instant' });
            }

            // Chrome finds the process for an event in the last picture of the page, so the page can
            // get the events for an `iframe` that has just come into view. It must not see them.
            globalThis.__cdpGuard?.end();
            delete globalThis.__cdpGuard;

            if (guarded) {
                const types = action === 'hover'
                    ? ['mousemove']
                    : ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'click', 'auxclick', 'dblclick', 'contextmenu', 'touchstart', 'touchend', 'touchcancel'];
                const guard = { missed: false };
                const listener = (event) => {
                    if (event.isTrusted && event.composedPath()[0] === this) {
                        guard.missed = true;
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                };

                types.forEach((type) => window.addEventListener(type, listener, { capture: true, passive: false }));
                guard.end = () => types.forEach((type) => window.removeEventListener(type, listener, { capture: true }));
                globalThis.__cdpGuard = guard;
            }

            for (let element = this; element; element = element.parentElement ?? element.getRootNode().host) {
                if (getComputedStyle(element).transform !== 'none') {
                    return {
                        transformed: true,
                        width: this.clientWidth - parseInt(style.paddingLeft || '', 10) - parseInt(style.paddingRight || '', 10),
                        height: this.clientHeight - parseInt(style.paddingTop || '', 10) - parseInt(style.paddingBottom || '', 10),
                    };
                }
            }

            const point = at();
            let hit = document.elementFromPoint(point.x, point.y);

            while (hit !== null && hit.shadowRoot) {
                const inner = hit.shadowRoot.elementFromPoint(point.x, point.y);

                if (inner === null || inner === hit) {
                    break;
                }

                hit = inner;
            }

            if (hit === this) {
                return point;
            }

            const name = hit instanceof Element ? hit.outerHTML.slice(0, 200).split('>')[0] + '>' : 'nothing';

            return { ...point, blocked: `${name} receives the ${action} instead` };
        }
        JS;

    private bool $crashed = false;

    /** See `documents()`. */
    private int $documents = 0;

    /** See `steps()`. */
    private int $steps = 0;

    /**
     * The execution context of the isolated world in the current document; null until a call
     * needs it, and again after the document is gone.
     */
    private ?int $isolatedWorld = null;

    /**
     * The functions of `call()` that the isolated world holds, by their global name. A new world
     * holds none.
     *
     * @var array<string, true>
     */
    private array $defined = [];

    /**
     * The handles of the functions of `call()` where the page runs, by their name. A handle of a
     * document that is gone fails, and `call()` makes it again.
     *
     * @var array<string, string>
     */
    private array $handles = [];

    /**
     * Needs `Runtime.enable`, which chrome-php sends for the page and `FrameManager` for a frame of
     * another site.
     *
     * @param  string|null  $id  the id of a frame inside the page; null for the main frame
     * @param  self|null  $parent  the frame whose document holds the `iframe` of this one
     * @param  string  $url  the URL of the last navigation, which the messages name: of `goto()`,
     *                       or of the entry of the history that `back()` or `forward()` goes to
     */
    public function __construct(
        private readonly CdpPage $page,
        private readonly FrameManager $frames,
        private readonly ?string $id = null,
        private readonly ?self $parent = null,
        private string $url = 'about:blank',
    ) {
        if ($id === null) {
            $this->page->getSession()->on('method:Runtime.executionContextsCleared', function (): void {
                $this->isolatedWorld = null;
            });
        }
    }

    /**
     * Calls the function in the isolated world of each frame at once, within one timeout, as
     * Playwright evaluates in each frame in parallel. A frame that fails, or gives no answer in
     * time, fails only its own call; a new document in a frame gets the call once more.
     *
     * @param  list<self>  $frames
     * @param  list<mixed>  $arguments
     * @param  bool  $userGesture  false for a call that must not give the page user activation
     * @return list<mixed> the value of each frame, or its failure, in the order of the frames
     */
    public static function callEach(array $frames, string $function, array $arguments, bool $userGesture = true): array
    {
        $deadline = hrtime(true) + Defaults::callTimeout() * 1_000_000;
        $encoded = array_map(static fn (mixed $argument): string => json_encode($argument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $arguments);
        $expression = sprintf('(%s)(%s)', trim($function), implode(', ', $encoded));
        $results = [];
        $pending = $frames;

        for ($round = 0; $round < 2 && $pending !== []; $round++) {
            $worlds = self::settle($pending, $results, $deadline, static fn (self $frame): ?array => $frame->isolatedWorld === null
                ? ['Page.createIsolatedWorld', ['frameId' => $frame->id(), 'worldName' => self::ISOLATED_WORLD]]
                : null);

            foreach ($worlds as $index => $world) {
                $id = $world['executionContextId'] ?? null;
                [$pending[$index]->isolatedWorld, $pending[$index]->defined] = [is_int($id) ? $id : null, []];
            }

            $answers = self::settle($pending, $results, $deadline, static fn (self $frame): ?array => $frame->isolatedWorld === null ? null
                : ['Runtime.evaluate', ['expression' => $expression, 'contextId' => $frame->isolatedWorld, 'awaitPromise' => true, 'returnByValue' => true, 'userGesture' => $userGesture]]);
            $lost = [];

            foreach ($pending as $index => $frame) {
                $key = spl_object_id($frame);
                $failure = $results[$key] ?? null;

                // A new document came since the world was made: its world is gone.
                if ($failure instanceof BrowserException && str_contains($failure->getMessage(), 'Cannot find context with specified id')) {
                    $frame->isolatedWorld = null;
                    $lost[] = $frame;
                }

                if (! isset($answers[$index])) {
                    continue;
                }

                try {
                    $results[$key] = $frame->value($answers[$index]);
                } catch (BrowserException $browserException) {
                    $results[$key] = $browserException;
                }
            }

            $pending = $lost;
        }

        return array_map(static fn (self $frame): mixed => $results[spl_object_id($frame)] ?? null, $frames);
    }

    /** Whether the frame is the main one of its page or one of another site, each with a session. */
    public function ownsSession(): bool
    {
        return $this === $this->frames->main() || $this->frames->ownsSession($this->id());
    }

    public function id(): string
    {
        return $this->id ?? $this->main()->getFrameId();
    }

    public function url(): string
    {
        return $this->url;
    }

    public function name(): string
    {
        return $this->frames->name($this->id());
    }

    /** The frame whose document holds the `iframe` of this one; null for the main frame. */
    public function parent(): ?self
    {
        return $this->parent;
    }

    /** The number that a reference of an ARIA snapshot names the frame by; see `FrameManager::numbered()`. */
    public function number(): int
    {
        return $this->id === null ? 0 : $this->frames->number($this->id);
    }

    /**
     * Forgets the isolated world, or only the one of the id: its context is gone, or the frame runs
     * in another session, where the id may name another context.
     */
    public function forgetWorld(?int $context = null): void
    {
        if ($context === null || $context === $this->isolatedWorld) {
            $this->isolatedWorld = null;
        }
    }

    /** The name of the document whose objects the frame holds now; null for the first empty one of the tab. */
    public function document(): ?string
    {
        return $this->frames->document($this->id ?? '');
    }

    /** Fails as Playwright for an object of another document than the one that the frame holds now. */
    public function assertDocument(?string $document): void
    {
        if ($this->document() !== $document) {
            throw $this->left();
        }
    }

    /** The error of Playwright for an object that is gone with its document. */
    public function left(?BrowserException $browserException = null): BrowserException
    {
        return new BrowserException(sprintf('Execution context was destroyed, most likely because of a navigation. The page is at %s.', $this->url), previous: $browserException);
    }

    /** The page crashed: from now on each call and each wait fails at once. */
    public function markCrashed(): void
    {
        $this->crashed = true;
    }

    /**
     * Opens the URL and waits for `load` of the document the frame ends on, also after a redirect
     * by script. One timeout covers the navigation and the wait.
     *
     * @param  array<array-key, mixed>  $options  `waitUntil`, `referer` and `timeout` of Playwright; any other is dropped
     */
    public function goto(string $url, array $options = []): void
    {
        $options = ContextOptions::goto($options);
        $waitUntil = $options['waitUntil'] ?? 'load';

        // As in Playwright, a finite number is the timeout: 0 is none, one below 0 runs out at once.
        $option = $options['timeout'] ?? null;
        $timeout = match (true) {
            $option === null => Defaults::callTimeout(),
            ! is_int($option) && ! is_float($option) => throw new BrowserException(sprintf('timeout: expected a number of milliseconds, got %s.', get_debug_type($option))),
            // pest-plugin-browser cannot send NaN or an infinity: `json_encode()` fails on them.
            is_float($option) && ! is_finite($option) => throw new BrowserException(sprintf('timeout: expected a number of milliseconds, got %s.', is_nan($option) ? 'NAN' : ($option > 0 ? 'INF' : '-INF'))),
            $option < 0 => throw TimeoutException::waiting('The navigation', $url, (int) floor(max($option, PHP_INT_MIN))),
            $option === 0 || $option === 0.0 => Defaults::NO_TIMEOUT,
            default => (int) ceil(min($option, Defaults::NO_TIMEOUT)),
        };
        $referer = $options['referer'] ?? null;
        $this->url = $url;

        $this->navigation(sprintf('The event `%s`', $waitUntil), $waitUntil === 'commit' ? null : self::LOAD_STATES[$waitUntil], $timeout, fn (int $timeout): ?string => $this->navigate($url, $referer, $timeout));
    }

    /** @param  string  $waitUntil  a load state of Playwright */
    public function reload(string $waitUntil = 'load'): void
    {
        $this->navigation(sprintf('The event `%s` after the reload', $waitUntil), $this->lifecycleEvent($waitUntil), Defaults::callTimeout(), function (int $timeout): false {
            $this->send('Page.reload', [], $timeout);

            // The answer of a reload has no loader: the next new document is its own.
            return false;
        });
    }

    /**
     * Writes the HTML as the document of the frame and waits for its load state; the URL stays.
     *
     * @param  string  $waitUntil  a load state of Playwright, or `commit`, which waits for nothing
     */
    public function setContent(string $html, string $waitUntil = 'load'): void
    {
        $this->navigation(sprintf('The event `%s` after setContent()', $waitUntil), self::LOAD_STATES[$waitUntil] ?? null, Defaults::callTimeout(), function () use ($html): false {
            $this->call(self::SET_CONTENT, [$html]);

            // `document.open()` sends the lifecycle event `init`, as a new document does.
            return false;
        });
    }

    /** Goes to the entry before the current one in the history; see `go()`. */
    public function back(string $waitUntil = 'load'): void
    {
        $this->go(-1, 'back()', $waitUntil);
    }

    /** Goes to the entry after the current one in the history; see `go()`. */
    public function forward(string $waitUntil = 'load'): void
    {
        $this->go(1, 'forward()', $waitUntil);
    }

    /**
     * The number of new documents that a navigation of this frame has waited for, so a caller
     * can tell whether its call brought one.
     */
    public function documents(): int
    {
        return $this->documents;
    }

    /**
     * The number of steps in the history that this frame has sent to the browser, so a caller can
     * tell whether its call may have moved the page.
     */
    public function steps(): int
    {
        return $this->steps;
    }

    /** Returns at once when the frame has reached the state, as in Playwright. */
    public function waitForLoadState(string $state): void
    {
        // The document of the frame has always committed.
        if ($state === 'commit') {
            return;
        }

        $event = self::LOAD_STATES[$state] ?? throw new BrowserException(sprintf('state: expected one of (load|domcontentloaded|networkidle|commit), got %s.', $state));
        $timeout = Defaults::callTimeout();

        $this->waitUntil(sprintf('The event `%s`', $state), fn (): bool => array_key_exists($event, $this->lifecycle()), hrtime(true) + $timeout * 1_000_000, $timeout);
    }

    /**
     * As `waitForURL()` of the client of Playwright: waits until the frame is at a URL that matches,
     * or has passed one, then until the document it is at has its `load`. A navigation that fails
     * before ends the wait.
     *
     * @param  string  $url  as `UrlGlob` reads it
     * @param  string|null  $base  where a relative URL starts; the current URL if null
     * @param  array{list<array{string, array<string, mixed>}>, list<array{string, array<string, mixed>}>}  $network  as `NetworkManager::watch()`
     */
    public function waitForURL(string $url, ?string $base, array $network): void
    {
        $what = sprintf('The load of a URL that matches `%s`', $url);
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;
        $id = $this->id();
        $current = fn (): string => $this->frames->url($id) ?? 'about:blank';
        // Reads the events that have arrived, so the current URL is known.
        $this->waitUntil($what, static fn (): bool => true, $deadline, $timeout);

        $glob = new UrlGlob($url, $base ?? $current());
        $matched = $glob->matches($current());
        /** @var string|null $failure */
        $failure = null;
        $navigated = static function () use (&$matched, $glob, $current): void {
            $matched = $matched || $glob->matches($current());
        };
        $failed = function (array $params) use (&$matched, &$failure, $id): void {
            $target = $this->frames->pending($id, Call::string($params, 'requestId'));

            if (! $matched && $target !== null) {
                $failure ??= sprintf('%s at %s', Call::string($params, 'errorText'), $target);
            }
        };
        $listeners = ['Page.frameNavigated' => $navigated, 'Page.navigatedWithinDocument' => $navigated, 'Network.loadingFailed' => $failed];
        $session = $this->session($what);

        foreach ($listeners as $event => $listener) {
            $this->frames->on($event, $listener);
        }

        try {
            $this->sendAllWithoutAnswer($session, $network[0]);
            $this->waitUntil($what, function () use (&$matched, &$failure, $what): bool {
                if ($failure !== null) {
                    throw new BrowserException(sprintf('%s on %s failed: %s', $what, $this->url, $failure));
                }

                return $matched && array_key_exists('load', $this->lifecycle());
            }, $deadline, $timeout);
        } finally {
            foreach ($listeners as $event => $listener) {
                $this->frames->off($event, $listener);
            }

            $this->sendAllWithoutAnswer($session, $network[1]);
        }
    }

    /**
     * Reads the events that have arrived, then waits until `$done` holds or the deadline passes.
     * A call of `$done` that got no answer before the deadline ends the wait, which names itself.
     *
     * @param  Closure(): bool  $done
     * @param  int  $deadline  of `hrtime(true)`
     * @param  int  $timeout  milliseconds, for the message
     */
    public function waitUntil(string $what, Closure $done, int $deadline, int $timeout): void
    {
        $connection = $this->session($what)->getConnection();

        try {
            while (true) {
                $connection->readData();

                try {
                    $reached = $done();
                } catch (TimeoutException $timeoutException) {
                    // A check has the whole timeout, so it runs out after the deadline. As in
                    // Playwright, the wait names itself: the message does not depend on how fast a
                    // busy browser answers its last check.
                    throw TimeoutException::waiting($what, $this->url, $timeout, $timeoutException);
                }

                if ($reached) {
                    return;
                }

                $reason = Call::reason($connection, $this->broken(...));

                if ($reason !== null) {
                    throw new GoneException(sprintf('%s on %s failed: %s.', $what, $this->url, $reason));
                }

                $left = $deadline - hrtime(true);

                if ($left <= 0) {
                    throw TimeoutException::waiting($what, $this->url, $timeout);
                }

                $connection->waitForData(min($left / 1e9, 0.05));
            }
        } catch (CommunicationException $communicationException) {
            throw Call::failure($connection, sprintf('%s on %s', $what, $this->url), $communicationException);
        }
    }

    /**
     * Calls the function in the isolated world, which sees the elements of the page but not its
     * globals. It goes there once per document.
     *
     * @param  list<mixed>  $arguments
     */
    public function call(string $function, array $arguments = []): mixed
    {
        $name = '__pest_browser_cdp_'.hash('xxh3', $function);
        $encoded = array_map(static fn (mixed $argument): string => json_encode($argument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $arguments);
        $invocation = sprintf('%s(%s)', $name, implode(', ', $encoded));

        if (! isset($this->defined[$name])) {
            $this->define($name, $function);
        }

        try {
            return $this->evaluateRaw($invocation, isolated: true);
        } catch (BrowserException $browserException) {
            // A new document came between the definition and the call: its world holds nothing yet.
            if (! str_contains($browserException->getMessage(), $name.' is not defined')) {
                throw $browserException;
            }

            $this->define($name, $function);

            return $this->evaluateRaw($invocation, isolated: true);
        }
    }

    /**
     * Calls the function where the page runs, with arguments that may be objects of the page. It
     * goes there once per document, in a handle and not in a global of the page.
     *
     * @param  list<array<string, mixed>>  $arguments  each a `CallArgument` of CDP
     * @param  bool  $byValue  false for an object of the page as the answer
     * @return array<array-key, mixed> the `RemoteObject` of the answer
     */
    public function callWithObjects(string $function, array $arguments, bool $byValue = true): array
    {
        $name = '__pest_browser_cdp_'.hash('xxh3', $function);
        $params = fn (): array => [
            'functionDeclaration' => 'function (...args) { return this(...args); }',
            'objectId' => $this->handles[$name] ??= $this->handle(sprintf('(%s)', trim($function))),
            'arguments' => $this->callArguments($arguments),
            'awaitPromise' => true,
            'returnByValue' => $byValue,
            'userGesture' => true,
        ];

        try {
            return Script::remote($this->send('Runtime.callFunctionOn', $params()), $this->url);
        } catch (BrowserException $browserException) {
            // A new document came since the handle was made: its world holds nothing yet.
            if (! str_contains($browserException->getMessage(), 'Cannot find context with specified id')) {
                throw $browserException;
            }

            unset($this->handles[$name]);

            return Script::remote($this->send('Runtime.callFunctionOn', $params()), $this->url);
        }
    }

    /**
     * Keeps the objects in the isolated world for the next call of the engine there.
     *
     * @param  list<array<string, mixed>>  $objects  each a `CallArgument` of CDP
     */
    public function keepObjects(array $objects): void
    {
        $this->send('Runtime.callFunctionOn', [
            'functionDeclaration' => 'function (...objects) { globalThis.__cdpObjects = objects; }',
            'executionContextId' => $this->isolatedWorld(),
            'arguments' => $this->callArguments($objects),
        ]);
    }

    /**
     * Calls the function as `call()` does, after `call()` made it, and reads no answer, as Playwright
     * does where Chromium holds a call to a document whose navigation has not committed.
     *
     * @param  list<mixed>  $arguments
     * @param  bool  $isolated  false for the world where the page runs
     */
    public function callWithoutAnswer(string $function, array $arguments, bool $isolated): void
    {
        $name = '__pest_browser_cdp_'.hash('xxh3', $function);
        $session = $this->session('A call');
        $connection = $session->getConnection();
        assert($connection instanceof Connection);

        // Only into the world of the call: a new world, or one without the handle, holds nothing of
        // it, and the call that makes them would wait.
        if ($isolated && $this->isolatedWorld !== null && isset($this->defined[$name])) {
            $encoded = array_map(static fn (mixed $argument): string => json_encode($argument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $arguments);
            $connection->sendWithoutAnswer($session, new Message('Runtime.evaluate', ['expression' => sprintf('%s(%s)', $name, implode(', ', $encoded)), 'contextId' => $this->isolatedWorld, 'awaitPromise' => true, 'returnByValue' => true]));
        }

        if (! $isolated && isset($this->handles[$name])) {
            $connection->sendWithoutAnswer($session, new Message('Runtime.callFunctionOn', [
                'functionDeclaration' => 'function (...args) { return this(...args); }',
                'objectId' => $this->handles[$name],
                'arguments' => array_map(static fn (mixed $argument): array => ['value' => $argument], $arguments),
                'awaitPromise' => true,
                'returnByValue' => true,
            ]));
        }
    }

    /**
     * Calls the function of `call()` in the isolated world with the element of the handle, after its
     * world.
     *
     * @param  list<mixed>  $arguments
     */
    public function callWithElement(string $object, string $function, array $arguments): mixed
    {
        $name = '__pest_browser_cdp_'.hash('xxh3', $function);

        if (! isset($this->defined[$name])) {
            $this->define($name, $function);
        }

        return $this->callOn($object, 'function (name, args) { return globalThis[name](...args, globalThis, this); }', [$name, $arguments]);
    }

    /**
     * Calls the function on the object of the handle, in the world of the object.
     *
     * @param  list<mixed>  $arguments
     */
    public function callOn(string $object, string $function, array $arguments = []): mixed
    {
        return $this->value($this->sendFor($object, 'Runtime.callFunctionOn', [
            'functionDeclaration' => $function,
            'arguments' => array_map(static fn (mixed $argument): array => ['value' => $argument], $arguments),
            'awaitPromise' => true,
            'returnByValue' => true,
            'userGesture' => true,
        ]));
    }

    /**
     * A handle of the object that the expression gives where the page runs. It lives as long as the
     * world of its document, or until `release()`.
     */
    public function handle(string $expression): string
    {
        $result = $this->send('Runtime.evaluate', ['expression' => $expression, 'awaitPromise' => true, 'userGesture' => true, ...$this->world(false)]);
        $this->value($result);
        $id = self::at($result, 'result', 'objectId');

        return is_string($id) ? $id : throw new BrowserException(sprintf('The page %s gave no object for the call.', $this->url));
    }

    /**
     * The `RemoteObject` of the property `value` of the object.
     *
     * @return array<array-key, mixed>
     */
    public function read(string $object): array
    {
        return Script::remote($this->sendFor($object, 'Runtime.callFunctionOn', ['functionDeclaration' => 'function () { return this.value; }']), $this->url);
    }

    /**
     * Calls the function on the object without a wait, also from inside an event listener.
     *
     * @param  Closure(mixed): void  $callback  gets the value once a read has the answer, null for a failure
     */
    public function callLater(string $object, string $function, Closure $callback): void
    {
        try {
            $session = $this->session('A call');
            $connection = $session->getConnection();
            assert($connection instanceof Connection);
            $connection->sendWithCallback($session, new Message('Runtime.callFunctionOn', ['objectId' => $object, 'functionDeclaration' => $function, 'returnByValue' => true]), static function (?array $answer) use ($callback): void {
                $callback(self::at($answer, 'result', 'value'));
            });
        } catch (CommunicationException|GoneException|TargetDestroyed) {
            // The listener reads the last events of a page or a browser that has gone.
            $callback(null);
        }
    }

    /**
     * The own properties of the object that have a value, so none with a getter.
     *
     * @param  bool  $all  false for those that are enumerable
     * @return array<array-key, array<array-key, mixed>> the `RemoteObject` of each value by the name of its property
     */
    public function properties(string $object, bool $all = true): array
    {
        return Script::properties($this->sendFor($object, 'Runtime.getProperties', ['ownProperties' => true]), $all);
    }

    /**
     * A handle of the element in a world of this frame, as `_adoptElementHandle()` of Playwright.
     *
     * @param  self  $from  the frame of the handle
     * @param  bool  $isolated  false for the world where the page runs
     */
    public function adopt(string $object, self $from, bool $isolated): string
    {
        return $this->resolveNode(self::at($from->sendFor($object, 'DOM.describeNode'), 'node', 'backendNodeId'), $isolated, $from);
    }

    /**
     * The frame around this one and a handle in its isolated world of the `iframe` of this one, as
     * `getFrameElement()` of Playwright.
     *
     * @return array{self, string}
     */
    public function owner(): array
    {
        $gone = 'Frame has been detached.';
        $parent = $this->parent ?? throw new BrowserException($gone);

        try {
            $owner = $parent->send('DOM.getFrameOwner', ['frameId' => $this->id()]);
        } catch (BrowserException $browserException) {
            throw new BrowserException($gone, previous: $browserException);
        }

        return [$parent, $parent->resolveNode($owner['backendNodeId'] ?? null, true, $parent)];
    }

    /** Lets the browser drop the object of the handle, as Playwright without a wait for the answer. */
    public function release(string $object): void
    {
        try {
            $this->sendAllWithoutAnswer($this->session('Runtime.releaseObject'), [['Runtime.releaseObject', ['objectId' => $object]]]);
        } catch (GoneException) {
            // The object is gone already, with its document.
        }
    }

    /**
     * A handle in the isolated world of each element that the last call of the engine in this frame
     * kept, in their order. As `_adoptElementHandle()` of Playwright, it does not depend on the
     * world that found the element.
     *
     * @param  string|null  $function  the function of `call()` where the page runs that kept them, or null for the isolated world
     * @return list<string>
     */
    public function elements(int $count, ?string $function = null): array
    {
        if ($count === 0) {
            return [];
        }

        $handles = $this->ownerHandles($count, $function);
        $world = $this->isolatedWorld();

        try {
            $nodes = $this->describe($handles);
            $elements = $this->sendAll(array_map(static fn (array $node): array => ['DOM.resolveNode', ['backendNodeId' => self::at($node, 'node', 'backendNodeId'), 'executionContextId' => $world]], $nodes));
        } finally {
            $this->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
        }

        return array_map(static function (array $element): string {
            $object = $element['object'] ?? null;

            return Call::string(is_array($object) ? $object : [], 'objectId');
        }, $elements);
    }

    /**
     * Gives the field that the last call of the engine in this frame kept the files of the paths, as
     * `DOM.setFileInputFiles` in Playwright. The browser reads a directory after the call, so its
     * `input` ends the wait.
     *
     * @param  list<string>  $paths
     * @param  string|null  $function  the function of `call()` where the page runs that kept it, or null for the isolated world
     */
    public function setFiles(array $paths, bool $directory, ?string $function = null): void
    {
        [$handle] = $this->ownerHandles(1, $function);
        $field = Call::string(is_array($handle['result'] ?? null) ? $handle['result'] : [], 'objectId');

        try {
            $input = $directory ? $this->sendFor($field, 'Runtime.callFunctionOn', [
                'functionDeclaration' => 'function () { return { done: new Promise((resolve) => this.addEventListener("input", () => resolve(), { once: true })) }; }',
                'objectGroup' => self::HANDLES,
            ]) : null;
            $this->sendFor($field, 'DOM.setFileInputFiles', ['files' => $paths]);
            $done = self::at($input, 'result', 'objectId');

            if (is_string($done)) {
                try {
                    $this->callOn($done, 'function () { return this.done; }');
                } catch (BrowserException|GoneException) {
                    // As Playwright: the field has the files when its event ends the document.
                }
            }
        } finally {
            try {
                $this->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
            } catch (BrowserException|GoneException) {
                // The event removed the frame, and the handles with it.
            }
        }
    }

    /**
     * The border box of the element in the viewport of the page, or null for an element that has none
     * or is gone. In a frame of another site, `boundingBox()` of Playwright leaves out the border and
     * the padding of the `iframe`; this one counts them.
     *
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function boundingBox(string $object): ?array
    {
        try {
            $border = self::at($this->send('DOM.getBoxModel', ['objectId' => $object]), 'model', 'border');
        } catch (BrowserException) {
            return null;
        }

        $corners = array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, is_array($border) ? array_values($border) : []);
        $across = [$corners[0] ?? 0.0, $corners[2] ?? 0.0, $corners[4] ?? 0.0, $corners[6] ?? 0.0];
        $down = [$corners[1] ?? 0.0, $corners[3] ?? 0.0, $corners[5] ?? 0.0, $corners[7] ?? 0.0];
        // The protocol counts from the viewport of the frame that runs the session.
        $point = $this->root()->pointOnPage(min($across), min($down), 'box', check: false, scroll: false);
        assert(is_array($point));

        return ['x' => $point[0], 'y' => $point[1], 'width' => max($across) - min($across), 'height' => max($down) - min($down)];
    }

    /** The frame in the `iframe` or `frame` of the handle; null for any other element. */
    public function contentFrame(string $object): ?self
    {
        return $this->contentFrameOf($this->sendFor($object, 'DOM.describeNode'));
    }

    /** As `getOwnerFrame()` of Playwright: the frame whose document holds the element. */
    public function ownerFrame(string $object): ?self
    {
        $root = self::at($this->sendFor($object, 'Runtime.callFunctionOn', ['functionDeclaration' => 'function () { return (this.ownerDocument ?? this).documentElement; }', 'objectGroup' => self::HANDLES]), 'result', 'objectId');

        try {
            // A document that a script made or emptied has no root element.
            return is_string($root) ? $this->frameOf($this->sendFor($root, 'DOM.describeNode')) : null;
        } finally {
            $this->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
        }
    }

    /** @param  bool  $isolated  in the isolated world of the current document, else where the page runs */
    public function evaluateRaw(string $expression, bool $isolated = false): mixed
    {
        $params = [
            'expression' => $expression,
            'awaitPromise' => true,
            'returnByValue' => true,
            'userGesture' => true,
        ];
        $world = fn (): array => $this->world($isolated);

        try {
            $result = $this->send('Runtime.evaluate', [...$params, ...$world()]);
        } catch (BrowserException $browserException) {
            // A new document came before its event: the world is gone and the call did not run.
            if (! str_contains($browserException->getMessage(), 'Cannot find context with specified id')) {
                throw $browserException;
            }

            $this->isolatedWorld = null;
            $result = $this->send('Runtime.evaluate', [...$params, ...$world()]);
        }

        return $this->value($result);
    }

    /**
     * The frame of each element that the last call of the engine in this frame kept, in their
     * order: null for an element without one, such as a `div`, or for a frame that the page does
     * not hold yet.
     *
     * @param  string|null  $function  the function of `call()` where the page runs that kept them, or null for the isolated world
     * @return list<?self>
     */
    public function contentFrames(int $count, ?string $function = null): array
    {
        if ($count === 0) {
            return [];
        }

        $handles = $this->ownerHandles($count, $function);

        try {
            $nodes = $this->describe($handles);
        } finally {
            $this->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
        }

        return array_map($this->contentFrameOf(...), $nodes);
    }

    /**
     * Scrolls the element that the last call of the engine in this frame kept into view, at once,
     * in each box and each frame around it, as `DOM.scrollIntoViewIfNeeded` in Playwright. An
     * element that the page removed or hid since, also with its frame or its document, gives why,
     * for the wait to try again.
     *
     * @param  string|null  $function  the function of `call()` where the page runs that kept it, or null for the isolated world
     * @return array{float, float, float, float}|string its box in the viewport of the page afterwards: x, y, width and height; or why it has none
     */
    public function scrollIntoView(?string $function = null): array|string
    {
        try {
            [$handle] = $this->ownerHandles(1, $function);
            $object = self::at($handle, 'result', 'objectId');

            if (! is_string($object)) {
                return 'the element is not attached to the DOM';
            }

            $this->send('DOM.scrollIntoViewIfNeeded', ['objectId' => $object]);
            $box = $this->boundingBox($object);
        } catch (BrowserException|GoneException $exception) {
            $message = $exception->getMessage();

            // As `_scrollRectIntoViewIfNeeded()` of Playwright, which retries the first two.
            return match (true) {
                str_contains($message, 'Node is detached from document') => 'the element is not attached to the DOM',
                str_contains($message, 'Node does not have a layout object') => 'the element is not visible',
                $exception instanceof GoneException, str_contains($message, 'Frame with the given id was not found') => 'the frame is detached',
                preg_match(self::DOCUMENT_LEFT, $message) === 1 => 'the page navigated',
                default => throw $exception,
            };
        } finally {
            try {
                $this->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
            } catch (BrowserException|GoneException|TimeoutException) {
                // A failed release hides no failure of the scroll, and fails no picture.
            }
        }

        return $box === null ? 'the element is not visible' : array_values($box);
    }

    /**
     * The point on the page of a point in this frame, as `_checkFrameIsHitTarget()` of Playwright:
     * each `iframe` moves it by the corner of its content box. With the check, the outermost
     * `iframe` that does not get it in its parent names what gets it instead. As Playwright, a
     * transform skips the check, and the content box on the page moves the point.
     *
     * @param  bool  $scroll  whether each parent scrolls the point into view
     * @param  bool  $guard  whether the parents look for events that `missed()` tells of
     * @return array{float, float}|string
     */
    public function pointOnPage(float $x, float $y, string $action, bool $check, bool $scroll = true, bool $guard = false): array|string
    {
        $blocked = null;

        for ($frame = $this; $frame->parent instanceof self;) {
            $point = $frame->ownerCall($frame->parent, self::OWNER_POINT, [$x, $y, $action, $scroll, $guard && $this->frames->ownsSession((string) $frame->id)]);

            if (self::at($point, 'transformed') === true) {
                [$x, $y, $frame] = $frame->throughTransform($x, $y, $point);
                [$check, $blocked] = [false, null];

                continue;
            }

            [$left, $top, $why] = [self::at($point, 'x'), self::at($point, 'y'), self::at($point, 'blocked')];
            [$x, $y] = [is_numeric($left) ? (float) $left : $x, is_numeric($top) ? (float) $top : $y];
            $blocked = $check && is_string($why) ? $why : $blocked;
            $frame = $frame->parent;
        }

        return $blocked ?? [$x, $y];
    }

    /** Whether a document around this frame got the events at the last point of `pointOnPage()`. */
    public function missed(): bool
    {
        return array_any($this->aroundSessions(), static fn (self $frame): bool => $frame->evaluateRaw('globalThis.__cdpGuard?.missed ?? false', true) === true);
    }

    /** Ends the look for events of `pointOnPage()`, without a wait for a page that may not answer. */
    public function unguard(): void
    {
        foreach ($this->aroundSessions() as $frame) {
            if ($frame->isolatedWorld !== null) {
                $session = $frame->session('A call');
                $connection = $session->getConnection();
                assert($connection instanceof Connection);
                $connection->sendWithoutAnswer($session, new Message('Runtime.evaluate', ['expression' => 'globalThis.__cdpGuard?.end()', 'contextId' => $frame->isolatedWorld]));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    public function send(string $method, array $params = [], ?int $timeout = null): array
    {
        return Call::send($this->session($method), $method, $params, $timeout, $this->broken(...), $this->url);
    }

    /**
     * @param  non-empty-list<array{string, array<string, mixed>}>  $calls  method and params of each call
     * @return non-empty-list<array<array-key, mixed>>
     */
    public function sendAll(array $calls): array
    {
        return Call::sendAll($this->session($calls[0][0]), $calls, null, $this->broken(...), $this->url);
    }

    /**
     * Why no answer and no event can come any more, as Playwright names it: a frame inside the page
     * goes with the page, or alone when the page removes it.
     */
    public function broken(): ?string
    {
        if ($this->id !== null) {
            return $this->frames->main()->broken() ?? ($this->frames->session($this->id) instanceof Session ? null : 'the frame is detached');
        }

        try {
            $this->page->assertNotClosed();
        } catch (TargetDestroyed) {
            return sprintf('the page %s is closed', $this->url);
        }

        return $this->crashed ? sprintf('the page %s crashed', $this->url) : null;
    }

    /**
     * Calls the function on the `iframe` of this frame in the isolated world of its parent; the
     * main frame has none.
     *
     * @param  list<mixed>  $arguments
     */
    public function callOnOwner(string $function, array $arguments): mixed
    {
        return $this->parent instanceof self ? $this->ownerCall($this->parent, $function, $arguments) : null;
    }

    /** The value at the keys in the nested arrays of an answer of CDP, or null. */
    private static function at(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    /**
     * From the first event of the loader on, each `init` starts the current document; the event
     * counts once the current document has it.
     *
     * @param  list<array{string, string}>  $events  name and loader of each lifecycle event
     */
    private static function reached(array $events, string|false $loader, string $event): bool
    {
        $current = null;

        foreach ($events as [$name, $id]) {
            if ($current === null && ! ($loader === false ? $name === 'init' : $id === $loader)) {
                continue;
            }

            if ($current === null || $name === 'init') {
                $current = $id;
            }

            if ($name === $event && $id === $current) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sends the call of each frame that has one, within the time to the deadline, and keeps the
     * failure of each frame that fails it.
     *
     * @param  list<self>  $frames
     * @param  array<int, mixed>  $failures  under the object id of each frame
     * @param  Closure(self): ?array{string, array<string, mixed>}  $call
     * @return array<int, array<array-key, mixed>> the `result` of each frame that has one, under its index
     */
    private static function settle(array $frames, array &$failures, int $deadline, Closure $call): array
    {
        $calls = [];

        foreach ($frames as $index => $frame) {
            try {
                $next = $call($frame);

                if ($next !== null) {
                    $calls[$index] = [$frame->session($next[0]), ...$next, $frame->broken(...), $frame->url];
                }
            } catch (BrowserException|GoneException $exception) {
                $failures[spl_object_id($frame)] = $exception;
            }
        }

        if ($calls === []) {
            return [];
        }

        $results = Call::settleAll($calls, $deadline, Defaults::callTimeout());

        foreach ($results as $index => $result) {
            if (! is_array($result)) {
                $failures[spl_object_id($frames[$index])] = $result;
                unset($results[$index]);
            }
        }

        /** @var array<int, array<array-key, mixed>> $results the answers that remain */
        return $results;
    }

    /**
     * The event of Chrome for the load state. A reload and a step in the history give their answer
     * before the commit of the document, which `init` marks.
     */
    private function lifecycleEvent(string $waitUntil): string
    {
        return self::LOAD_STATES[$waitUntil] ?? 'init';
    }

    /**
     * The arguments as CDP takes them, where `undefined` is an empty object.
     *
     * @param  list<array<string, mixed>>  $arguments
     * @return list<array<string, mixed>|stdClass>
     */
    private function callArguments(array $arguments): array
    {
        return array_map(static fn (array $argument): array|stdClass => $argument === [] ? new stdClass : $argument, $arguments);
    }

    /**
     * Reads no answer: Chrome may hold it until the commit of a navigation.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls  the method and the parameters of each
     */
    private function sendAllWithoutAnswer(Session $session, array $calls): void
    {
        try {
            $connection = $session->getConnection();
            assert($connection instanceof Connection);

            foreach ($calls as [$method, $params]) {
                $connection->sendWithoutAnswer($session, new Message($method, $params));
            }
        } catch (CommunicationException|TargetDestroyed) {
            // The session or the browser has gone, which the wait names.
        }
    }

    /**
     * Goes to the entry at the offset from the current one, as `_go()` of Playwright: without one,
     * it returns at once. One timeout covers the read of the history, the step and the wait. After
     * a failure, the messages name the URL that the events of the page last gave.
     */
    private function go(int $delta, string $call, string $waitUntil): void
    {
        $what = sprintf('The event `%s` after %s', $waitUntil, $call);
        $timeout = Defaults::callTimeout();
        $deadline = hrtime(true) + $timeout * 1_000_000;
        $history = $this->sendWithin($what, 'Page.getNavigationHistory', [], $timeout, $deadline);
        $index = $history['currentIndex'] ?? null;
        $entries = $history['entries'] ?? null;
        $entry = is_int($index) && is_array($entries) ? ($entries[$index + $delta] ?? null) : null;

        if (! is_array($entry) || ! is_int($entry['id'] ?? null) || ! is_string($entry['url'] ?? null)) {
            return;
        }

        $id = $entry['id'];
        $frameId = $this->id();
        $before = $this->url;
        $this->url = $entry['url'];

        try {
            $this->navigation($what, $this->lifecycleEvent($waitUntil), $timeout, function () use ($what, $id, $timeout, $deadline): false {
                $this->steps++;
                $this->sendWithin($what, 'Page.navigateToHistoryEntry', ['entryId' => $id], $timeout, $deadline);

                // The answer names no loader: the next new document is its own.
                return false;
            }, true, $deadline);
        } catch (Throwable $throwable) {
            $this->url = $this->frames->url($frameId) ?? $before;

            throw $throwable;
        }
    }

    /**
     * Sends the call with the time left until the deadline. A call without an answer in that time
     * names the wait it belongs to, as the navigation of `goto()` does.
     *
     * @param  array<string, mixed>  $params
     * @param  int  $timeout  milliseconds, for the message
     * @param  int  $deadline  of `hrtime(true)`
     * @return array<array-key, mixed>
     */
    private function sendWithin(string $what, string $method, array $params, int $timeout, int $deadline): array
    {
        try {
            return $this->send($method, $params, max(1, (int) ceil(($deadline - hrtime(true)) / 1_000_000)));
        } catch (TimeoutException $timeoutException) {
            throw TimeoutException::waiting($what, $this->url, $timeout, $timeoutException);
        }
    }

    /**
     * Starts the navigation and waits for the event of its new document, or of the one a script
     * redirects to. A step in the history waits as `goBack()` of Playwright for the first navigation
     * of the frame. Within the document, each waits only for an event that is missing.
     *
     * @param  string|null  $event  a lifecycle event of Chrome; null waits for nothing
     * @param  int  $timeout  milliseconds, for the message and for the deadline when none is given
     * @param  Closure(int): (string|false|null)  $start  sends the navigation within the timeout, and gives the loader of its document, false for the next new document, or null for a navigation within the document
     * @param  bool  $history  whether the navigation is a step in the history
     * @param  int|null  $deadline  of `hrtime(true)`, when an earlier call took part of the timeout
     */
    private function navigation(string $what, ?string $event, int $timeout, Closure $start, bool $history = false, ?int $deadline = null): void
    {
        $deadline ??= hrtime(true) + $timeout * 1_000_000;
        $frameId = $this->id();
        $events = [];
        // The listeners set these; the frames are those inside the page that the step moves.
        /** @var string|null $step */
        $step = null;
        /** @var bool $sameDocument */
        $sameDocument = false;
        /** @var bool $restored */
        $restored = false;
        /** @var array<string, true> $frames */
        $frames = [];
        /** @var bool $framed */
        $framed = false;
        $lifecycle = static function (array $params) use (&$events, $frameId): void {
            if (($params['frameId'] ?? null) === $frameId && is_string($params['name'] ?? null) && is_string($params['loaderId'] ?? null)) {
                $events[] = [$params['name'], $params['loaderId']];
            }
        };
        // The type of the step that this frame starts tells a step within the document from one to
        // another document, so a `replaceState()` of the page does not end the wait. Another frame
        // that starts a step is one that the step moves alone, such as an `iframe`.
        $starting = static function (array $params) use (&$frames, &$step, $frameId): void {
            $id = $params['frameId'] ?? null;
            $type = $params['navigationType'] ?? null;

            if (! is_string($id) || ! is_string($type) || ! str_starts_with($type, 'history')) {
                return;
            }

            if ($id === $frameId) {
                $step ??= $type;
            } else {
                $frames[$id] = true;
            }
        };
        $within = static function (array $params) use (&$sameDocument, &$framed, &$frames, &$step, $frameId): void {
            $id = $params['frameId'] ?? null;

            if ($id === $frameId) {
                $sameDocument = $sameDocument || $step === 'historySameDocument';
            } else {
                $framed = $framed || (is_string($id) && isset($frames[$id]));
            }
        };
        // A document from the back-forward cache sends no lifecycle event: it had its `load`
        // before. Puppeteer ends its wait on this event too. Chrome without
        // `--disable-back-forward-cache` uses the cache; `chrome-headless-shell` never does.
        $navigated = static function (array $params) use (&$restored, &$frames, &$framed, $frameId): void {
            $frame = $params['frame'] ?? null;
            $id = is_array($frame) ? ($frame['id'] ?? null) : null;

            if ($id === $frameId && ($params['type'] ?? null) === 'BackForwardCacheRestore') {
                $restored = true;
            }

            $framed = $framed || (is_string($id) && isset($frames[$id]));
        };
        $listeners = ['Page.lifecycleEvent' => $lifecycle];

        if ($history) {
            $listeners += ['Page.navigatedWithinDocument' => $within, 'Page.frameStartedNavigating' => $starting, 'Page.frameNavigated' => $navigated];
        }

        // Reads the events that have arrived, so the listeners start after them.
        $this->waitUntil($what, static fn (): bool => true, $deadline, $timeout);

        foreach ($listeners as $method => $listener) {
            $this->frames->on($method, $listener);
        }

        try {
            $loader = $start($timeout);

            if ($loader !== null && $event !== null) {
                $newDocument = false;
                $lifecycle = $this->lifecycle(...);
                $this->waitUntil($what, static function () use (&$events, &$sameDocument, &$restored, &$framed, &$step, &$newDocument, $loader, $event, $lifecycle): bool {
                    $newDocument = $restored || self::reached($events, $loader, $event);

                    // A step of this frame to another document makes the frames inside it anew.
                    return $newDocument || ($framed && $step === null) || ($sameDocument && array_key_exists($event, $lifecycle()));
                }, $deadline, $timeout);

                $this->documents += $newDocument ? 1 : 0;
            }

            if ($loader === null && $event !== null) {
                $this->waitUntil($what, fn (): bool => array_key_exists($event, $this->lifecycle()), $deadline, $timeout);
            }
        } finally {
            foreach ($listeners as $method => $listener) {
                $this->frames->off($method, $listener);
            }
        }
    }

    /** @return string|null the loader of the navigation; null for one inside the document, which has none */
    private function navigate(string $url, ?string $referer, int $timeout): ?string
    {
        $deadline = hrtime(true) + $timeout * 1_000_000;

        // The session of the page, not that of the frame: Chrome does not answer on the session of
        // a frame of another site that the navigation brings into the process of the page.
        try {
            $result = $this->frames->main()->send('Page.navigate', ['url' => $url, 'referrerPolicy' => 'unsafeUrl', ...($referer === null ? [] : ['referrer' => $referer]), ...($this->id === null ? [] : ['frameId' => $this->id])], $timeout);
        } catch (TimeoutException $timeoutException) {
            throw TimeoutException::waiting('The navigation', $url, $timeout, $timeoutException);
        }

        $loader = is_string($result['loaderId'] ?? null) ? $result['loaderId'] : '';

        // The test sent the navigation to another URL.
        while (($result['errorText'] ?? null) === 'net::ERR_ABORTED' && is_string($this->frames->redirected($loader))) {
            $this->waitUntil('The navigation', fn (): bool => $this->frames->redirectAnswer($loader) !== null, $deadline, $timeout);
            [$url, $result] = [$this->frames->redirected($loader) ?? $url, $this->frames->redirectAnswer($loader) ?? []];
            $loader = is_string($result['loaderId'] ?? null) ? $result['loaderId'] : '';
        }

        if (($result['isDownload'] ?? null) === true) {
            throw new BrowserException(sprintf('Download is starting at %s', $url));
        }

        $error = $result['errorText'] ?? null;

        if (is_string($error) && $error !== '') {
            throw new BrowserException(sprintf('%s at %s', $error, $url));
        }

        return is_string($result['loaderId'] ?? null) ? $result['loaderId'] : null;
    }

    /**
     * The lifecycle events of the current document, by their name.
     *
     * @return array<array-key, mixed>
     */
    private function lifecycle(): array
    {
        return $this->id === null ? $this->main()->getLifeCycle() : $this->frames->lifecycle($this->id);
    }

    /**
     * The context of `Runtime.evaluate` for the isolated world or for the world where the page
     * runs, which is the default of the session in the main frame.
     *
     * @return array{contextId?: int}
     */
    private function world(bool $isolated): array
    {
        return match (true) {
            $isolated => ['contextId' => $this->isolatedWorld()],
            $this->id !== null => ['contextId' => $this->mainWorld()],
            default => [],
        };
    }

    /**
     * A handle of each element that the last call of the engine in this frame kept, in the group
     * of handles. Where the page runs, the elements are in the state of the function, which its
     * handle holds.
     *
     * @return non-empty-list<array<array-key, mixed>>
     */
    private function ownerHandles(int $count, ?string $function): array
    {
        $handle = $function === null ? null : $this->handles['__pest_browser_cdp_'.hash('xxh3', $function)] ?? throw $this->left();
        $world = $handle === null ? $this->isolatedWorld() : null;

        try {
            // The world of a new document holds no elements yet.
            return $this->sendAll(array_map(static fn (int $index): array => $handle === null
                ? ['Runtime.evaluate', ['expression' => sprintf('globalThis.__cdpFrameOwners?.[%d]', $index), 'contextId' => $world, 'objectGroup' => self::HANDLES]]
                : ['Runtime.callFunctionOn', ['functionDeclaration' => 'function (index) { return this.world.__cdpFrameOwners[index]; }', 'arguments' => [['value' => $index]], 'objectId' => $handle, 'objectGroup' => self::HANDLES]], range(0, $count - 1)));
        } catch (BrowserException $browserException) {
            throw $this->left($browserException);
        }
    }

    /**
     * The node of each handle of `ownerHandles()`.
     *
     * @param  non-empty-list<array<array-key, mixed>>  $handles
     * @return non-empty-list<array<array-key, mixed>>
     */
    private function describe(array $handles): array
    {
        try {
            return $this->sendAll(array_map(static fn (array $handle): array => ['DOM.describeNode', ['objectId' => self::at($handle, 'result', 'objectId')]], $handles));
        } catch (BrowserException $browserException) {
            throw $this->left($browserException);
        }
    }

    /**
     * The isolated world of the current document, made at the first call that needs it. Its DOM
     * is the one of the page; its globals, such as `requestAnimationFrame`, are its own.
     */
    private function isolatedWorld(): int
    {
        if ($this->isolatedWorld === null) {
            $result = $this->send('Page.createIsolatedWorld', ['frameId' => $this->id(), 'worldName' => self::ISOLATED_WORLD]);
            $id = $result['executionContextId'] ?? null;
            $this->isolatedWorld = is_int($id) ? $id : throw new BrowserException(sprintf('The browser made no isolated world in %s.', $this->url));
            $this->defined = [];
        }

        return $this->isolatedWorld;
    }

    /** The world where the page runs in a frame inside the page, once its document has one. */
    private function mainWorld(): int
    {
        $world = null;
        $timeout = Defaults::callTimeout();

        $this->waitUntil('The document of the frame', function () use (&$world): bool {
            $world = $this->frames->world((string) $this->id);

            return $world !== null;
        }, hrtime(true) + $timeout * 1_000_000, $timeout);

        return (int) $world;
    }

    /**
     * The point through the transform of the `iframe`: `DOM.getContentQuads` gives its content box
     * in the viewport of the frame that runs the session of the parent, which comes along.
     *
     * @param  mixed  $point  the answer of `OWNER_POINT`, with the size of the content box
     * @return array{float, float, self}
     */
    private function throughTransform(float $x, float $y, mixed $point): array
    {
        $parent = $this->parent;
        assert($parent instanceof self);
        $owner = $parent->send('DOM.getFrameOwner', ['frameId' => $this->id()]);
        $quad = self::at($parent->send('DOM.getContentQuads', ['backendNodeId' => $owner['backendNodeId'] ?? 0]), 'quads', '0');
        $number = static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;
        $corner = static fn (int $index): float => $number(is_array($quad) ? $quad[$index] ?? null : null);
        // The corners go clockwise from the top left; the point keeps its share of each edge.
        [$across, $down] = [$x / max($number(self::at($point, 'width')), 1.0), $y / max($number(self::at($point, 'height')), 1.0)];

        return [
            $corner(0) + $across * ($corner(2) - $corner(0)) + $down * ($corner(6) - $corner(0)),
            $corner(1) + $across * ($corner(3) - $corner(1)) + $down * ($corner(7) - $corner(1)),
            $parent->root(),
        ];
    }

    /**
     * The parent of each frame with a session of its own, from this one up.
     *
     * @return list<self>
     */
    private function aroundSessions(): array
    {
        $around = [];

        for ($frame = $this; $frame->parent instanceof self; $frame = $frame->parent) {
            if ($this->frames->ownsSession((string) $frame->id)) {
                $around[] = $frame->parent;
            }
        }

        return $around;
    }

    /** The frame that runs the session of this one: the main frame, or one of another site. */
    private function root(): self
    {
        $root = $this;

        while ($root->parent instanceof self && ! $this->frames->ownsSession((string) $root->id)) {
            $root = $root->parent;
        }

        return $root;
    }

    /**
     * As `_contentFrame()` in `dom.ts`: Chrome gives a `frameId` for `<html>`, `<object>` and `<embed>` too.
     *
     * @param  array<array-key, mixed>  $node  the answer of `DOM.describeNode`
     */
    private function contentFrameOf(array $node): ?self
    {
        return in_array(self::at($node, 'node', 'nodeName'), ['IFRAME', 'FRAME'], true) ? $this->frameOf($node) : null;
    }

    /** @param  array<array-key, mixed>  $node  the answer of `DOM.describeNode` */
    private function frameOf(array $node): ?self
    {
        $id = self::at($node, 'node', 'frameId');

        return is_string($id) ? $this->frames->frame($id) : null;
    }

    /**
     * Sends the call for the object of a handle. As `rewriteError()` of Playwright, the browser
     * rejects it only when the object is gone with its document.
     *
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     */
    private function sendFor(string $object, string $method, array $params = []): array
    {
        try {
            return $this->send($method, ['objectId' => $object, ...$params]);
        } catch (BrowserException $browserException) {
            throw $this->left($browserException);
        }
    }

    /**
     * Calls the function on the `iframe` of this frame, in the isolated world of the parent.
     *
     * @param  list<mixed>  $arguments
     */
    private function ownerCall(self $parent, string $function, array $arguments): mixed
    {
        $owner = $parent->send('DOM.getFrameOwner', ['frameId' => $this->id()]);
        $node = $parent->send('DOM.resolveNode', ['backendNodeId' => $owner['backendNodeId'] ?? 0, 'executionContextId' => $parent->isolatedWorld(), 'objectGroup' => self::HANDLES]);

        try {
            $result = $parent->send('Runtime.callFunctionOn', [
                'objectId' => self::at($node, 'object', 'objectId'),
                'functionDeclaration' => $function,
                'arguments' => array_map(static fn (mixed $argument): array => ['value' => $argument], $arguments),
                'returnByValue' => true,
            ]);
        } finally {
            $parent->send('Runtime.releaseObjectGroup', ['objectGroup' => self::HANDLES]);
        }

        return self::at($result, 'result', 'value');
    }

    /**
     * The value of an answer of `Runtime.evaluate` or `Runtime.callFunctionOn`, or the error that
     * the script threw.
     *
     * @param  array<array-key, mixed>  $result
     */
    private function value(array $result): mixed
    {
        return Script::remote($result, $this->url)['value'] ?? null;
    }

    /**
     * A handle of the node in a world of this frame, which must hold its document.
     *
     * @param  self  $from  the frame whose session gave the node
     */
    private function resolveNode(mixed $node, bool $isolated, self $from): string
    {
        // Without a world, Chrome takes the one where the page of the node runs.
        $world = match (true) {
            $isolated => $this->isolatedWorld(),
            $this->id === null => $this->frames->world($this->id()),
            default => $this->mainWorld(),
        };

        try {
            $object = $from->send('DOM.resolveNode', ['backendNodeId' => $node, ...($world === null ? [] : ['executionContextId' => $world])]);
        } catch (BrowserException $browserException) {
            throw new BrowserException(self::OTHER_DOCUMENT, previous: $browserException);
        }

        return Call::string(is_array($object['object'] ?? null) ? $object['object'] : [], 'objectId');
    }

    /**
     * A global lives as long as the world of its document: a navigation takes it, so
     * `isolatedWorld()` forgets every name and `call()` defines again on `is not defined`.
     */
    private function define(string $name, string $function): void
    {
        $this->evaluateRaw(sprintf('globalThis.%s = (%s); undefined', $name, trim($function)), isolated: true);
        $this->defined[$name] = true;
    }

    /**
     * The session of the frame: that of the page, of the frame of another site that holds it, or of
     * the frame itself.
     */
    private function session(string $what): Session
    {
        if ($this->id !== null) {
            return $this->frames->session($this->id) ?? throw new GoneException(sprintf('%s failed: the frame %s is detached.', $what, $this->url));
        }

        try {
            return $this->page->getSession();
        } catch (TargetDestroyed) {
            throw $this->closed($what);
        }
    }

    private function main(): CdpFrame
    {
        try {
            return $this->page->getFrameManager()->getMainFrame();
        } catch (TargetDestroyed) {
            throw $this->closed('Reading the frame');
        }
    }

    private function closed(string $what): GoneException
    {
        return new GoneException(sprintf('%s failed: the page %s is closed. A page closes by `close()`, at the end of its test, at a restart of the browser with other flags, or by itself.', $what, $this->url));
    }
}
