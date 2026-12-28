<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The script that gives a document the object `playwright` for the console of the browser.
 *
 * @internal
 */
final class ConsoleApi
{
    /** The call of `console.js` without its last argument, read once for the process. */
    private static ?string $call = null;

    /**
     * @param  string  $testId  the attributes of a test id, with commas between them
     * @param  list<array{name: string, source: string, contentScript: bool}>  $engines  the selector engines of the context
     */
    public static function source(string $testId, array $engines): string
    {
        self::$call ??= sprintf('(%s)(%s, %s, %s, ', self::read('console'), Locator::source(false, true), self::read('preview'), self::read('locators'));

        return self::$call.json_encode(['testId' => $testId, 'custom' => $engines], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).');';
    }

    private static function read(string $name): string
    {
        return rtrim((string) file_get_contents(sprintf('%s/%s.js', __DIR__, $name)));
    }
}
