<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * The report of `assertNoAccessibilityIssues()`, as pest-plugin-browser writes it: the number of
 * violations, then the impact, the help and its link of each, and the selector, the HTML, the
 * messages and the related nodes of each element.
 *
 * @phpstan-type Target array<array<string>|string>|string|null
 * @phpstan-type Checks array<int, array{
 *     message?: string|null,
 *     relatedNodes?: array<int, array{target?: Target, html?: string|null}>|null,
 * }>|null
 * @phpstan-type Violations array<int, array{
 *     impact?: string|null,
 *     help?: string|null,
 *     helpUrl?: string|null,
 *     nodes?: array<int, array{target?: Target, html?: string|null, any?: Checks, none?: Checks}>|null,
 * }>
 *
 * @internal
 */
final class AccessibilityFormatter
{
    /**
     * @param  Violations  $violations
     */
    public static function format(array $violations): string
    {
        $lines = [sprintf('%d Accessibility issues found', count($violations))];

        foreach ($violations as $violation) {
            $lines[] = sprintf('- [%s] %s %s', $violation['impact'] ?? 'unknown', $violation['help'] ?? '', $violation['helpUrl'] ?? '');

            foreach ($violation['nodes'] ?? [] as $node) {
                $selector = self::selector($node['target'] ?? null);

                if ($selector !== '') {
                    $lines[] = '  Selector: '.$selector;
                }

                $html = $node['html'] ?? null;

                if (is_string($html) && $html !== '') {
                    $lines[] = '  HTML: '.$html;
                }

                $related = [];

                foreach (['any', 'none'] as $key) {
                    $messages = [];

                    foreach ($node[$key] ?? [] as $check) {
                        if (isset($check['message']) && $check['message'] !== '') {
                            $messages[] = '    - '.$check['message'];
                        }

                        $nodes = $check['relatedNodes'] ?? null;

                        foreach (is_array($nodes) ? $nodes : [] as $relatedNode) {
                            $related[] = $relatedNode;
                        }
                    }

                    if ($messages !== []) {
                        array_push($lines, sprintf('  %s:', $key), ...$messages);
                    }
                }

                if ($related !== []) {
                    $lines[] = '  Related nodes:';
                }

                foreach ($related as $relatedNode) {
                    $selector = self::selector($relatedNode['target'] ?? null);

                    if ($selector !== '') {
                        $lines[] = '    Selector: '.$selector;
                    }

                    $html = $relatedNode['html'] ?? null;

                    if (is_string($html) && $html !== '') {
                        $lines[] = '    HTML: '.$html;
                    }
                }
            }
        }

        return implode(PHP_EOL, $lines);
    }

    /**
     * The parts of the target that are not empty, joined by a space: a selector for each frame on
     * the way, and for an element in a shadow root, a list of a selector for each host on the way.
     *
     * @param  array<array<string>|string>|array<string>|string|null  $target
     */
    private static function selector(array|string|null $target): string
    {
        return is_array($target) ? implode(' ', array_filter(array_map(self::selector(...), $target), static fn (string $part): bool => $part !== '')) : (string) $target;
    }
}
