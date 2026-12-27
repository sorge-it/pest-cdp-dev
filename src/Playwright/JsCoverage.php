<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The functions of the scripts that a page runs, with their counts and the source of each script.
 *
 * @internal
 */
final class JsCoverage extends Coverage
{
    private bool $isAnonymousToo = false;

    /**
     * The source of each script by its id; null until its answer, and for an anonymous one.
     *
     * @var array<string, string|null>
     */
    private array $sources = [];

    public function __construct(Page $page)
    {
        parent::__construct($page);
        $page->listen('Debugger.scriptParsed', $this->parsed(...));
    }

    /**
     * @param  bool  $resetOnNavigation  whether a navigation of the page drops what came before it
     * @param  bool  $reportAnonymousScripts  whether a script without a URL counts, such as one of `evaluate()`
     */
    public function start(bool $resetOnNavigation = true, bool $reportAnonymousScripts = false): void
    {
        $this->assertOff();
        // The start gives the scripts that the page has already.
        $this->isAnonymousToo = $reportAnonymousScripts;
        $this->begin($resetOnNavigation);
    }

    protected function name(): string
    {
        return 'JSCoverage';
    }

    protected function clear(): void
    {
        $this->sources = [];
    }

    protected function startCalls(): array
    {
        return [
            ['Profiler.enable', []],
            ['Profiler.startPreciseCoverage', ['callCount' => true, 'detailed' => true]],
            // Before the debugger, so no `debugger` statement of the page stops it.
            ['Debugger.setSkipAllPauses', ['skip' => true]],
            ['Debugger.enable', []],
        ];
    }

    protected function stopCalls(): array
    {
        return [
            ['Profiler.takePreciseCoverage', []],
            ['Profiler.stopPreciseCoverage', []],
            ['Profiler.disable', []],
            ['Debugger.disable', []],
        ];
    }

    protected function entries(array $answer): array
    {
        $entries = [];

        foreach (is_array($answer['result'] ?? null) ? $answer['result'] : [] as $entry) {
            $id = is_array($entry) && is_string($entry['scriptId'] ?? null) ? $entry['scriptId'] : '';

            if (is_array($entry) && array_key_exists($id, $this->sources) && (($entry['url'] ?? '') !== '' || $this->isAnonymousToo)) {
                /** @var array<string, mixed> $entry */
                $entries[] = [...$entry, ...($this->sources[$id] === null ? [] : ['source' => $this->sources[$id]])];
            }
        }

        return $entries;
    }

    /** @param  array<array-key, mixed>  $params  of `Debugger.scriptParsed` */
    private function parsed(array $params): void
    {
        $id = $params['scriptId'] ?? null;
        assert(is_string($id));
        $this->sources[$id] = null;

        if (($params['url'] ?? '') === '' && ! $this->isAnonymousToo) {
            return;
        }

        $this->page->ask('Debugger.getScriptSource', ['scriptId' => $id], function (?array $answer) use ($id): void {
            // A navigation can drop the script before the answer.
            if (is_string($answer['scriptSource'] ?? null) && array_key_exists($id, $this->sources)) {
                $this->sources[$id] = $answer['scriptSource'];
            }
        });
    }
}
