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
    /**
     * As the browser session of Playwright, for service workers only: a page attaches on its own.
     */
    public const array AUTO_ATTACH = ['autoAttach' => true, 'waitForDebuggerOnStart' => true, 'flatten' => true, 'filter' => [['type' => 'service_worker', 'exclude' => false]]];

    /**
     * @var WeakMap<Chrome, self>|null
     */
    private static ?WeakMap $browsers = null;

    /**
     * @var array<string, Context>
     */
    private array $contexts = [];

    /**
     * The session of each service worker and the id of its context, by the id of the session.
     *
     * @var array<string, array{Session, string}>
     */
    private array $sessions = [];

    private function __construct(private readonly Connection $connection) {}

    /**
     * The service workers of the browser; the first call lets each attach.
     */
    public static function of(Chrome $chrome): self
    {
        self::$browsers ??= new WeakMap;

        if (! isset(self::$browsers[$chrome])) {
            // The first context of the browser has no worker yet, so none attaches before the
            // listeners; a failed call leaves none behind.
            $chrome->send('Target.setAutoAttach', self::AUTO_ATTACH);
            $workers = new self($chrome->connection());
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

    public function remove(string $id): void
    {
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
     * @param  array<array-key, mixed>  $params  of `Target.attachedToTarget`
     */
    private function attached(array $params): void
    {
        $target = is_array($params['targetInfo'] ?? null) ? $params['targetInfo'] : [];

        if (($target['type'] ?? null) !== 'service_worker') {
            return;
        }

        $id = Call::string($params, 'sessionId');
        $context = is_string($target['browserContextId'] ?? null) ? $target['browserContextId'] : '';
        $session = $this->connection->createSession(Call::string($target, 'targetId'), $id);
        $this->sessions[$id] = [$session, $context];
        $calls = [...(isset($this->contexts[$context]) ? $this->contexts[$context]->serviceWorkerSetup($session) : []), ['Runtime.runIfWaitingForDebugger', []]];

        foreach ($calls as [$method, $arguments]) {
            $this->connection->sendWithoutAnswer($session, new Message($method, $arguments));
        }

        // Chrome restarts a worker after a crash, and it waits again.
        $session->on('method:Inspector.targetReloadedAfterCrash', function () use ($session): void {
            $this->connection->sendWithoutAnswer($session, new Message('Runtime.runIfWaitingForDebugger', []));
        });
    }

    /**
     * @param  array<array-key, mixed>  $params  of `Target.detachedFromTarget`
     */
    private function detached(array $params): void
    {
        $id = $params['sessionId'] ?? null;

        if (is_string($id) && isset($this->sessions[$id])) {
            $this->sessions[$id][0]->destroy();
            unset($this->sessions[$id]);
        }
    }
}
