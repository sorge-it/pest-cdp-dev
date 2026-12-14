<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;

/**
 * A browser other than Chrome, or `--browser` without a value, as in pest-plugin-browser.
 *
 * @internal
 */
final class BrowserNotSupportedException extends RuntimeException
{
    /**
     * The message of 5.3.0, which lists each browser that `--browser` takes: here Chrome only.
     */
    public static function unsupported(): self
    {
        return new self('The specified browser type is not supported. Supported types are: '.BrowserType::CHROME->value);
    }
}
