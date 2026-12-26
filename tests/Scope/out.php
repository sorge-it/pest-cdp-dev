<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\CdpBrowserInstaller\CommandLine;
use SorgeIt\CdpBrowserInstaller\Installer;
use SorgeIt\CdpBrowserInstaller\InstallerException;
use SorgeIt\CdpBrowserInstaller\Libc;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Contracts\HttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\LaravelHttpServer;
use SorgeIt\PestPluginBrowserCdp\Drivers\NullableHttpServer;
use SorgeIt\PestPluginBrowserCdp\Enums\BrowserType;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserNotSupportedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Execution;
use SorgeIt\PestPluginBrowserCdp\Playwright\BrowserFactory;
use SorgeIt\PestPluginBrowserCdp\Playwright\Client;
use SorgeIt\PestPluginBrowserCdp\Playwright\ContextOptions;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Plugin;
use SorgeIt\PestPluginBrowserCdp\Profiles\Minimal;
use SorgeIt\PestPluginBrowserCdp\Profiles\Profile;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;

/*
 * A guard for each row out of scope, in table order: the README, then the rules of the repository
 * in CONTRIBUTING. `row` starts the row. `finds` returns what the package has of the row, and that
 * must be nothing. `none` says why a row has no check.
 */

/**
 * The methods of `Configuration` of these names that the package has, or that do not fail with
 * the message of a method out of scope.
 *
 * @return list<string>
 */
$refused = static function (string ...$methods): array {
    $found = [];

    foreach ($methods as $method) {
        try {
            pest()->browser()->{$method}();
            $found[] = $method.'() runs';
        } catch (NotImplementedException $notImplementedException) {
            if ($notImplementedException->getMessage() !== 'Configuration::'.$method.'() of pest-plugin-browser is out of scope for pest-plugin-browser-cdp. Scope: '.NotImplementedException::SCOPE) {
                $found[] = $method.'() fails with: '.$notImplementedException->getMessage();
            }
        }

        if (new ReflectionClass(Configuration::class)->hasMethod($method)) {
            $found[] = 'Configuration::'.$method.'()';
        }
    }

    return $found;
};

/**
 * The option of `visit()` of this name with this value, if the checks of a context take it or do
 * not fail with the message of an option out of scope.
 *
 * @return list<string>
 */
$refusedOption = static function (string $option, mixed $value): array {
    try {
        ContextOptions::context([$option => $value]);

        return [$option.' is taken'];
    } catch (NotImplementedException $notImplementedException) {
        return $notImplementedException->getMessage() === 'The option `'.$option.'` of `visit()` is out of scope for pest-plugin-browser-cdp. Scope: '.NotImplementedException::SCOPE
            ? []
            : [$option.' fails with: '.$notImplementedException->getMessage()];
    }
};

