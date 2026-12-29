<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use WeakMap;

/**
 * The service workers of a browser, as `CRServiceWorker` of Playwright 1.65.1: each waits after its
 * start, gets the network of its context, then runs, also again after Chrome restarts it.
 *
 * @internal
 */
final class ServiceWorkers
{
    /** As the browser session of Playwright, for service workers only: a page attaches on its own. */
    public const array AUTO_ATTACH = ['autoAttach' => true, 'waitForDebuggerOnStart' => true, 'flatten' => true, 'filter' => [['type' => 'service_worker', 'exclude' => false]]];

    /** @var WeakMap<Chrome, self>|null */
    private static ?WeakMap $browsers = null;

    /** @var array<string, Context> */
    private array $contexts = [];

    /**
     * The session of each service worker and the id of its context, by the id of the session.
     *
     * @var array<string, array{Session, string}>
     */
    private array $sessions = [];

    /** @var array<string, WorkerThread> those of an open context, by the id of their session */
    private array $workers = [];

    private function __construct(private readonly Connection $connection) {}

    /** The service workers of the browser; the first call lets each attach. */
    public static function of(Chrome $chrome): self
    {
        self::$browsers ??= new WeakMap;

        if (! isset(self::$browsers[$chrome])) {
            // The first context of the browser has no worker yet, so none attaches before the
            // listeners; a failed call leaves none behind.
            $chrome->send('Target.setAutoAttach', self::AUTO_ATTACH);
            $workers = new self($chrome->connection());
            $chrome->connection()->on(Connection::EVENT_TARGET_CREATED, $workers->created(...));
            $chrome->connection()->on('method:Target.attachedToTarget', $workers->attached(...));
            $chrome->connection()->on('method:Target.detachedFromTarget', $workers->detached(...));
            self::$browsers[$chrome] = $workers;
        }

        return self::$browsers[$chrome];
    }

    public function add(string $id, Context $context): void
    {
        $this->contexts[$id] = $context;
    }

    /** The context closes, and its workers before it. */
    public function remove(string $id): void
    {
        foreach ($this->sessions as $session => [, $context]) {
            if ($context === $id) {
                $this->end($session);
            }
        }

        unset($this->contexts[$id]);
    }

    /**
     * The session of each service worker of the context.
     *
     * @return list<Session>
     */
    public function sessions(string $id): array
    {
        return array_values(array_map(static fn (array $worker): Session => $worker[0], array_filter($this->sessions, static fn (array $worker): bool => $worker[1] === $id)));
    }

    /**
     * While service workers attach on their own, Chrome holds each window that a page opens, and the
     * page with it, until a session lets the window run.
     *
     * @param  array<array-key, mixed>  $params  of `Target.targetCreated`
     */
    private function created(array $params): void
    {
        $target = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];

        if ($this->isWindow($target)) {
            $this->connection->sendWithoutAnswer(null, new Message('Target.attachToTarget', ['targetId' => Call::string($target, 'targetId'), 'flatten' => true]));
        }
    }

    /** @param  array<array-key, mixed>  $target  a `TargetInfo` */
    private function isWindow(array $target): bool
    {
        return ($target['type'] ?? null) === 'page' && is_string($target['openerId'] ?? null);
    }

    private function release(string $target, string $id): void
    {
        $session = $this->connection->createSession($target, $id);
        $this->connection->sendWithoutAnswer($session, new Message('Runtime.runIfWaitingForDebugger', []));
        $this->connection->sendWithoutAnswer(null, new Message('Target.detachFromTarget', ['sessionId' => $id]));

        $session->destroy();
    }

    /** @param  array<array-key, mixed>  $params  of `Target.attachedToTarget` */
    private function attached(array $params): void
    {
        $target = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];

        if ($this->isWindow($target)) {
            $this->release(Call::string($target, 'targetId'), Call::string($params, 'sessionId'));

            return;
        }

        if (($target['type'] ?? null) !== 'service_worker') {
            return;
        }

        $id = Call::string($params, 'sessionId');
        $context = is_string($target['browserContextId'] ?? null) ? $target['browserContextId'] : '';
        $session = $this->connection->createSession(Call::string($target, 'targetId'), $id);
        $this->sessions[$id] = [$session, $context];
        $calls = isset($this->contexts[$context]) ? $this->start($session, Call::string($target, 'url'), $this->contexts[$context]) : [];

        foreach ([...$calls, ['Runtime.runIfWaitingForDebugger', []]] as [$method, $arguments]) {
            $this->connection->sendWithoutAnswer($session, new Message($method, $arguments));
        }

        // Chrome restarts a worker after a crash, and it waits again.
        $session->on('method:Inspector.targetReloadedAfterCrash', function () use ($session): void {
            $this->connection->sendWithoutAnswer($session, new Message('Runtime.runIfWaitingForDebugger', []));
        });
    }

    /**
     * The context has the worker, with the messages of its console.
     *
     * @return list<array{string, array<string, mixed>}> its calls
     */
    private function start(Session $session, string $url, Context $context): array
    {
        $worker = new WorkerThread($session, $url, $context, null);
        $this->workers[$session->getSessionId()] = $worker;
        $session->on('method:Runtime.consoleAPICalled', static function (array $params) use ($context, $worker): void {
            $context->events()->log(PageLog::ofConsole($params, $worker), null);
        });
        $context->events()->add($worker, $context->guid(), $worker->initializer());
        $context->events()->emit('serviceWorker', ['worker' => ['guid' => $worker->guid()]]);

        return [...$context->serviceWorkerSetup($session), ['Runtime.enable', []]];
    }

    private function end(string $session): void
    {
        ($this->workers[$session] ?? null)?->close();
        unset($this->workers[$session]);
    }

    /** @param  array<array-key, mixed>  $params  of `Target.detachedFromTarget` */
    private function detached(array $params): void
    {
        $id = $params['sessionId'] ?? null;

        if (is_string($id) && isset($this->sessions[$id])) {
            $this->sessions[$id][0]->destroy();
            $this->end($id);
            unset($this->sessions[$id]);
        }
    }
}
