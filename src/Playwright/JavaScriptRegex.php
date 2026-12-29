<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A regular expression of JavaScript for PCRE, with `~` as the delimiter.
 *
 * @internal
 */
final readonly class JavaScriptRegex
{
    /** The flags `g` and `d` do not change a test. */
    public static function from(string $source, string $flags): string
    {
        $regex = '~'.self::pattern($source).'~Du'.implode('', array_intersect(['i', 'm', 's'], str_split($flags))).(str_contains($flags, 'y') ? 'A' : '');

        return self::isValid($regex) ? $regex : throw new BrowserException(sprintf('Invalid regular expression: /%s/%s', $source, $flags));
    }

    /** The source without the delimiters. */
    public static function pattern(string $source): string
    {
        return (string) preg_replace_callback('~\\\\u\{([0-9a-f]+)\}|\\\\u([0-9a-f]{4})|\\\\.|\[\^\]|\~~is', static fn (array $match): string => match (true) {
            ($match[2] ?? '') !== '' => '\x{'.$match[2].'}',
            ($match[1] ?? '') !== '' => '\x{'.$match[1].'}',
            $match[0] === '[^]' => '[\s\S]',
            $match[0] === '~' => '\~',
            default => $match[0],
        }, $source);
    }

    public static function isValid(string $regex): bool
    {
        return Quietly::run(static fn (): int|false => preg_match($regex, '')) !== false;
    }
}
