<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use BadMethodCallException;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/**
 * A method of pest-plugin-browser that this package does not have yet, or does not support.
 *
 * @internal
 */
final class NotImplementedException extends BadMethodCallException
{
    /**
     * The table of the README with each method of pest-plugin-browser and its state.
     */
    public const string TABLE = 'https://github.com/sorge-it/pest-plugin-browser-cdp#the-api-of-pest-plugin-browser';

    public const string SCOPE = 'https://github.com/sorge-it/pest-plugin-browser-cdp#scope';

    /**
     * The section of the README that names the arguments and the command-line options that are not
     * built.
     */
    public const string OPTIONS = 'https://github.com/sorge-it/pest-plugin-browser-cdp#what-it-does-not-do-yet';

    public static function method(string $class, string $method): self
    {
        if (in_array($method, PestPluginBrowser::OUT_OF_SCOPE[$class] ?? [], true)) {
            return self::outOfScope(sprintf('%s::%s() of pest-plugin-browser', $class, $method));
        }

        return new self(sprintf(
            '%s::%s() of pest-plugin-browser is not built in pest-plugin-browser-cdp yet. Each method and its state: %s',
            $class,
            $method,
            self::TABLE,
        ));
    }

    /**
     * A usage that the scope of the README leaves out, such as an engine that only an API outside
     * pest-plugin-browser reaches.
     */
    public static function outOfScope(string $usage): self
    {
        return new self(sprintf('%s is out of scope for pest-plugin-browser-cdp. Scope: %s', $usage, self::SCOPE));
    }

    public static function usage(string $usage): self
    {
        return new self(sprintf('%s is not built in pest-plugin-browser-cdp yet. What it does not do yet: %s', $usage, self::OPTIONS));
    }

    /**
     * An option of the command line of pest-plugin-browser, such as `--headed`.
     */
    public static function commandOption(string $option): self
    {
        return new self(sprintf('The option `%s` is not built in pest-plugin-browser-cdp yet. What it does not do yet: %s', $option, self::OPTIONS));
    }

    /**
     * @param  string  $of  the call, such as `goto()`
     */
    public static function option(int|string $option, string $of): self
    {
        return self::usage(sprintf('The option `%s` of %s', $option, $of));
    }
}
