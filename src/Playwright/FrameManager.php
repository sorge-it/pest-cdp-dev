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
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The frames of a tab, as Playwright knows them: parent, session, lifecycle, URL and main world. A
 * frame of another site runs in a process of its own, an OOPIF, with a session of its own and the
 * emulation of the page.
 *
 * @internal
 */
final class FrameManager
{
    /**
     * As `Target.setAutoAttach` of Playwright: Chrome holds a new worker of the page until it may
     * run, also outside the filter, and the script of a service worker until the page detaches.
     */
    public const array AUTO_ATTACH = ['autoAttach' => true, 'waitForDebuggerOnStart' => true, 'flatten' => true, 'filter' => [['type' => 'iframe', 'exclude' => false], ['type' => 'worker', 'exclude' => false], ['type' => 'service_worker', 'exclude' => false]]];

    /** The events of this class itself: a dedicated worker with its `session` and its `url`, and its end with the `sessionId`. */
    public const string WORKER_STARTED = 'worker';

    public const string WORKER_ENDED = 'workerEnded';

    /** The same for a dedicated worker, which can start workers of its own. */
    private const array WORKER_ATTACH = ['autoAttach' => true, 'waitForDebuggerOnStart' => true, 'flatten' => true, 'filter' => [['type' => 'worker', 'exclude' => false]]];

    /**
     * The events of a navigation that a wait of `Frame` or of an action reads, and those that
     * `PageLog` and `PageEvents` read, from every session of the tab.
     */
    private const array RELAYED = ['Page.fileChooserOpened', 'Page.lifecycleEvent', 'Page.frameRequestedNavigation', 'Page.frameStartedNavigating', 'Page.frameNavigated', 'Page.navigatedWithinDocument', 'Page.frameStoppedLoading', 'Network.loadingFailed', 'Log.entryAdded', ...self::LOGGED];

    /** The console and the errors, which a dedicated worker has too. */
    private const array LOGGED = ['Runtime.consoleAPICalled', 'Runtime.exceptionThrown'];

    private readonly Frame $main;

    /**
     * The id of the main frame, which is the id of the target of the tab: known also after the tab
     * is gone, so a late event reads no closed page.
     */
    private readonly string $mainId;

    /**
     * The parent of each frame inside the page, by the id of the frame.
     *
     * @var array<string, string>
     */
    private array $parents = [];

    /**
     * The session of each frame of another site, by the id of the frame.
     *
     * @var array<string, Session>
     */
    private array $sessions = [];

    /**
     * The lifecycle events of the current document of each frame inside the page.
     *
     * @var array<string, array<string, true>>
     */
    private array $lifecycles = [];

    /** @var array<string, string> */
    private array $urls = [];

    /** @var array<string, string> the attribute `name` of each frame by its id */
    private array $names = [];

    /**
     * The loader and the URL of the document that each frame waits for until its commit, as
     * `pendingDocument()` of Playwright, by the id of the frame.
     *
     * @var array<string, array{string, string}>
     */
    private array $pending = [];

    /**
     * Where the test sent a navigation, and the answer of Chrome, by the loader that it left.
     *
     * @var array<string, array{string, array<array-key, mixed>|null}>
     */
    private array $redirects = [];

    /**
     * The session and the id of the main world of each frame inside the page.
     *
     * @var array<string, array{string, int}>
     */
    private array $worlds = [];

    /**
     * The name of the last world where the page runs in each frame, by the id of the frame; Chrome
     * gives a name to one world only, also in another process.
     *
     * @var array<string, string>
     */
    private array $documents = [];

    /** @var array<string, Frame> */
    private array $frames = [];

    /**
     * The number of each frame inside the page, from 1 in the order they came, as `seq` of Playwright,
     * by the id of the frame.
     *
     * @var array<string, int>
     */
    private array $numbers = [];

    /** The number of the frame that came last. */
    private int $last = 0;

    /** @var array<string, list<Closure(array<array-key, mixed>): void>> */
    private array $listeners = [];

    /**
     * The session of each dedicated worker, by its id.
     *
     * @var array<string, Session>
     */
    private array $workers = [];

