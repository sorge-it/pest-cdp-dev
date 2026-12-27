<?php

declare(strict_types=1);

const PACKAGE = __DIR__.'/../..';

/**
 * The rows of the tables under a heading of THIRD-PARTY-NOTICES.md: the path of the first cell =>
 * the last cell.
 *
 * @return array<string, string>
 */
function noticeRows(string $heading): array
{
    $sections = preg_split('/^## /m', (string) file_get_contents(PACKAGE.'/THIRD-PARTY-NOTICES.md')) ?: [];
    $section = array_values(array_filter($sections, static fn (string $text): bool => str_starts_with($text, $heading."\n")))[0] ?? '';
    preg_match_all('/^\| `([^`]+)` \| (?:.* \| )?(.+?) \|$/m', $section, $matches, PREG_SET_ORDER);
    $rows = [];

    foreach ($matches as [, $path, $last]) {
        $rows[$path] = $last;
    }

    return $rows;
}

/**
 * @return list<string>
 */
function pathsIn(string $cell): array
{
    preg_match_all('/`([^`]+)`/', $cell, $matches);

    return $matches[1];
}

/**
 * The comment lines at the top of the file, after `<?php` and `declare()`.
 *
 * @return list<string>
 */
function headComments(string $file): array
{
    $lines = [];

    foreach (explode("\n", (string) file_get_contents(PACKAGE.'/'.$file)) as $line) {
        if (str_starts_with($line, '//')) {
            $lines[] = $line;
        } elseif ($lines !== [] || ! in_array($line, ['<?php', '', 'declare(strict_types=1);'], true)) {
            break;
        }
    }

    return $lines;
}

/**
 * The files of `src/` with an SPDX tag anywhere.
 *
 * @return list<string>
 */
function spdxFiles(): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PACKAGE.'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        assert($file instanceof SplFileInfo);

        if (str_contains((string) file_get_contents($file->getPathname()), 'SPDX-')) {
            $files[] = 'src'.substr($file->getPathname(), strlen(PACKAGE.'/src'));
        }
    }

    return $files;
}

it('reads each row of its tables', function (): void {
    preg_match_all('/^\| `/m', (string) file_get_contents(PACKAGE.'/THIRD-PARTY-NOTICES.md'), $rows);

    $sections = ['pest-plugin-browser', 'Playwright', 'pixelmatch', 'Fake timers', 'pngjs', 'mime', 'axe-core'];

    expect(array_sum(array_map(static fn (string $heading): int => count(noticeRows($heading)), $sections)))->toBe(count($rows[0]));
});

it('names only files that exist', function (string $heading): void {
    $files = array_values(array_filter(array_keys(noticeRows($heading)), static fn (string $path): bool => str_starts_with($path, 'src/') || str_starts_with($path, 'resources/')));

    expect($files)->not->toBeEmpty()
        ->and(array_values(array_filter($files, static fn (string $file): bool => ! is_file(PACKAGE.'/'.$file))))->toBe([]);
})->with(['pest-plugin-browser', 'Playwright', 'pixelmatch', 'Fake timers', 'pngjs', 'mime', 'axe-core']);

it('gives the copyright notice of pest-plugin-browser', function (): void {
    expect((string) file_get_contents(PACKAGE.'/THIRD-PARTY-NOTICES.md'))
        ->toContain("\n- Copyright notice, word for word: Copyright (c) Pest and contributors\n");
});

it('gives the copyright notice of each source of Playwright, and of no other', function (): void {
    $rows = noticeRows('Playwright');
    $files = array_filter($rows, static fn (string $path): bool => str_starts_with($path, 'src/'), ARRAY_FILTER_USE_KEY);
    $notices = array_diff_key($rows, $files);
    $sources = array_values(array_unique(array_merge(...array_map(pathsIn(...), array_values($files)))));

    expect(array_keys($notices))->toEqualCanonicalizing($sources)
        ->and(array_filter($notices, static fn (string $notice): bool => ! str_contains($notice, 'Copyright')))->toBe([]);
});

