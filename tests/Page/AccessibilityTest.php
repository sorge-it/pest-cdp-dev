<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;

/**
 * The message that Pest gives for the report, from its lines.
 *
 * @param  list<string>  $lines
 */
function accessibilityReport(array $lines): string
{
    return failure(fn (): mixed => expect([[]])->toBeEmpty(implode(PHP_EOL, $lines)));
}

/**
 * The lines of axe-core 4.10.3 for an image without `alt`.
 *
 * @return list<string>
 */
function imageWithoutAlt(string $selector, string $id): array
{
    return [
        '- [critical] Images must have alternative text https://dequeuniversity.com/rules/axe/4.10/image-alt?application=axeAPI',
        '  Selector: '.$selector,
        sprintf('  HTML: <img id="%s" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">', $id),
        '  any:',
        '    - Element does not have an alt attribute',
        '    - aria-label attribute does not exist or is empty',
        '    - aria-labelledby attribute does not exist, references elements that do not exist or references elements that are empty',
        '    - Element has no title attribute',
        '    - Element\'s default semantics were not overridden with role="none" or role="presentation"',
    ];
}

it('asserts no accessibility issues with axe-core, loaded only when asked, and reports each violation as 5.3.0', function (): void {
    $page = opened(site().'/accessibility.html');
    $issues = opened(site().'/accessibility.html?issues');
    $shadow = opened(site().'/accessibility.html?shadow');
    $own = opened(site().'/accessibility-axe.html?ms=0');

    // axe-core comes into the page with the assertion only, as in 5.3.0.
    expect($page->script('typeof window.axe'))->toBe('undefined');
    $page->assertNoAccessibilityIssues();
    $own->script(<<<'JS'
        window.violations = [
            {
                help: 'Without an impact',
                nodes: [{
                    target: 'main > h1',
                    html: '',
                    any: [{message: 'First', relatedNodes: [{target: ['iframe', '#related'], html: '<p id="related">'}, {target: 'p'}]}],
                    none: [
                        {message: ''},
                        {message: 'Second', relatedNodes: [{target: [], html: '<b>'}]},
                        {relatedNodes: {named: {target: 'aside'}}},
                        {relatedNodes: 'none'},
                    ],
                }],
            },
            {impact: 'minor', help: 'Minor', helpUrl: 'https://example.com/minor', nodes: []},
        ];
        JS);

    expect($page->script('window.axe.version'))->toBe('4.10.3')
        ->and(withoutPicture(failure(fn (): mixed => $issues->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport([
            '2 Accessibility issues found',
            ...imageWithoutAlt('#no-alt', 'no-alt'),
            '- [serious] Links must have discernible text https://dequeuniversity.com/rules/axe/4.10/link-name?application=axeAPI',
            '  Selector: #no-name',
            '  HTML: <a id="no-name" href="second.html"></a>',
            '  any:',
            '    - Element does not have text that is visible to screen readers',
            '    - aria-label attribute does not exist or is empty',
            '    - aria-labelledby attribute does not exist, references elements that do not exist or references elements that are empty',
            '    - Element has no title attribute',
            '  none:',
            '    - Element is in tab order and does not have accessible text',
        ]))
        // axe-core gives the target in a shadow root as a list of a selector for each host, on
        // which 5.3.0 fails with a `TypeError`.
        ->and(withoutPicture(failure(fn (): mixed => $shadow->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('#host #shadowed', 'shadowed')]))
        // A violation without an impact counts at each level, and each part of a node is optional.
        ->and(withoutPicture(failure(fn (): mixed => $own->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport([
            '1 Accessibility issues found',
            '- [unknown] Without an impact ',
            '  Selector: main > h1',
            '  any:',
            '    - First',
            '  none:',
            '    - Second',
            '  Related nodes:',
            '    Selector: iframe #related',
            '    HTML: <p id="related">',
            '    Selector: p',
            '    HTML: <b>',
            '    Selector: aside',
        ]));

    // A run without a list of violations finds none, as in 5.3.0.
    $own->script('window.violations = undefined');
    $own->assertNoAccessibilityIssues(3);
});

it('counts the violations up to the level, and refuses a level outside 0 to 3', function (): void {
    $page = opened(site().'/accessibility.html?issues');
    $impacts = static function (int $level) use ($page): array {
        preg_match_all('/^(\d+) Accessibility issues found$|^- \[(\w+)\] /m', failure(fn (): mixed => $page->assertNoAccessibilityIssues($level)), $lines);

        return array_values(array_filter([...$lines[1], ...$lines[2]]));
    };
    $message = 'The accessibility issue level must be between [0] (critical) and [3] (minor).';

    expect($impacts(0))->toBe(['1', 'critical'])
        ->and($impacts(1))->toBe(['2', 'critical', 'serious'])
        ->and($impacts(2))->toBe(['3', 'moderate', 'critical', 'serious'])
        ->and($impacts(3))->toBe(['4', 'minor', 'moderate', 'critical', 'serious'])
        ->and(fn (): mixed => $page->assertNoAccessibilityIssues(-1))->toThrow(InvalidArgumentException::class, $message)
        ->and(fn (): mixed => $page->assertNoAccessibilityIssues(4))->toThrow(InvalidArgumentException::class, $message);

    // As in 5.3.0, the level is checked after the waits: a document that stays `loading` fails on
    // the wait.
    $pending = opened(site().'/accessibility.html?open');
    Playwright::setTimeout(2_000);

    expect(withoutPicture(failure(fn (): mixed => $pending->assertNoAccessibilityIssues(4))))
        ->toBe(sprintf('The ready state `complete` did not happen within 2000 ms on %s/accessibility.html?open. %s', site(), TimeoutException::RAISE));
});

it('finds a violation in an iframe of the same origin and of another site, and after a navigation', function (): void {
    // First: the flag starts the browser again, which closes each page before.
    Chromium::addArguments('--site-per-process');
    $same = opened(site().'/accessibility.html?frame=same');
    $cross = opened(site().'/accessibility.html?frame=cross');
    $blank = opened(site().'/accessibility.html?frame=blank');
    $page = opened(site().'/accessibility.html');
    $framed = accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('iframe #framed', 'framed')]);

    // The frame of another site runs in a process of its own. axe-core takes no answer from it
    // unless told to, so 5.3.0 misses its violation.
    expect($cross->page()->frames()->sessions())->toHaveCount(1)
        ->and(withoutPicture(failure(fn (): mixed => $same->assertNoAccessibilityIssues())))->toBe($framed)
        ->and(withoutPicture(failure(fn (): mixed => $cross->assertNoAccessibilityIssues())))->toBe($framed)
        // The frame without a source, whose body the page writes, gets axe-core too.
        ->and(withoutPicture(failure(fn (): mixed => $blank->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('iframe #blank', 'blank')]));

    $page->assertNoAccessibilityIssues()->navigate(site().'/accessibility.html?issues');

    expect(withoutPicture(failure(fn (): mixed => $page->assertNoAccessibilityIssues(0))))
        ->toBe(accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('#no-alt', 'no-alt')]));
});