    /**
     * The id of the session that attached each session of a frame of another site or of a worker,
     * by its id: the sessions under a session go with it, as `FrameSession.dispose()`.
     *
     * @var array<string, string>
     */
    private array $parentSessions = [];

    /**
     * @param  Closure(Session): list<array{0: string, 1: array<string, mixed>, 2?: (Closure(array<array-key, mixed>|null): void)|null}>  $setup  sets up the session of a frame of another site, and gives the calls of its network and emulation, each with what takes its answer, if any
     * @param  Closure(Session): list<array{string, array<string, mixed>}>  $workerSetup  the same for a dedicated worker
     */
    public function __construct(private readonly CdpPage $page, private readonly Closure $setup, private readonly Closure $workerSetup)
    {
        $this->main = new Frame($page, $this);
        $session = $page->getSession();
        $this->mainId = $session->getTargetId();
        $this->listen($session);
        // The frames of another site go with the tab, so their sessions read no event after it.
        $session->on('destroyed', function (): void {
            foreach ([...$this->sessions, ...$this->workers] as $child) {
                $child->destroy();
            }

            $this->sessions = [];
            $this->workers = [];
            $this->parentSessions = [];
        });
    }

    public function main(): Frame
    {
        return $this->main;
    }

    /** The frame of the id, or null for a frame that the page does not hold. */
    public function frame(string $id): ?Frame
    {
        if ($id === $this->mainId) {
            return $this->main;
        }

        $parent = isset($this->parents[$id]) ? $this->frame($this->parents[$id]) : null;

        if (! $parent instanceof Frame) {
            return null;
        }

        return $this->frames[$id] ??= new Frame($this->page, $this, $id, $parent, $this->urls[$id] ?? 'about:blank');
    }

    /** The number of the frame inside the page; 0 for one that the page does not hold. */
    public function number(string $id): int
    {
        return $this->numbers[$id] ?? 0;
    }

    /** The frame of the number, or null for one that the page does not hold; 0 is the main frame. */
    public function numbered(int $number): ?Frame
    {
        $id = $number === 0 ? $this->mainId : array_search($number, $this->numbers, true);

        return is_string($id) ? $this->frame($id) : null;
    }

    /**
     * The main frame and each frame inside the page.
     *
     * @return list<Frame>
     */
    public function all(): array
    {
        return [$this->main, ...array_values(array_filter(array_map($this->frame(...), array_keys($this->parents))))];
    }

    /**
     * The frame and each frame inside it.
     *
     * @return list<Frame>
     */
    public function inside(Frame $frame): array
    {
        $id = $frame->id();

        return array_values(array_filter($this->all(), fn (Frame $each): bool => $this->under($each->id(), $id)));
    }

    /**
     * The session of a frame inside the page: its own for a frame of another site, else that of its
     * parent. Null for a frame that the page does not hold.
     */
    public function session(string $id): ?Session
    {
        $owner = $this->owner($id);

        return match ($owner) {
            null => null,
            $this->mainId => $this->page->getSession(),
            default => $this->sessions[$owner],
        };
    }

    /**
     * The lifecycle events of the current document of a frame inside the page.
     *
     * @return array<string, true>
     */
    public function lifecycle(string $id): array
    {
        return $this->lifecycles[$id] ?? [];
    }

    /** The URL that the frame last committed, or null before its first. */
    public function url(string $id): ?string
    {
        return $this->urls[$id] ?? null;
    }

    /** The attribute `name` of the frame at its last commit, or an empty text. */
    public function name(string $id): string
    {
        return $this->names[$id] ?? '';
    }

    /** The URL that the frame opens with the loader, or null if it waits for no document of it. */
    public function pending(string $id, string $loader): ?string
    {
        [$pending, $url] = $this->pending[$id] ?? [null, null];

        return $pending === $loader ? $url : null;
    }

    /** Sends the navigation of the loader to another URL, as `redirectNavigation()`. */
    public function redirect(string $id, string $loader, string $url, ?string $referer): void
    {
        $session = $this->page->getSession();
        $connection = $session->getConnection();
        assert($connection instanceof Connection);
        $this->redirects[$loader] = [$url, null];
        $connection->sendWithCallback($session, new Message('Page.navigate', ['url' => $url, 'referrerPolicy' => 'unsafeUrl', ...($referer === null ? [] : ['referrer' => $referer]), 'frameId' => $id]), function (?array $answer) use ($loader, $url): void {
            $this->redirects[$loader] = [$url, $answer ?? []];
        });
    }

