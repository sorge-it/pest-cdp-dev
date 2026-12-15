<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Pest\Factories\TestCaseMethodFactory;
use Pest\TestSuite;
use ReflectionFunction;

/**
 * Which tests are browser tests, as pest-plugin-browser decides it: a file below
 * `tests/Browser/`, or a closure that calls `visit(`; and, as 5.3.0, which call `debug(`. Ported
 * from its `Support\BrowserTestIdentifier` (MIT, Pest and contributors).
 *
 * @internal
 */
final readonly class BrowserTestIdentifier
{
    public static function isBrowserTest(TestCaseMethodFactory $factory): bool
    {
        return self::usesBrowserFolder($factory) || self::usesVisit(self::tokens($factory));
    }

    /**
     * A closure with a call of `debug(`, on anything, such as `->debug()` of a page.
     */
    public static function isDebugTest(TestCaseMethodFactory $factory): bool
    {
        $tokens = self::tokens($factory);

        return array_any(array_keys($tokens), fn (int $i): bool => self::calls($tokens, $i, 'debug'));
    }

    private static function usesBrowserFolder(TestCaseMethodFactory $factory): bool
    {
        $suite = TestSuite::getInstance();

        return str_starts_with($factory->filename, $suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath.DIRECTORY_SEPARATOR.'Browser'.DIRECTORY_SEPARATOR);
    }

    /**
     * A call of `visit(` after white space, `(`, `,` or `:`, or `Livewire::visit(`, as 5.3.0 reads
     * it.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function usesVisit(array $tokens): bool
    {
        foreach (array_keys($tokens) as $i) {
            if (! self::calls($tokens, $i, 'visit')) {
                continue;
            }

            $before = $tokens[$i - 1];

            if (is_array($before) && $before[0] === T_DOUBLE_COLON && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][1] === 'Livewire') {
                return true;
            }

            return is_array($before) ? $before[0] === T_WHITESPACE : in_array($before, ['(', ',', ':'], true);
        }

        return false;
    }

    /**
     * Whether the token at the index is the name, in any case, before a `(`.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     */
    private static function calls(array $tokens, int $i, string $name): bool
    {
        $token = $tokens[$i];

        return is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) && strtolower(ltrim($token[1], '\\')) === $name && ($tokens[$i + 1] ?? null) === '(';
    }

    /**
     * The tokens of the code of the closure, after the open tag; none when its file cannot be read.
     *
     * @return list<array{int, string, int}|string>
     */
    private static function tokens(TestCaseMethodFactory $factory): array
    {
        $reflection = new ReflectionFunction($factory->closure ?? static fn (): null => null);
        $file = $reflection->getFileName();
        $lines = $file === false ? false : file($file);
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();

        if (! is_array($lines) || $start === false || $end === false || $end > count($lines)) {
            return [];
        }

        return token_get_all('<?php '.implode('', array_slice($lines, $start - 1, $end - $start + 1)));
    }
}
