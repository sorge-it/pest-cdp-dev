<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\TargetDestroyed;
use HeadlessChromium\Frame as CdpFrame;
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The main frame of a page, as the `Frame` of Playwright: its calls, its navigations, and the
 * isolated world that Playwright calls the utility context. A call or a wait fails at once when
 * the page is closed or crashed.
 *
 * @internal
 */
final class Frame
{
    /**
     * The options of Playwright's `page.goto()` that this frame knows.
     */
    public const array GOTO_OPTIONS = ['referer', 'timeout', 'waitUntil'];

    /**
     * The load states of Playwright and the lifecycle events of Chrome that mark them.
     */
    private const array LOAD_STATES = [
        'load' => 'load',
        'domcontentloaded' => 'DOMContentLoaded',
        'networkidle' => 'networkIdle',
    ];

    /**
     * The URL of the last navigation, which the messages name: of `goto()`, or of the entry of
     * the history that `back()` or `forward()` goes to.
     */
    private string $url = 'about:blank';

    private bool $crashed = false;

    /**
     * See `documents()`.
     */
    private int $documents = 0;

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
     * Needs `Runtime.enable`, which chrome-php sends.
     */
    public function __construct(private readonly CdpPage $page)
    {
        $this->page->getSession()->on('method:Runtime.executionContextsCleared', function (): void {
            $this->isolatedWorld = null;
        });
    }

    public function url(): string
    {
        return $this->url;
    }

    /**
     * The page crashed: from now on each call and each wait fails at once.
     */
    public function markCrashed(): void
    {
        $this->crashed = true;
    }

    /**
     * Opens the URL and waits for `load` of the document the page ends on, also after a redirect
     * by script. One timeout covers the navigation and the wait.
     *
     * @param  array<string, mixed>  $options  `waitUntil`, `timeout` and `referer` of Playwright
     */
    public function goto(string $url, array $options = []): void
    {
        foreach (array_keys($options) as $option) {
            if (! in_array($option, self::GOTO_OPTIONS, true)) {
                throw NotImplementedException::option($option, 'goto()');
            }
        }

        $waitUntil = $options['waitUntil'] ?? 'load';

        if ($waitUntil !== 'commit' && (! is_string($waitUntil) || ! isset(self::LOAD_STATES[$waitUntil]))) {
            throw new BrowserException(sprintf('waitUntil: expected one of (load|domcontentloaded|networkidle|commit), got %s.', is_string($waitUntil) ? $waitUntil : get_debug_type($waitUntil)));
        }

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

        $this->navigation(sprintf('The event `%s`', $waitUntil), $waitUntil === 'commit' ? null : self::LOAD_STATES[$waitUntil], $timeout, fn (int $timeout): ?string => $this->navigate($url, is_string($referer) ? $referer : null, $timeout));
    }

    public function reload(): void
    {
        $this->navigation('The event `load` after the reload', 'load', Defaults::callTimeout(), function (int $timeout): false {
            $this->send('Page.reload', [], $timeout);

            // The answer of a reload has no loader: the next new document is its own.
            return false;
        });
    }

    /**
     * Goes to the entry before the current one in the history; see `go()`.
     */
    public function back(): void
    {
        $this->go(-1, 'back()');
    }