    /** The URL that the test sent the navigation of the loader to; null for one that it left alone. */
    public function redirected(string $loader): ?string
    {
        return $this->redirects[$loader][0] ?? null;
    }

    /** @return array<array-key, mixed>|null the answer of Chrome to `redirect()` once it is here, empty for an error */
    public function redirectAnswer(string $loader): ?array
    {
        return $this->redirects[$loader][1] ?? null;
    }

    /** The id of the main world of a frame inside the page, or null while it has none. */
    public function world(string $id): ?int
    {
        return $this->worlds[$id][1] ?? null;
    }

    /**
     * The name of the last document of the frame, which no other document of the browser has; null for
     * the first empty one of the tab.
     *
     * @param  string  $id  empty for the main frame
     */
    public function document(string $id): ?string
    {
        return $this->documents[$id === '' ? $this->mainId : $id] ?? null;
    }

    /** Whether the frame runs in a process of its own, with a session of its own. */
    public function ownsSession(string $id): bool
    {
        return isset($this->sessions[$id]);
    }

    /**
     * The session of each frame of another site.
     *
     * @return list<Session>
     */
    public function sessions(): array
    {
        return array_values($this->sessions);
    }

    /**
     * The session of each dedicated worker of the tab.
     *
     * @return list<Session>
     */
    public function workers(): array
    {
        return array_values($this->workers);
    }

    /**
     * Runs the action, then waits as `waitForSignalsCreatedBy()` until a navigation of the main
     * frame that it requested has committed or stopped. Meanwhile the app server answers the page,
     * so a form post has reached the app when the action returns.
     *
     * @template T
     *
     * @param  bool  $waitAfter  false for an action with `noWaitAfter`, which only runs
     * @param  int  $deadline  of `hrtime(true)`, that of the action
     * @param  int  $timeout  milliseconds of the action, for the message
     * @param  Closure(): T  $action
     * @return T
     */
    public function waitForSignalsCreatedBy(bool $waitAfter, string $what, int $deadline, int $timeout, Closure $action): mixed
    {
        if (! $waitAfter) {
            return $action();
        }

        // Whether the main frame has a navigation that the action requested and that has not ended.
        /** @var bool $pending */
        $pending = false;
        // As `_onFrameRequestedNavigation()`: a navigation in a new tab, or a download, is not one of
        // this frame.
        $requested = function (array $params) use (&$pending): void {
            $pending = $pending || (($params['frameId'] ?? null) === $this->mainId && ($params['disposition'] ?? null) === 'currentTab');
        };
        // As `InternalNavigation` of Playwright: the commit, a navigation within the document, or
        // the end of a navigation without a commit ends the wait.
        $ended = function (array $params) use (&$pending): void {
            $pending = $pending && ($params['frameId'] ?? null) !== $this->mainId;
        };
        $committed = static function (array $params) use ($ended): void {
            $ended(is_array($params['frame'] ?? null) ? ['frameId' => $params['frame']['id'] ?? null] : []);
        };
        $listeners = ['Page.frameRequestedNavigation' => $requested, 'Page.frameNavigated' => $committed, 'Page.navigatedWithinDocument' => $ended, 'Page.frameStoppedLoading' => $ended];
        // Reads the events that have arrived, so the listeners start after them.
        $this->main->waitUntil($what, static fn (): bool => true, $deadline, $timeout);

        foreach ($listeners as $method => $listener) {
            $this->on($method, $listener);
        }

        try {
            try {
                $result = $action();

                try {
                    // As `inputActionEpilogue()`: its answer comes after each event of the input.
                    $this->main->send('Page.enable', [], max(1, intdiv($deadline - hrtime(true), 1_000_000)));
                    $this->main->waitUntil($what, static function () use (&$pending): bool {
                        return ! $pending;
                    }, $deadline, $timeout);
                } catch (GoneException) {
                    // As Playwright: the wait ends with the page, and the next call names why.
                }
            } catch (TimeoutException $timeoutException) {
                // Chromium holds a call to the document of a navigation until its commit, in the
                // action and in its epilogue, so either names the wait for the commit.
                throw $pending ? TimeoutException::waiting($what, $this->main->url(), $timeout, $timeoutException) : $timeoutException;
            }

            return $result;
        } finally {
            foreach ($listeners as $method => $listener) {
                $this->off($method, $listener);
            }
        }
    }

