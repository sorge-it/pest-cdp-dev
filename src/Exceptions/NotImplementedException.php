<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use BadMethodCallException;

/**
 * A usage of pest-plugin-browser or Playwright that the section Scope of the README leaves out.
 *
 * @internal
 */
final class NotImplementedException extends BadMethodCallException
{
    public const string SCOPE = 'https://github.com/sorge-it/pest-plugin-browser-cdp#scope';

    /**
     * A usage out of scope, such as a setting for a browser other than Chrome, or an engine that
     * only an API outside pest-plugin-browser reaches.
     */
    public static function outOfScope(string $usage): self
    {
        return new self(sprintf('%s is out of scope for pest-plugin-browser-cdp. Scope: %s', $usage, self::SCOPE));
    }
}