it('starts each file with code of Playwright with its holders, its license and what changed, and no other file', function (): void {
    $rows = noticeRows('Playwright');
    $pest = noticeRows('pest-plugin-browser');
    $files = array_filter($rows, static fn (string $path): bool => str_starts_with($path, 'src/'), ARRAY_FILTER_USE_KEY);

    // pixelmatch, the fake timers, pngjs and mime have their own tags.
    expect(spdxFiles())->toEqualCanonicalizing([...array_keys($files), ...array_keys(noticeRows('pixelmatch')), ...array_keys(noticeRows('Fake timers')), ...array_keys(noticeRows('pngjs')), ...array_keys(noticeRows('mime'))]);

    foreach ($files as $file => $sources) {
        preg_match_all('/Copyright (\d{4}) Google Inc\./', implode(' ', array_map(static fn (string $source): string => $rows[$source] ?? '', pathsIn($sources))), $years);
        $years = array_values(array_unique($years[1]));
        sort($years);
        $holders = [
            ...$years === [] ? [] : ['// SPDX-FileCopyrightText: '.implode(', ', $years).' Google Inc.'],
            '// SPDX-FileCopyrightText: Microsoft Corporation',
            ...isset($pest[$file]) ? ['// SPDX-FileCopyrightText: Pest and contributors'] : [],
            '// SPDX-FileCopyrightText: 2026 Stefan Sorge',
            '// SPDX-License-Identifier: MIT AND Apache-2.0',
        ];
        $head = headComments($file);

        expect(array_slice($head, 0, count($holders)))->toBe($holders, $file)
            ->and($head[count($holders)] ?? '')->toStartWith('// Changed: ', $file)->toEndWith('THIRD-PARTY-NOTICES.md.');
    }
});

it('names pixelmatch, the fake timers, pngjs and mime with their source, their copyright and their license', function (): void {
    $notices = (string) file_get_contents(PACKAGE.'/THIRD-PARTY-NOTICES.md');
    $holders = static fn (string $file): array => array_slice(headComments($file), 0, -1);
    $changed = static fn (string $file): string => array_slice(headComments($file), -1)[0] ?? '';

    expect(noticeRows('pixelmatch'))->toBe(['src/Support/Pixelmatch.php' => '`packages/utils/third_party/pixelmatch.js`'])
        ->and(array_keys(noticeRows('Fake timers')))->toBe(['src/Playwright/clock.js'])
        ->and($notices)->toContain("\n- License: BSD-3-Clause, see [`LICENSES/BSD-3-Clause.txt`](LICENSES/BSD-3-Clause.txt).\n- Copyright notice, word for word: Copyright (c) 2010-2014, Christian Johansen,\n  christian@cjohansen.no. All rights reserved. Modifications copyright (c) Microsoft Corporation.\n")
        ->and($holders('src/Playwright/clock.js'))->toBe(['// SPDX-FileCopyrightText: 2010-2014 Christian Johansen', '// SPDX-FileCopyrightText: Microsoft Corporation', '// SPDX-FileCopyrightText: 2026 Stefan Sorge', '// SPDX-License-Identifier: BSD-3-Clause'])
        ->and($changed('src/Playwright/clock.js'))->toBe('// Changed: ported to JavaScript, for Chromium only; see THIRD-PARTY-NOTICES.md.')
        ->and(noticeRows('pngjs'))->toHaveKey('src/Support/Png.php')
        ->and($notices)->toContain("\n- Origin: `packages/utils/third_party/pixelmatch.js` of\n  [microsoft/playwright](https://github.com/microsoft/playwright) at tag `v1.65.1` (commit\n")
        ->toContain("\n- License: ISC, see [`LICENSES/ISC.txt`](LICENSES/ISC.txt).\n- Copyright notice, word for word: Copyright (c) 2019, Mapbox\n")
        ->toContain("\n- Origin: the npm package [`pngjs@7.0.0`](https://www.npmjs.com/package/pngjs/v/7.0.0), integrity\n  `sha512-LKWqWJRhstyYo9pGvgor/ivk2w94eSjE3RGVuzLGlr3NmD8bf7RcYGze1mNdEHRP6TRP6rMuDHk5t44hnTRyow==`,\n")
        ->toContain("\n- Source code: [pngjs/pngjs](https://github.com/pngjs/pngjs).\n- License: MIT, see [`LICENSES/MIT.txt`](LICENSES/MIT.txt).\n")
        ->toContain("\n- Copyright notice, word for word: pngjs original work Copyright (c) 2015 Luke Page & Original\n  Contributors; pngjs derived work Copyright (c) 2012 Kuba Niegowski\n")
        ->toContain("\n- License: MIT, see [`LICENSES/MIT.txt`](LICENSES/MIT.txt).\n- Copyright notice, word for word: Copyright (c) 2023 Robert Kieffer\n")
        ->and(noticeRows('mime'))->toHaveKey('src/Support/MimeType.php')
        ->and($holders('src/Support/MimeType.php'))->toBe(['// SPDX-FileCopyrightText: 2023 Robert Kieffer', '// SPDX-FileCopyrightText: 2026 Stefan Sorge', '// SPDX-License-Identifier: MIT'])
        ->and($holders('src/Support/Pixelmatch.php'))->toBe(['// SPDX-FileCopyrightText: 2019 Mapbox', '// SPDX-FileCopyrightText: 2026 Stefan Sorge', '// SPDX-License-Identifier: ISC'])
        ->and($holders('src/Support/Png.php'))->toBe(['// SPDX-FileCopyrightText: 2015 Luke Page & Original Contributors', '// SPDX-FileCopyrightText: 2012 Kuba Niegowski', '// SPDX-FileCopyrightText: 2026 Stefan Sorge', '// SPDX-License-Identifier: MIT'])
        ->and($changed('src/Support/Pixelmatch.php'))->toBe('// Changed: ported from JavaScript to PHP; see THIRD-PARTY-NOTICES.md.')
        ->and($changed('src/Support/Png.php'))->toBe('// Changed: ported from JavaScript to PHP; see THIRD-PARTY-NOTICES.md.');
});

