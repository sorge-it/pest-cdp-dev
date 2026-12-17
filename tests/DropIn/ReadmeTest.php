<?php

declare(strict_types=1);

it('makes the anchors of the headings as GitHub does', function (): void {
    expect(headingAnchors((string) file_get_contents(__DIR__.'/../../README.md')))
        ->toContain('the-api-of-pest-plugin-browser', 'why-this-exists', 'browser-flags', 'the-flags-of-the-minimal-profile', 'license')
        ->and(headingAnchors("# Setup\n\n```sh\n# not a heading\n```\n\n## Setup\n### Set-up, again!\n## Setup\n"))
        ->toBe(['setup', 'setup-1', 'set-up-again', 'setup-2']);
});

it('points each link of the README, CHANGELOG, CONTRIBUTING and SECURITY to a file and a heading that exist', function (string $file): void {
    $root = dirname(__DIR__, 2);
    // A relative path is a file or directory next to the document, and `#anchor` alone a heading
    // of the document; the URL of the repository with an anchor is a heading of the README.
    preg_match_all('/\]\(([^)\s]*)\)/', (string) file_get_contents($root.'/'.$file), $links);
    $broken = [];

    foreach ($links[1] as $link) {
        [$path, $anchor] = array_pad(explode('#', $link, 2), 2, '');

        if ($path !== 'https://github.com/sorge-it/pest-plugin-browser-cdp' && preg_match('/^[a-z]+:/', $path) === 1) {
            continue;
        }

        $target = match (true) {
            $path === '' => $root.'/'.$file,
            str_starts_with($path, 'https:') => $root.'/README.md',
            default => dirname($root.'/'.$file).'/'.$path,
        };

        if (! file_exists($target) || ($anchor !== '' && ! in_array($anchor, headingAnchors((string) file_get_contents($target)), true))) {
            $broken[] = $link;
        }
    }

    expect($broken)->toBe([]);
})->with(['README.md', 'CHANGELOG.md', '.github/CONTRIBUTING.md', '.github/SECURITY.md']);

it('finds the links to headings in the README and in CONTRIBUTING', function (): void {
    preg_match_all('/\]\(#[^)\s]+\)/', (string) file_get_contents(__DIR__.'/../../README.md'), $own);
    preg_match_all('/\]\(\.\.\/README\.md#[^)\s]+\)/', (string) file_get_contents(__DIR__.'/../../.github/CONTRIBUTING.md'), $readme);

    expect(count($own[0]))->toBeGreaterThan(20)
        ->and(count($readme[0]))->toBeGreaterThan(0);
});

// Outside the suite Scope: a skip of that whole suite would skip this check too.
it('runs each guard of the scope, as no test of tests/Scope is skipped', function (): void {
    foreach (phpFilesBelow(__DIR__.'/../Scope') as $file) {
        expect((string) file_get_contents($file))->not->toMatch('/->(skip\w*|only\w*|todo)\(|markTest(Skipped|Incomplete)/', $file);
    }

    expect((string) file_get_contents(__DIR__.'/../../phpunit.xml'))->toContain('<directory>tests/Scope</directory>');
});
