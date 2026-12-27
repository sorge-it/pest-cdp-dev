<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The parts of the style sheets that a page uses, with the text of each sheet.
 *
 * @internal
 *
 * @phpstan-type Range array{start: int, end: int, count: int}
 */
final class CssCoverage extends Coverage
{
    /**
     * The URL and the text of each style sheet by its id.
     *
     * @var array<string, array{url: string, text: string}>
     */
    private array $sheets = [];

    public function __construct(Page $page)
    {
        parent::__construct($page);
        $page->listen('CSS.styleSheetAdded', $this->added(...));
    }

    /** @param  bool  $resetOnNavigation  whether a navigation of the page drops what came before it */
    public function start(bool $resetOnNavigation = true): void
    {
        $this->assertOff();
        $this->begin($resetOnNavigation);
    }

    protected function name(): string
    {
        return 'CSSCoverage';
    }

    protected function clear(): void
    {
        $this->sheets = [];
    }

    protected function startCalls(): array
    {
        return [['DOM.enable', []], ['CSS.enable', []], ['CSS.startRuleUsageTracking', []]];
    }

    protected function stopCalls(): array
    {
        return [['CSS.stopRuleUsageTracking', []], ['CSS.disable', []], ['DOM.disable', []]];
    }

    protected function entries(array $answer): array
    {
        $ranges = [];

        foreach (is_array($answer['ruleUsage'] ?? null) ? $answer['ruleUsage'] : [] as $rule) {
            /** @var array{styleSheetId: string, startOffset: int|float, endOffset: int|float, used: bool} $rule */
            $ranges[$rule['styleSheetId']][] = ['start' => (int) $rule['startOffset'], 'end' => (int) $rule['endOffset'], 'count' => $rule['used'] ? 1 : 0];
        }

        return array_map(
            static fn (string $id, array $sheet): array => ['url' => $sheet['url'], 'ranges' => self::disjoint($ranges[$id] ?? []), 'text' => $sheet['text']],
            array_keys($this->sheets),
            $this->sheets,
        );
    }

    /**
     * The parts that count, as `convertToDisjointRanges()`: of ranges inside one another, the
     * innermost decides.
     *
     * @param  list<Range>  $nested
     * @return list<array{start: int, end: int}>
     */
    private static function disjoint(array $nested): array
    {
        $points = [];

        foreach ($nested as $range) {
            $length = $range['end'] - $range['start'];
            // At one offset, an end goes before a start, the longer start and the shorter end first.
            $points[] = [[$range['start'], 1, -$length], $range['count']];
            $points[] = [[$range['end'], 0, $length], null];
        }

        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $counts = [];
        $parts = [];
        $last = 0;

        foreach ($points as [[$offset], $count]) {
            if ($last < $offset && end($counts) > 0) {
                $previous = array_key_last($parts);

                if ($previous !== null && $parts[$previous]['end'] === $last) {
                    $parts[$previous]['end'] = $offset;
                } else {
                    $parts[] = ['start' => $last, 'end' => $offset];
                }
            }

            $last = $offset;

            if ($count === null) {
                array_pop($counts);
            } else {
                $counts[] = $count;
            }
        }

        return array_values(array_filter($parts, static fn (array $part): bool => $part['end'] - $part['start'] > 1));
    }

    /** @param  array<array-key, mixed>  $params  of `CSS.styleSheetAdded` */
    private function added(array $params): void
    {
        $header = is_array($params['header'] ?? null) ? $params['header'] : [];
        [$id, $url] = [$header['styleSheetId'] ?? null, $header['sourceURL'] ?? null];

        // As Playwright, a sheet without a URL does not count.
        if (! is_string($id) || ! is_string($url) || $url === '') {
            return;
        }

        $this->page->ask('CSS.getStyleSheetText', ['styleSheetId' => $id], function (?array $answer) use ($id, $url): void {
            if (is_string($answer['text'] ?? null)) {
                $this->sheets[$id] = ['url' => $url, 'text' => $answer['text']];
            }
        });
    }
}
