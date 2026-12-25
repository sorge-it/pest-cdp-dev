<?php

declare(strict_types=1);

// Compares the JUnit reports of both stacks in the directory of the first argument, test by test.
// Fails when a test passes with pest-plugin-browser and does not pass with this package.

const SHOWN = 40; // tests of each group

/**
 * The failure of each test, an empty string for a test that passes.
 *
 * @return array<string, string>
 */
function results(string $file): array
{
    if (! is_file($file)) {
        fwrite(STDERR, "No report $file: the run did not end. See its log.\n");
        exit(2);
    }

    $results = [];

    foreach (new SimpleXMLElement((string) file_get_contents($file))->xpath('//testcase') ?: [] as $case) {
        if (isset($case->skipped)) {
            continue;
        }

        $name = preg_replace('/^.*\\\\Tests\\\\|^Tests\\\\/', '', strtr((string) $case['classname'], '.', '\\')).' › '.$case['name'];
        // Pest puts the name of the test before the message.
        $results[$name] = str_replace((string) $case['name'], '', trim(($case->failure ?? '').($case->error ?? '')));
    }

    return $results;
}

$original = results($argv[1].'/original.xml');
$cdp = results($argv[1].'/cdp.xml');
$groups = ['pass with both' => [], 'fail with both' => [], 'fail only with pest-plugin-browser' => [], 'fail only with this package' => [], 'ran only with one' => []];

foreach ($original + $cdp as $name => $unused) {
    $group = match (true) {
        ! isset($original[$name], $cdp[$name]) => 'ran only with one',
        $original[$name] === '' && $cdp[$name] === '' => 'pass with both',
        $original[$name] !== '' && $cdp[$name] !== '' => 'fail with both',
        $original[$name] !== '' => 'fail only with pest-plugin-browser',
        default => 'fail only with this package',
    };
    $groups[$group][$name] = ($cdp[$name] ?? '') ?: $original[$name] ?? '';
}

foreach ($groups as $group => $tests) {
    printf("%4d %s\n", count($tests), $group);

    if ($group !== 'pass with both') {
        foreach (array_slice($tests, 0, SHOWN) as $name => $failure) {
            printf("       %s\n         %s\n", $name, mb_strimwidth(strtr($failure, "\n", ' '), 0, 240, '…'));
        }

        if (count($tests) > SHOWN) {
            printf("       and %d more, see the reports\n", count($tests) - SHOWN);
        }
    }
}

// Without a test that passes, the setup is broken and the comparison says nothing.
exit($groups['pass with both'] !== [] && $groups['fail only with this package'] === [] ? 0 : 1);
