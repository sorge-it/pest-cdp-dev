<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use Closure;
use Pest\Factories\TestCaseMethodFactory;
use Pest\TestSuite;
use ReflectionFunction;

/**
 * Which tests are browser tests, as pest-plugin-browser 4.3.1 decides it: a file below
 * `tests/Browser/`, or a closure that calls `visit(`. Ported from its `Support\BrowserTestIdentifier`
 * (MIT, Pest and contributors).
 *
 * @internal
 */
final readonly class BrowserTestIdentifier
{
    public static function isBrowserTest(TestCaseMethodFactory $factory): bool
    {
        return self::usesBrowserFolder($factory) || self::usesVisit($factory->closure ?? static fn (): null => null);
    }

    private static function usesBrowserFolder(TestCaseMethodFactory $factory): bool
    {
        $suite = TestSuite::getInstance();

        return str_starts_with($factory->filename, $suite->rootPath.DIRECTORY_SEPARATOR.$suite->testPath.DIRECTORY_SEPARATOR.'Browser'.DIRECTORY_SEPARATOR);
    }

    /**
     * Reads the code of the closure for a call of `visit(`, also `Livewire::visit(`, as a token.
     */
    private static function usesVisit(Closure $closure): bool
    {
        $reflection = new ReflectionFunction($closure);
        $file = $reflection->getFileName();
        $lines = $file === false ? false : file($file);
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();

        if (! is_array($lines) || $start === false || $end === false || $end > count($lines)) {
            return false;
        }

        $tokens = token_get_all('<?php '.implode('', array_slice($lines, $start - 1, $end - $start + 1)));
        $count = count($tokens);

        for ($i = 1; $i < $count - 1; $i++) {
            $token = $tokens[$i];

            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || strtolower(ltrim($token[1], '\\')) !== 'visit' || $tokens[$i + 1] !== '(') {
                continue;
            }

            $before = $tokens[$i - 1];

            if (is_array($before) && $before[0] === T_DOUBLE_COLON && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][1] === 'Livewire') {
                return true;
            }

            return is_array($before) && $before[0] === T_WHITESPACE;
        }

        return false;
    }
}