it('has the text of each license it names, and of no other', function (): void {
    $composer = composerJson();
    assert(is_string($composer['license']));
    preg_match_all('/[A-Za-z0-9.-]+/', str_replace(' AND ', ' ', $composer['license']), $named);
    $texts = array_map(static fn (string $path): string => basename($path, '.txt'), glob(PACKAGE.'/LICENSES/*.txt') ?: []);

    expect($named[0])->toEqualCanonicalizing(['MIT', 'Apache-2.0', 'MPL-2.0', 'ISC', 'BSD-3-Clause'])
        ->and($texts)->toEqualCanonicalizing($named[0]);
});

it('pins axe-core to the file of its release, and names its version, its source and its licenses', function (): void {
    $file = PACKAGE.'/resources/js/axe.min.js';
    $notices = (string) file_get_contents(PACKAGE.'/THIRD-PARTY-NOTICES.md');
    $hash = 'sha256-iAlwwIFwc2DmTzTOol/5GJL1vJVnWwd2kluXCd2KaLs=';
    preg_match('/\A\/\*! axe v(\S+)\n \* (Copyright .+)\n/', (string) file_get_contents($file, length: 256), $banner);
    preg_match_all('/^\| `[^`]+` \| (\S+) \| Copyright /m', $notices, $packages);

    // The SHA-256 that `sri-history.json` of axe-core gives for `axe.min.js` of 4.10.3.
    expect('sha256-'.base64_encode((string) hash_file('sha256', $file, true)))->toBe($hash)
        ->and(array_slice($banner, 1))->toBe(['4.10.3', 'Copyright (c) 2015 - 2025 Deque Systems, Inc.'])
        ->and($notices)->toContain("| `resources/js/axe.min.js` | All, unchanged | `axe.min.js` |\n")
        ->toContain('[`axe-core@4.10.3`](https://www.npmjs.com/package/axe-core/v/4.10.3)')
        ->toContain('`'.$hash.'`')
        ->toContain('[dequelabs/axe-core](https://github.com/dequelabs/axe-core) at tag `v4.10.3` (commit')
        ->toContain("\n- License: MPL-2.0, see [`LICENSES/MPL-2.0.txt`](LICENSES/MPL-2.0.txt).\n")
        ->toContain("\n- Copyright notice, word for word: Copyright (c) 2015 - 2025 Deque Systems, Inc.\n")
        // The packages in the file, from its `LICENSE-3RD-PARTY.txt`.
        ->and(array_count_values($packages[1]))->toBe(['MIT' => 12, 'ISC' => 9])
        ->and(PACKAGE.'/LICENSES/MPL-2.0.txt')->toBeFile()
        ->and(PACKAGE.'/LICENSES/ISC.txt')->toBeFile()
        ->and(composerJson()['license'])->toBe('(MIT AND Apache-2.0 AND MPL-2.0 AND ISC AND BSD-3-Clause)');
});