it('skips a frame that the page removes while axe-core loads, as axe-core skips it, and waits for the document of each other frame', function (): void {
    $gone = opened(site().'/accessibility.html?frame=gone');
    $page = opened(site().'/accessibility.html');
    $main = $page->page()->frame()->id();
    Playwright::setTimeout(5_000);

    // The frame removes itself when the package asks it for `window.axe`.
    $gone->assertNoAccessibilityIssues();

    // The browser tells of no document of a frame that the page adds, so the load waits for one,
    // and of no navigation of it, so its URL stays `about:blank`.
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message) use ($main): ?array {
        $frame = match ($message['method'] ?? null) {
            'Runtime.executionContextCreated' => data_get($message, 'params.context.auxData.frameId'),
            'Page.frameNavigated' => data_get($message, 'params.frame.id'),
            default => null,
        };

        return is_string($frame) && $frame !== $main ? null : $message;
    });

    try {
        // The page removes the frame about 1500 ms after it adds it, while the load waits: the
        // wait ends then, not at the timeout.
        $page->script(<<<'JS'
            document.querySelector('main').insertAdjacentHTML('beforeend', '<iframe title="Removed" src="accessibility-frame.html"></iframe>');
            setTimeout(() => document.querySelector('[title="Removed"]').remove(), 1500);
            JS);
        $start = hrtime(true);
        $page->assertNoAccessibilityIssues();
        $removed = (hrtime(true) - $start) / 1e6;

        // A frame that stays and gets no document fails the assertion, as in 5.3.0. The wait names
        // `about:blank`, the URL of a frame whose navigation the browser did not tell of.
        Playwright::setTimeout(2_000);
        $page->script("document.querySelector('main').insertAdjacentHTML('beforeend', '<iframe title=\"Late\" src=\"accessibility-frame.html\"></iframe>')");
        $failure = failure(fn (): mixed => $page->assertNoAccessibilityIssues());
    } finally {
        $restore();
    }

    expect($removed)->toBeLessThan(4_000.0)
        ->and(withoutPicture($failure))->toBe('The document of the frame did not happen within 2000 ms on about:blank. '.TimeoutException::RAISE)
        ->and($gone->script("document.querySelectorAll('iframe').length"))->toBe(0)
        ->and($page->script("[...document.querySelectorAll('iframe')].map((frame) => frame.title)"))->toBe(['Late']);
});