    /**
     * Calls the listener with the params of each event of the method, from every session of the tab.
     * `Page.frameAttached` and `Page.frameDetached` come once for each frame, also for one that goes
     * with the document around it.
     *
     * @param  Closure(array<array-key, mixed>): void  $listener
     */
    public function on(string $method, Closure $listener): void
    {
        $this->listeners[$method][] = $listener;
    }

    /** @param  Closure(array<array-key, mixed>): void  $listener */
    public function off(string $method, Closure $listener): void
    {
        $this->listeners[$method] = array_values(array_filter($this->listeners[$method] ?? [], static fn (Closure $each): bool => $each !== $listener));
    }

    /** Reads the events of the session that tell the frames, their documents and their worlds. */
    private function listen(Session $session): void
    {
        $id = $session->getSessionId();
        $target = $session->getTargetId();
        $session->on('method:Page.frameAttached', function (array $params): void {
            $frame = Call::string($params, 'frameId');
            $isNew = ! isset($this->parents[$frame]);
            $this->parents[$frame] = Call::string($params, 'parentFrameId');
            $this->numbers[$frame] ??= ++$this->last;

            if ($isNew) {
                $this->tell('Page.frameAttached', $params);
            }
        });
        // As Playwright: a frame that moves to a process of its own is swapped, not gone.
        $session->on('method:Page.frameDetached', function (array $params): void {
            $frame = Call::string($params, 'frameId');

            if (($params['reason'] ?? null) !== 'swap') {
                $this->remove($frame);
            }
        });
        $session->on('method:Page.frameStartedNavigating', function (array $params): void {
            if (! in_array($params['navigationType'] ?? null, ['sameDocument', 'historySameDocument'], true)) {
                $this->pending[Call::string($params, 'frameId')] = [Call::string($params, 'loaderId'), Call::string($params, 'url')];
            }
        });
        $session->on('method:Page.lifecycleEvent', function (array $params): void {
            $frame = Call::string($params, 'frameId');
            $name = Call::string($params, 'name');

            if ($name === 'init') {
                $this->lifecycles[$frame] = [];
            }

            $this->lifecycles[$frame][$name] = true;
        });
        $session->on('method:Page.frameNavigated', function (array $params): void {
            $frame = is_array($params['frame'] ?? null) ? $params['frame'] : [];
            $fragment = $frame['urlFragment'] ?? null;
            $id = Call::string($frame, 'id');
            // As Playwright: Chrome does not tell the end of each frame of the document before.
            $this->removeChildren($id);
            $this->urls[$id] = Call::string($frame, 'url').(is_string($fragment) ? $fragment : '');
            $this->names[$id] = is_string($frame['name'] ?? null) ? $frame['name'] : '';

            // The error page of an earlier navigation leaves a later one that has started.
            if ($this->pending($id, Call::string($frame, 'loaderId')) !== null) {
                unset($this->pending[$id]);
            }
        });
        $session->on('method:Page.navigatedWithinDocument', function (array $params): void {
            $this->urls[Call::string($params, 'frameId')] = Call::string($params, 'url');
        });
        $session->on('method:Runtime.executionContextCreated', function (array $params) use ($id): void {
            $context = is_array($params['context'] ?? null) ? $params['context'] : [];
            $data = is_array($context['auxData'] ?? null) ? $context['auxData'] : [];

            if (($data['isDefault'] ?? null) === true && is_string($data['frameId'] ?? null) && is_int($context['id'] ?? null)) {
                $this->worlds[$data['frameId']] = [$id, $context['id']];
                $this->documents[$data['frameId']] = Call::string($context, 'uniqueId');
            }
        });
        $session->on('method:Runtime.executionContextDestroyed', function (array $params) use ($id, $target): void {
            $context = $params['executionContextId'] ?? null;
            $this->worlds = array_filter($this->worlds, static fn (array $world): bool => $world !== [$id, $context]);
            $this->forgetWorlds(fn (string $frame): bool => $this->owner($frame) === $target, is_int($context) ? $context : null);
        });
        $session->on('method:Runtime.executionContextsCleared', function () use ($id, $target): void {
            $this->worlds = array_filter($this->worlds, static fn (array $world): bool => $world[0] !== $id);
            $this->forgetWorlds(fn (string $frame): bool => $this->owner($frame) === $target);
        });
        // A report of `InitScript` names the frame whose main world called the binding.
        $session->on('method:Runtime.bindingCalled', function (array $params) use ($id): void {
            $frame = $this->frameOfWorld($id, $params['executionContextId'] ?? null);

            if ($frame !== null) {
                $this->tell('Runtime.bindingCalled', [...$params, 'frameId' => $frame]);
            }
        });
        $session->on('method:Target.attachedToTarget', function (array $params) use ($session): void {
            $this->attached($session, $params);
        });
        $session->on('method:Target.detachedFromTarget', function (array $params): void {
            $this->detached(Call::string($params, 'sessionId'));
        });

        $this->relay($session, self::RELAYED);
    }

