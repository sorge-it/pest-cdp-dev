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
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;

/**
 * A script that runs in each new document of a page or of each page of a context, as `InitScript`
 * of Playwright, until `dispose()`.
 *
 * @internal
 */
final class PageScript
{
    private static int $last = 0;

    private readonly string $guid;

    /**
     * Each session that has the script, with the id there; null until its answer.
     *
     * @var array<string, array{Session, string|null}>
     */
    private array $sessions = [];

    private bool $disposed = false;

    /** @param  Closure(string): void  $drop  takes the guid at the end, so no later session gets the script */
    public function __construct(private readonly string $source, private readonly Closure $drop)
    {
        $this->guid = 'disposable@'.++self::$last;
    }

    /**
     * The call for a frame that attaches, with what takes its answer.
     *
     * @return array{string, array<string, mixed>, Closure(array<array-key, mixed>|null): void}
     */
    public function setup(Session $session): array
    {
        $this->keep($session, null);

        return [...$this->call(true), function (?array $answer) use ($session): void {
            $this->keep($session, $answer);
        }];
    }

    /** The id in the protocol, by which `Client::execute()` finds the script. */
    public function guid(): string
    {
        return $this->guid;
    }

    /**
     * The call that gives the script to a session.
     *
     * @param  bool  $runImmediately  for a frame that attaches, whose first document is there already
     * @return array{string, array<string, mixed>}
     */
    public function call(bool $runImmediately = false): array
    {
        return ['Page.addScriptToEvaluateOnNewDocument', [
            'source' => sprintf("(() => {\n      %s\n    })();", $this->source),
            ...($runImmediately ? ['runImmediately' => true] : []),
        ]];
    }

    /** @param  array<array-key, mixed>|null  $answer  of the call; null before it comes, or for an error */
    public function keep(Session $session, ?array $answer): void
    {
        $identifier = $answer['identifier'] ?? null;
        $this->sessions[$session->getSessionId()] = [$session, is_string($identifier) ? $identifier : null];

        // The answer of a frame that attached can come after `dispose()`.
        if ($this->disposed) {
            $this->remove($session, is_string($identifier) ? $identifier : null);
        }
    }

    public function isIn(Session $session): bool
    {
        return array_key_exists($session->getSessionId(), $this->sessions);
    }

    /** The next document of the page does not get the script. It waits for no answer. */
    public function dispose(): void
    {
        $this->disposed = true;
        ($this->drop)($this->guid);

        foreach ($this->sessions as [$session, $identifier]) {
            $this->remove($session, $identifier);
        }
    }

    private function remove(Session $session, ?string $identifier): void
    {
        if ($identifier === null) {
            return;
        }

        try {
            Call::notify($session, 'Page.removeScriptToEvaluateOnNewDocument', ['identifier' => $identifier]);
        } catch (BrowserException|GoneException) {
            // A frame, a page or a browser that has gone runs no script.
        }
    }
}
