<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use InvalidArgumentException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Profiles\Flag;
use SorgeIt\PestPluginBrowserCdp\Profiles\Minimal;
use SorgeIt\PestPluginBrowserCdp\Profiles\Profile;
use SorgeIt\PestPluginBrowserCdp\Profiles\Switches;

/**
 * The flags of the browser: a profile, with flags added and removed. Not part of
 * `pest()->browser()`, which has no setting that pest-plugin-browser lacks; set them in
 * `tests/Pest.php`. A browser with other flags starts again at the next `visit()`.
 */
final class Chromium
{
    /**
     * The flags the package sets itself, and why no profile may set them.
     */
    private const array RESERVED = [
        '--remote-debugging-pipe' => 'the package speaks CDP over it',
        '--remote-debugging-port' => 'a port lets another process drive the browser',
        '--user-data-dir' => 'the package creates the directory and removes it',
    ];

    private static ?Profile $profile = null;

    /**
     * @var array<string, string> the name => the argument
     */
    private static array $added = [];

    /**
     * @var array<string, true> a name, or an argument with its value
     */
    private static array $removed = [];

    public static function useProfile(Profile $profile): void
    {
        foreach ($profile->flags() as $flag) {
            self::check($flag->argument);
        }

        self::$profile = $profile;
    }

    public static function profile(): Profile
    {
        return self::$profile ??= new Minimal;
    }

    /**
     * Adds each argument after the flags of the profile. One with the name of a flag there takes
     * its place: Chrome would take the last value anyway, such as of `--disable-features`.
     */
    public static function addArguments(string ...$arguments): void
    {
        foreach ($arguments as $argument) {
            self::check($argument);
            $name = new Flag($argument)->name();
            self::$added[$name] = $argument;
            unset(self::$removed[$name], self::$removed[$argument]);
        }
    }

    /**
     * Removes each flag of that name, or, given with its value, the flag with that value.
     */
    public static function removeArguments(string ...$arguments): void
    {
        foreach ($arguments as $argument) {
            self::check($argument);
            self::$removed[$argument] = true;
            $name = new Flag($argument)->name();

            if (isset(self::$added[$name]) && in_array($argument, [$name, self::$added[$name]], true)) {
                unset(self::$added[$name]);
            }
        }
    }

    /**
     * @internal the flags the browser starts with: with `headed()`, without the flags of the
     * profile that only a browser without a window gets
     *
     * @return list<string>
     */
    public static function arguments(): array
    {
        $arguments = [];
        $windowless = Playwright::isHeadless() ? [] : array_flip(Switches::HEADLESS);

        foreach (self::profile()->flags() as $flag) {
            if (! isset($windowless[$flag->name()]) && ! isset(self::$removed[$flag->name()]) && ! isset(self::$removed[$flag->argument]) && ! isset(self::$added[$flag->name()])) {
                $arguments[] = $flag->argument;
            }
        }

        return [...$arguments, ...array_values(self::$added)];
    }

    /**
     * Goes back to the profile `Minimal`, with nothing added or removed, such as after a test that
     * changed the flags.
     */
    public static function reset(): void
    {
        self::$profile = null;
        self::$added = [];
        self::$removed = [];
    }

    private static function check(string $argument): void
    {
        if (! str_starts_with($argument, '--')) {
            throw new InvalidArgumentException(sprintf('The argument `%s` is not a flag: a flag starts with --, and the package opens the first page itself.', $argument));
        }

        $name = new Flag($argument)->name();

        if (isset(self::RESERVED[$name])) {
            throw new InvalidArgumentException(sprintf('The package reserves the flag `%s`: %s.', $name, self::RESERVED[$name]));
        }
    }
}
