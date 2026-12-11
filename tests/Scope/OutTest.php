<?php

declare(strict_types=1);

/**
 * The text of each row of the Scope tables, by its scope: `in` or `out`. The README comes first,
 * then the rules of the repository in CONTRIBUTING.
 *
 * @return array{in: list<string>, out: list<string>, all: int}
 */
function scopeRows(): array
{
    $rows = ['in' => [], 'out' => [], 'all' => 0];

    foreach (['/README.md' => "\n### Scope\n", '/.github/CONTRIBUTING.md' => "\n## Scope\n"] as $file => $heading) {
        $text = (string) file_get_contents(dirname(__DIR__, 2).$file);
        $start = (int) strpos($text, $heading);
        $scope = substr($text, $start, (int) strpos($text, "\n## ", $start + 1) - $start);
        preg_match_all('/^\| (.+) \| in \|$/m', $scope, $in);
        preg_match_all('/^\| (.+) \| out \|$/m', $scope, $out);
        $rows['in'] = [...$rows['in'], ...$in[1]];
        $rows['out'] = [...$rows['out'], ...$out[1]];
        // The head of a table and the line below it are not rows.
        $rows['all'] += preg_match_all('/^\|.*\|$/m', $scope) - 2;
    }

    return $rows;
}

/**
 * The guards of `out.php`.
 *
 * @return list<array{row: string, finds?: Closure(): list<string>, none?: string}>
 */
function outGuards(): array
{
    /** @var list<array{row: string, finds?: Closure(): list<string>, none?: string}> $guards */
    $guards = require __DIR__.'/out.php';

    return $guards;
}

it('names one guard for each out row of the Scope table, in its order, and no other', function (): void {
    $rows = scopeRows();
    $guards = array_column(outGuards(), 'row');

    expect(count($rows['in']) + count($rows['out']))->toBe($rows['all'])
        ->and($rows['in'])->not->toBeEmpty()
        ->and($rows['out'])->not->toBeEmpty()
        ->and($guards)->toHaveCount(count($rows['out']))
        ->and(array_unique($guards))->toBe($guards)
        ->and($guards)->each->not->toBe('')
        ->and(array_map(static fn (string $row, string $guard): string => str_starts_with($row, $guard) ? $guard : $row, $rows['out'], $guards))->toBe($guards);
});

it('gives each out row a check, or the reason why it has none, but not both', function (): void {
    foreach (outGuards() as $guard) {
        expect(array_diff(array_keys($guard), ['row', 'finds', 'none']))->toBe([], $guard['row'])
            ->and(array_key_exists('finds', $guard))->toBe(($guard['none'] ?? '') === '', $guard['row']);
    }
});

it('finds nothing of an out row in the package', function (Closure $finds): void {
    expect($finds())->toBe([]);
})->with(static function (): array {
    $checks = [];

    foreach (outGuards() as $guard) {
        if (isset($guard['finds'])) {
            $checks[$guard['row']] = [$guard['finds']];
        }
    }

    return $checks;
});