return [
    [
        'row' => 'A second profile in the package',
        'finds' => static fn (): array => array_values(array_filter(
            sourceClasses(),
            static fn (string $class): bool => is_subclass_of($class, Profile::class) && $class !== Minimal::class,
        )),
    ],
    [
        'row' => 'A public method that pest-plugin-browser does not have',
        'finds' => static function (): array {
            $found = [];

            foreach (PestPluginBrowser::METHODS as $class => $methods) {
                $ours = 'SorgeIt\\PestPluginBrowserCdp\\'.$class;

                if (! class_exists($ours) && ! trait_exists($ours)) {
                    continue;
                }

                $original = array_map(static fn (string $method): string => str_replace('static ', '', $method), $methods);
                $reflection = new ReflectionClass($ours);

                // The `__call()` of `Configuration` and `Api\Webpage` and the `__callStatic()` of
                // `Playwright` only throw, as the row says. The other classes with a `__call()`
                // hand the call to the page.
                $throwing = ['Configuration' => '__call', 'Api\Webpage' => '__call', 'Playwright\Playwright' => '__callStatic'];

                if (isset($throwing[$class]) && (string) $reflection->getMethod($throwing[$class])->getReturnType() !== 'never') {
                    $found[] = $class.'::'.$throwing[$class].'()';
                }

                foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if (! str_starts_with($method->getName(), '__') && ! in_array($method->getName(), $original, true)) {
                        $found[] = $class.'::'.$method->getName().'()';
                    }
                }
            }

            return $found;
        },
    ],
    [
        'row' => 'A Laravel binding',
        'finds' => static function (): array {
            $src = (string) realpath(dirname(__DIR__, 2).'/src');
            $found = array_values(array_filter(sourceClasses(), static fn (string $class): bool => is_subclass_of($class, ServiceProvider::class)));

            foreach (phpFilesBelow($src) as $file) {
                if (str_contains(substr($file, strlen($src)), '/config/')) {
                    $found[] = $file;
                }
            }

            if (is_dir(dirname(__DIR__, 2).'/config')) {
                $found[] = 'config/';
            }

            if (array_key_exists('laravel', (array) (composerJson()['extra'] ?? []))) {
                $found[] = 'extra.laravel';
            }

            return $found;
        },
    ],
    [
        'row' => 'A driver in the package for an app other than Laravel',
        'finds' => static fn (): array => array_values(array_filter(
            sourceClasses(),
            static fn (string $class): bool => is_subclass_of($class, HttpServer::class) && ! in_array($class, [LaravelHttpServer::class, NullableHttpServer::class], true),
        )),
    ],
    [
        // No Revolt event loop: neither a requirement nor a name of amphp or Revolt in src/.
        'row' => 'A server of your own in the test process on amphp',
        'finds' => static fn (): array => [
            ...array_values(array_filter(
                array_map(strval(...), array_keys((array) (composerJson()['require'] ?? []))),
                static fn (string $package): bool => str_starts_with($package, 'amphp/') || str_starts_with($package, 'revolt/'),
            )),
            ...array_values(array_filter(
                phpFilesBelow(__DIR__.'/../../src'),
                static fn (string $file): bool => preg_match('/\b(Amp|Revolt)\\\\/', (string) file_get_contents($file)) === 1,
            )),
        ],
    ],
    [
        'row' => '`BrowserFactory::prelaunch()` and `Artifact::contents()`',
        'finds' => static function (): array {
            $found = [];

            foreach (['Artifact', 'Browser', 'BrowserFactory', 'Context', 'Element', 'InitScript', 'JSHandle', 'Locator', 'Page', 'Tracing'] as $class) {
                foreach (['__call', 'prelaunch', 'contents', ...$class === 'Page' ? [] : ['keyDown', 'keyUp']] as $method) {
                    if (method_exists('SorgeIt\\PestPluginBrowserCdp\\Playwright\\'.$class, $method)) {
                        $found[] = "Playwright\\{$class}::{$method}()";
                    }
                }
            }

            return $found;
        },
    ],
    [
        'row' => 'Any other call of `Playwright\Client`',
        'finds' => static function (): array {
            $found = array_values(array_diff(get_class_methods(Client::class), ['instance', 'execute']));

            foreach (['click', 'clockPauseAt'] as $method) {
                try {
                    iterator_to_array(Client::instance()->execute('page@none', $method));
                    $found[] = $method.' runs';
                } catch (NotImplementedException) {
                    continue;
                } catch (ExpectationFailedException $expectationFailedException) {
                    $found[] = $method.' fails with: '.$expectationFailedException->getMessage();
                }
            }

            return $found;
        },
    ],
    [
        'row' => 'The other methods of `Execution`, and `PlaywrightNotInstalledException`',
        'finds' => static fn (): array => [...array_values(array_diff(get_class_methods(Execution::class), ['instance', 'waitForExpectation'])), ...array_values(array_filter(
            array_merge(...array_map(
                static fn (string $name): array => ['SorgeIt\\PestPluginBrowserCdp\\'.$name, 'Pest\\Browser\\'.$name],
                ['Exceptions\PlaywrightNotInstalledException', 'Exceptions\PlaywrightOutdatedException', 'Exceptions\PortNotFoundException', 'Exceptions\ServerNotFoundException'],
            )),
            class_exists(...),
        ))],
    ],
    [
        'row' => 'The option `clientCertificates` of `visit()`',
        'finds' => static fn (): array => $refusedOption('clientCertificates', [['origin' => 'https://example.test', 'cert' => 'Y2VydA==', 'key' => 'a2V5']]),
    ],
    [
        'row' => 'The option `recordVideo` of `visit()`',
        'finds' => static fn (): array => $refusedOption('recordVideo', ['dir' => '/videos']),
    ],
    [
        'row' => 'The engine `aria-template=`',
        'none' => 'The engine would live in the JavaScript of the locator; EngineTest checks in a page that a selector with it throws.',
    ],
    [
        'row' => 'A pin file other than `.chrome-version`',
        'finds' => static function (): array {
            // The one call of the installer in src/ names the pin file of the installer; no other
            // call takes a pin.
            $src = implode("\n", array_map(file_get_contents(...), phpFilesBelow(dirname(__DIR__, 2).'/src')));
            preg_match_all('/->binaries\((.*?),/', $src, $calls);
            preg_match_all('/\bPin::(?!FILE\b)\w+|(?<!clock\(\))->(?:paths|install|isInstalled)\(/', $src, $others);

            $found = [...($calls[1] === [] ? ['no call of binaries()'] : array_values(array_diff($calls[1], ['Pin::FILE']))), ...$others[0]];
            // In a directory without the pin file, the browser fails and names the file. The
            // browser of the system skips the pin file, so the check runs without it.
            $own = [Installer::OWN_CHROME => getenv(Installer::OWN_CHROME), Installer::OWN_CHROMEDRIVER => getenv(Installer::OWN_CHROMEDRIVER)];
            $directory = (string) getcwd();
            chdir(userDataDirectories());

            foreach (array_keys($own) as $name) {
                putenv($name);
            }

            // On musl the installer refuses the pinned pair before it reads a pin file.
            $message = Libc::detect(new CommandLine) ? Libc::REFUSAL : 'There is no pin file at .chrome-version';

            try {
                Worker::binary();
                $found[] = 'a browser without .chrome-version in the directory of the run';
            } catch (InstallerException $installerException) {
                if (! str_contains($installerException->getMessage(), $message)) {
                    $found[] = $installerException->getMessage();
                }
            } finally {
                chdir($directory);

                foreach ($own as $name => $value) {
                    putenv($value === false ? $name : $name.'='.$value);
                }
            }

            return $found;
        },
    ],
    [
        'row' => '`Configuration::inFirefox()` and `Configuration::inSafari()`',
        'finds' => static function () use ($refused): array {
            $found = $refused('inFirefox', 'inSafari');
            $calls = [
                '--browser firefox' => static fn (): array => new Plugin()->handleArguments(['vendor/bin/pest', '--browser', 'firefox']),
                '--browser safari' => static fn (): array => new Plugin()->handleArguments(['vendor/bin/pest', '--browser', 'safari']),
                'Playwright::setDefaultBrowserType(FIREFOX)' => static function (): void {
                    Playwright::setDefaultBrowserType(BrowserType::FIREFOX);
                },
                'Playwright::browser(SAFARI)' => static fn (): BrowserFactory => Playwright::browser(BrowserType::SAFARI),
            ];

            foreach ($calls as $name => $call) {
                try {
                    $call();
                    $found[] = $name.' runs';
                } catch (BrowserNotSupportedException $browserNotSupportedException) {
                    if ($browserNotSupportedException->getMessage() !== 'The specified browser type is not supported. Supported types are: chrome') {
                        $found[] = $name.' fails with: '.$browserNotSupportedException->getMessage();
                    }
                }
            }

            return [...$found, ...(Playwright::defaultBrowserType() === BrowserType::CHROME ? [] : ['the default browser type '.Playwright::defaultBrowserType()->value])];
        },
    ],
    [
        'row' => 'Windows',
        'finds' => static fn (): array => array_key_exists('ext-posix', (array) (composerJson()['require'] ?? [])) ? [] : ['require without ext-posix'],
    ],
    [
        'row' => 'PHP below 8.4',
        'finds' => static function (): array {
            $php = ((array) (composerJson()['require'] ?? []))['php'] ?? null;

            return is_string($php) && preg_match('/^\^(\d+\.\d+)$/', $php, $version) === 1 && version_compare($version[1], '8.4', '>=') ? [] : ['require.php '.json_encode($php)];
        },
    ],
    [
        'row' => 'A differential test against pest-plugin-browser',
        'finds' => static function (): array {
            $composer = composerJson();
            $found = array_values(array_filter(
                ['require', 'require-dev'],
                static fn (string $key): bool => array_key_exists('pestphp/pest-plugin-browser', (array) ($composer[$key] ?? [])),
            ));

            // The demo runs the original beside the suite, by hand and in CI; no file of the tests
            // may run it or fetch the original. This file names both for this check.
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $entry) {
                assert($entry instanceof SplFileInfo);
                $file = $entry->getPathname();

                if ($file !== __FILE__ && preg_match('/\bdemo\b|pest-plugin-browser\.git|create-project|composer require/i', (string) file_get_contents($file)) === 1) {
                    $found[] = $file;
                }
            }

            return $found;
        },
    ],
    [
        'row' => 'A package in `require`',
        'finds' => static function (): array {
            /** @var array{packages: list<array{name: string, autoload?: array{psr-4?: array<string, mixed>, psr-0?: array<string, mixed>}}>} $installed the format of Composer 2 */
            $installed = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
            $prefixes = [];

            foreach ($installed['packages'] as $package) {
                $prefixes[$package['name']] = array_filter([...array_keys($package['autoload']['psr-4'] ?? []), ...array_keys($package['autoload']['psr-0'] ?? [])]);
            }

            $names = [];
            $strings = [];

            foreach (phpFilesBelow(dirname(__DIR__, 2).'/src') as $file) {
                foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
                    if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                        $names[] = ltrim($token->text, '\\');
                    } elseif ($token->is(T_STRING)) {
                        $strings[] = $token->text;
                    }
                }
            }

            $composer = composerJson();
            /** @var array<string, string> $require each package by its name */
            $require = $composer['require'];
            $unused = [];

            foreach (array_keys($require) as $package) {
                $used = match (true) {
                    $package === 'php' => true,
                    // An extension is used through one of its functions or classes.
                    str_starts_with($package, 'ext-') => array_intersect([...get_extension_funcs(substr($package, 4)) ?: [], ...new ReflectionExtension(substr($package, 4))->getClassNames()], [...$strings, ...$names]) !== [],
                    // The composer plugin of Pest loads the plugins that `extra.pest.plugins` names.
                    $package === 'pestphp/pest-plugin' => data_get($composer, 'extra.pest.plugins') !== null,
                    default => array_filter($names, static fn (string $name): bool => array_filter($prefixes[$package] ?? [], static fn (string $prefix): bool => str_starts_with($name, $prefix)) !== []) !== [],
                };

                if (! $used) {
                    $unused[] = $package;
                }
            }

            return $unused;
        },
    ],
];