    /**
     * Calls the listeners of `on()` with each event of the methods in the session.
     *
     * @param  list<string>  $methods
     */
    private function relay(Session $session, array $methods): void
    {
        foreach ($methods as $method) {
            $session->on('method:'.$method, function (array $params) use ($session, $method): void {
                if ($method === 'Runtime.consoleAPICalled') {
                    $params['frameId'] = $this->frameOfWorld($session->getSessionId(), $params['executionContextId'] ?? null);
                    $params['sessionId'] = $session->getSessionId();
                }

                $this->tell($method, $params);
            });
        }
    }

    /** @param  array<array-key, mixed>  $params */
    private function tell(string $method, array $params): void
    {
        foreach ($this->listeners[$method] ?? [] as $listener) {
            $listener($params);
        }
    }

    /** The frame whose page runs in the world of the session; null for any other world, such as that of a worker. */
    private function frameOfWorld(string $session, mixed $context): ?string
    {
        $frame = array_search([$session, $context], $this->worlds, true);

        // chrome-php sends `Runtime.enable` before this class reads events, so the world of the first
        // empty document of the tab is not known.
        return match (true) {
            is_string($frame) => $frame,
            $session === $this->page->getSession()->getSessionId() && ! isset($this->worlds[$this->mainId]) => $this->mainId,
            default => null,
        };
    }

    /** The frame is gone, and each frame inside it, as `_removeFramesRecursively()` of Playwright. */
    private function remove(string $frame): void
    {
        $this->removeChildren($frame);

        if (isset($this->parents[$frame])) {
            $this->tell('Page.frameDetached', ['frameId' => $frame]);
        }

        unset($this->parents[$frame], $this->lifecycles[$frame], $this->urls[$frame], $this->names[$frame], $this->pending[$frame], $this->worlds[$frame], $this->documents[$frame], $this->frames[$frame], $this->numbers[$frame]);
    }

    private function removeChildren(string $frame): void
    {
        foreach (array_keys($this->parents, $frame, true) as $child) {
            $this->remove($child);
        }
    }

    /**
     * A frame of another site that waits after its attach: it gets the domains, the network and the
     * emulation of the page and the attach of its own frames of another site, then it runs.
     *
     * @param  array<array-key, mixed>  $params  of `Target.attachedToTarget`
     */
    private function attached(Session $parent, array $params): void
    {
        $connection = $parent->getConnection();
        assert($connection instanceof Connection);
        $info = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];
        $target = Call::string($info, 'targetId');

        if (($info['type'] ?? null) === 'service_worker') {
            // `ServiceWorkers` reads its network before it lets the worker run.
            $connection->sendWithoutAnswer($parent, new Message('Target.detachFromTarget', ['sessionId' => Call::string($params, 'sessionId')]));

            return;
        }

        $session = $connection->createSession($target, Call::string($params, 'sessionId'));
        $this->parentSessions[$session->getSessionId()] = $parent->getSessionId();

