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

/**
 * A script that runs in each new document of one page, as `InitScript` of Playwright, until
 * `dispose()`.
 *
 * @internal
 */
final class PageScript
{
    private static int $last = 0;

    private readonly string $guid;

    /**
     * The id of the script in each session of the page that has it; null until its answer.
     *
     * @var array<string, string|null>
     */
    private array $identifiers = [];

    /** @param  Page  $page  the tab */
    public function __construct(private readonly Page $page, private readonly string $source)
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
        $this->identifiers[$session->getSessionId()] = is_string($identifier) ? $identifier : null;
    }

    public function isIn(Session $session): bool
    {
        return array_key_exists($session->getSessionId(), $this->identifiers);
    }

    /** The id of the script in the session, or null. */
    public function identifier(Session $session): ?string
    {
        return $this->identifiers[$session->getSessionId()] ?? null;
    }

    /** The next document of the page does not get the script. */
    public function dispose(): void
    {
        $this->page->removeInitScript($this);
    }
}