it('waits for the page, gives axe at least 5 seconds, and names the wait at the timeout', function (): void {
    // The document is complete at `load`; a request of 1000 ms after it then adds an image without
    // `alt`, which only the wait for `networkidle` sees.
    $fetching = opened(site().'/accessibility.html?fetch=1000');

    expect($fetching->script('document.readyState'))->toBe('complete')
        ->and(withoutPicture(failure(fn (): mixed => $fetching->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('#fetched', 'fetched')]));

    Playwright::setTimeout(2_000);

    // `document.close()`, about 1100 ms after `load`, completes the document with an image without
    // `alt`; the wait for `networkidle` ends about 500 ms after `load`.
    $late = opened(site().'/accessibility.html?open&close=1000');

    expect(withoutPicture(failure(fn (): mixed => $late->assertNoAccessibilityIssues())))
        ->toBe(accessibilityReport(['1 Accessibility issues found', ...imageWithoutAlt('#late', 'late')]));

    // A navigation takes the document of a check, and the browser answers it with this error: the
    // wait checks again, in the next document.
    $page = opened(site().'/accessibility.html');
    $checks = 0;
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$checks): array {
        $expression = data_get($call, 'params.expression');

        return is_string($expression) && str_contains($expression, "document.readyState === 'complete'") && ++$checks === 1
            ? ['id' => $message['id'], 'error' => ['code' => -32000, 'message' => 'Inspected target navigated or closed']]
            : $message;
    });

    try {
        $page->assertNoAccessibilityIssues();
    } finally {
        $restore();
    }

    expect($checks)->toBe(2);

    $pending = opened(site().'/accessibility.html?open');

    expect(withoutPicture(failure(fn (): mixed => $pending->assertNoAccessibilityIssues())))
        ->toBe(sprintf('The ready state `complete` did not happen within 2000 ms on %s/accessibility.html?open. %s', site(), TimeoutException::RAISE));

    // The own axe of the page runs, not axe-core, and has 5000 ms, more than the timeout.
    $slow = opened(site().'/accessibility-axe.html?ms=3000');
    $slow->assertNoAccessibilityIssues();

    $hanging = opened(site().'/accessibility-axe.html');

    expect($slow->script('[window.runs, typeof window.axe.configure]'))->toBe([1, 'undefined'])
        ->and(withoutPicture(failure(fn (): mixed => $hanging->assertNoAccessibilityIssues())))
        ->toBe(sprintf('The run of `window.axe` did not happen within 5000 ms on %s/accessibility-axe.html. %s', site(), TimeoutException::RAISE));
});