        if (($info['type'] ?? null) === 'worker') {
            $this->worker($connection, $session, Call::string($info, 'url'));

            return;
        }

        $this->sessions[$target] = $session;
        $this->forgetWorlds(fn (string $frame): bool => $this->under($frame, $target));
        $this->listen($session);

        $calls = [
            ['Page.enable', []],
            ['Page.setLifecycleEventsEnabled', ['enabled' => true]],
            ['Runtime.enable', []],
            ['Log.enable', []],
            ['Target.setAutoAttach', self::AUTO_ATTACH],
            ...($this->setup)($session),
            ['Runtime.runIfWaitingForDebugger', []],
        ];

        foreach ($calls as $call) {
            $message = new Message($call[0], $call[1]);
            isset($call[2]) ? $connection->sendWithCallback($session, $message, $call[2]) : $connection->sendWithoutAnswer($session, $message);
        }
    }

    /**
     * A dedicated worker that waits after its attach, as `_initializeWorker()`: it tells its console
     * and its errors, gets the network of the page, runs, and attaches its own workers.
     */
    private function worker(Connection $connection, Session $session, string $url): void
    {
        $this->workers[$session->getSessionId()] = $session;
        // Before its first call, so no event of the worker comes too early.
        $this->tell(self::WORKER_STARTED, ['session' => $session, 'url' => $url]);
        $session->on('method:Target.attachedToTarget', function (array $params) use ($session): void {
            $this->attached($session, $params);
        });
        $session->on('method:Target.detachedFromTarget', function (array $params): void {
            $this->detached(Call::string($params, 'sessionId'));
        });

        $this->relay($session, self::LOGGED);

        foreach ([['Runtime.enable', []], ...($this->workerSetup)($session), ['Runtime.runIfWaitingForDebugger', []], ['Target.setAutoAttach', self::WORKER_ATTACH]] as [$method, $arguments]) {
            $connection->sendWithoutAnswer($session, new Message($method, $arguments));
        }
    }

    /**
     * A frame of another site that left its process, as at its removal: it is gone, or runs in the
     * process of its parent again. A worker that ends is gone. The sessions under it go too: Chrome
     * does not tell their end when the frame comes back to the process of its parent.
     */
    private function detached(string $sessionId): void
    {
        foreach (array_keys($this->parentSessions, $sessionId, true) as $child) {
            $this->detached($child);
        }

        unset($this->parentSessions[$sessionId]);

        if (isset($this->workers[$sessionId])) {
            $this->workers[$sessionId]->destroy();
            unset($this->workers[$sessionId]);
            $this->tell(self::WORKER_ENDED, ['sessionId' => $sessionId]);

            return;
        }

        foreach ($this->sessions as $target => $session) {
            if ($session->getSessionId() === $sessionId) {
                unset($this->sessions[$target]);
                $session->destroy();
                // The worlds of the session went with it; the frame gets new ones in its parent.
                $this->worlds = array_filter($this->worlds, static fn (array $world): bool => $world[0] !== $sessionId);
                $this->forgetWorlds(fn (string $frame): bool => $this->under($frame, $target));
            }
        }
    }

    /**
     * Each frame of the test forgets its isolated world, or the one of the context.
     *
     * @param  Closure(string): bool  $test
     */
    private function forgetWorlds(Closure $test, ?int $context = null): void
    {
        foreach ($this->frames as $id => $frame) {
            if ($test($id)) {
                $frame->forgetWorld($context);
            }
        }
    }

    /**
     * The frame whose session the frame uses: the main frame, or a frame of another site. Null for a
     * frame that the page does not hold.
     */
    private function owner(string $id): ?string
    {
        // A removed frame of another site may keep its session a moment longer than its parent.
        for (; $id !== $this->mainId; $id = $this->parents[$id]) {
            if (! isset($this->parents[$id])) {
                return null;
            }

            if (isset($this->sessions[$id])) {
                return $id;
            }
        }

        return $id;
    }

    /** Whether the frame is the other frame or inside it. */
    private function under(string $frame, string $other): bool
    {
        for ($id = $frame; $id !== $other; $id = $this->parents[$id]) {
            if (! isset($this->parents[$id])) {
                return false;
            }
        }

        return true;
    }
}