    /**
     * Goes to the entry after the current one in the history; see `go()`.
     */
    public function forward(): void
    {
        $this->go(1, 'forward()');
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
     * Returns at once when the page has reached the state, as in Playwright.
     */
    public function waitForLoadState(string $state): void
    {
        $event = self::LOAD_STATES[$state] ?? throw new BrowserException(sprintf('state: expected one of (load|domcontentloaded|networkidle), got %s.', $state));
        $timeout = Defaults::callTimeout();
        $main = $this->main();

        $this->waitUntil(sprintf('The event `%s`', $state), static fn (): bool => array_key_exists($event, $main->getLifeCycle()), hrtime(true) + $timeout * 1_000_000, $timeout);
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
        $connection = $this->session('A wait')->getConnection();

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
     * Calls the function in the isolated world: it sees the elements of the page, not its
     * globals. The function goes there once per document; a call sends its name and arguments.
     *
     * @param  list<mixed>  $arguments
     */
    public function call(string $function, array $arguments = []): mixed
    {
        $encoded = array_map(static fn (mixed $argument): string => json_encode($argument, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $arguments);
        $name = '__pest_browser_cdp_'.hash('xxh3', $function);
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
     * @param  bool  $isolated  in the isolated world of the current document, else where the page runs
     */
    public function evaluateRaw(string $expression, bool $isolated = false): mixed
    {
        $params = [
            'expression' => $expression,
            'awaitPromise' => true,
            'returnByValue' => true,
            'userGesture' => true,
        ];

        if (! $isolated) {
            $result = $this->send('Runtime.evaluate', $params);
        } else {
            try {
                $result = $this->send('Runtime.evaluate', [...$params, 'contextId' => $this->isolatedWorld()]);
            } catch (BrowserException $browserException) {
                // A new document came before its event: the world is gone and the call did not run.
                if (! str_contains($browserException->getMessage(), 'Cannot find context with specified id')) {
                    throw $browserException;
                }

                $this->isolatedWorld = null;
                $result = $this->send('Runtime.evaluate', [...$params, 'contextId' => $this->isolatedWorld()]);
            }
        }

        $exception = $result['exceptionDetails'] ?? null;

        if (is_array($exception)) {
            throw new BrowserException(sprintf('The script failed on %s: %s', $this->url, $this->thrown($exception)));
        }

        $remote = $result['result'] ?? null;

        return is_array($remote) ? ($remote['value'] ?? null) : null;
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
     * Goes to the entry of the history at the offset from the current one, as `_go()` of
     * Playwright: without the entry, it returns at once, as Playwright returns null. Then it waits
     * as `goBack()` and `goForward()` of Playwright, for the first navigation of the frame: a new
     * document waits for its `load`, and a step within the document, such as to another fragment
     * or an entry of `pushState()`, waits only while the document has no `load` yet. A step of a
     * frame inside the page, such as an `iframe` that went to another URL, ends when that frame
     * has navigated. One timeout covers the read of the history, the step and the wait.
     */
    private function go(int $delta, string $call): void
    {
        $what = sprintf('The event `load` after %s', $call);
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
        $this->url = $entry['url'];

        $this->navigation($what, 'load', $timeout, function () use ($what, $id, $timeout, $deadline): false {
            $this->sendWithin($what, 'Page.navigateToHistoryEntry', ['entryId' => $id], $timeout, $deadline);

            // The answer names no loader: the next new document is its own.
            return false;
        }, $entry['url'], $deadline);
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
     * Starts the navigation and waits for the event of the new document or of the one a script
     * redirects to. Events of earlier documents do not count, also when late.
     *
     * @param  string|null  $event  a lifecycle event of Chrome; null waits for nothing
     * @param  int  $timeout  milliseconds, for the message and for the deadline when none is given
     * @param  Closure(int): (string|false|null)  $start  sends the navigation within the timeout, and gives the loader of its document, false for the next new document, or null for a navigation within the document
     * @param  string|null  $entry  the URL of the entry, for a step in the history; see `go()`
     * @param  int|null  $deadline  of `hrtime(true)`, when an earlier call took part of the timeout
     */
    private function navigation(string $what, ?string $event, int $timeout, Closure $start, ?string $entry = null, ?int $deadline = null): void
    {
        $deadline ??= hrtime(true) + $timeout * 1_000_000;
        $session = $this->session($what);
        $main = $this->main();
        $frameId = $main->getFrameId();
        $events = [];
        // The listeners set these flags; the frames are those inside the page that the step moves.
        /** @var bool $answered */
        $answered = false;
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
        // As Playwright, the first navigation counts: one within the document after an `init`
        // belongs to the new document. It counts only after the answer to the step and with the
        // URL of the entry, so a `replaceState()` of the page before the step does not end the
        // wait for a new document.
        $within = static function (array $params) use (&$events, &$answered, &$sameDocument, &$frames, &$framed, $frameId, $entry): void {
            $id = $params['frameId'] ?? null;

            if ($id !== $frameId) {
                $framed = $framed || (is_string($id) && isset($frames[$id]));

                return;
            }

            if ($answered && ($params['url'] ?? null) === $entry && ! in_array('init', array_column($events, 0), true)) {
                $sameDocument = true;
            }
        };
        // A step that a frame inside the page takes: the main frame gets no event for it.
        $starting = static function (array $params) use (&$frames, $frameId): void {
            $id = $params['frameId'] ?? null;
            $type = $params['navigationType'] ?? null;

            if (is_string($id) && $id !== $frameId && is_string($type) && str_starts_with($type, 'history')) {
                $frames[$id] = true;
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

        // Reads the events that have arrived, so the listeners start after them.
        $this->waitUntil($what, static fn (): bool => true, $deadline, $timeout);
        $session->on('method:Page.lifecycleEvent', $lifecycle);

        if ($entry !== null) {
            $session->on('method:Page.navigatedWithinDocument', $within);
            $session->on('method:Page.frameStartedNavigating', $starting);
            $session->on('method:Page.frameNavigated', $navigated);
        }

        try {
            $loader = $start($timeout);
            $answered = true;

            if ($loader !== null && $event !== null) {
                $newDocument = false;
                $this->waitUntil($what, static function () use (&$events, &$sameDocument, &$restored, &$framed, &$newDocument, $loader, $event, $main): bool {
                    $newDocument = $restored || self::reached($events, $loader, $event);

                    return $newDocument || $framed || ($sameDocument && array_key_exists($event, $main->getLifeCycle()));
                }, $deadline, $timeout);

                $this->documents += $newDocument ? 1 : 0;
            }
        } finally {
            $session->removeListener('method:Page.lifecycleEvent', $lifecycle);
            $session->removeListener('method:Page.navigatedWithinDocument', $within);
            $session->removeListener('method:Page.frameStartedNavigating', $starting);
            $session->removeListener('method:Page.frameNavigated', $navigated);
        }
    }

    /**
     * @return string|null the loader of the navigation; null for one inside the document, which has none
     */
    private function navigate(string $url, ?string $referer, int $timeout): ?string
    {
        try {
            $result = $this->send('Page.navigate', ['url' => $url, ...($referer === null ? [] : ['referrer' => $referer])], $timeout);
        } catch (TimeoutException $timeoutException) {
            throw TimeoutException::waiting('The navigation', $url, $timeout, $timeoutException);
        }

        $error = $result['errorText'] ?? null;

        if (is_string($error) && $error !== '') {
            throw new BrowserException(sprintf('%s at %s', $error, $url));
        }

        return is_string($result['loaderId'] ?? null) ? $result['loaderId'] : null;
    }

    /**
     * Why no answer and no event can come any more, as Playwright names it.
     */
    private function broken(): ?string
    {
        try {
            $this->page->assertNotClosed();
        } catch (TargetDestroyed) {
            return sprintf('the page %s is closed', $this->url);
        }

        return $this->crashed ? sprintf('the page %s crashed', $this->url) : null;
    }

    /**
     * The isolated world of the current document, made at the first call that needs it. Its DOM
     * is the one of the page; its globals, such as `requestAnimationFrame`, are its own.
     */
    private function isolatedWorld(): int
    {
        if ($this->isolatedWorld === null) {
            $result = $this->send('Page.createIsolatedWorld', ['frameId' => $this->main()->getFrameId(), 'worldName' => '__pest_browser_cdp']);
            $id = $result['executionContextId'] ?? null;
            $this->isolatedWorld = is_int($id) ? $id : throw new BrowserException(sprintf('The browser made no isolated world in %s.', $this->url));
            $this->defined = [];
        }

        return $this->isolatedWorld;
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
     * @param  array<array-key, mixed>  $details  `exceptionDetails` of CDP
     */
    private function thrown(array $details): string
    {
        $exception = $details['exception'] ?? null;

        if (is_array($exception) && is_string($exception['description'] ?? null)) {
            return $exception['description'];
        }

        if (is_array($exception) && array_key_exists('value', $exception)) {
            return 'Uncaught '.json_encode($exception['value'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return is_string($details['text'] ?? null) ? $details['text'] : 'Uncaught';
    }

    private function session(string $what): Session
    {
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
        return new GoneException(sprintf('%s failed: the page %s is closed. A page closes at the end of its test, at a restart of the browser with other flags, or by itself.', $what, $this->url));
    }
}
