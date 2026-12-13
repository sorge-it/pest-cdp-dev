<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\NoResponseAvailable;
use HeadlessChromium\Exception\OperationTimedOut;
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\UserDataDirectory;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use Throwable;

/**
 * A browser context of CDP: its own cookies, storage and cache, as a context of Playwright. Each
 * page of it gets the emulation, the position and the network of the options of
 * `ContextOptions`; the permissions hold for each origin.
 *
 * @internal
 */
final class Context
{
    /**
     * The permissions of Playwright and those of Chrome that each grants, as `doGrantPermissions()`
     * of Playwright 1.65.1 maps them.
     *
     * @var array<string, list<string>>
     */
    private const array PERMISSIONS = [
        'geolocation' => ['geolocation'],
        'midi' => ['midi'],
        'notifications' => ['notifications'],
        'camera' => ['videoCapture'],
        'microphone' => ['audioCapture'],
        'background-sync' => ['backgroundSync'],
        'ambient-light-sensor' => ['sensors'],
        'accelerometer' => ['sensors'],
        'gyroscope' => ['sensors'],
        'magnetometer' => ['sensors'],
        'clipboard-read' => ['clipboardReadWrite'],
        'clipboard-write' => ['clipboardSanitizedWrite'],
        'payment-handler' => ['paymentHandler'],
        'midi-sysex' => ['midiSysex'],
        'storage-access' => ['storageAccess'],
        'local-fonts' => ['localFonts'],
        'local-network-access' => ['localNetworkAccess', 'localNetwork', 'loopbackNetwork'],
        'screen-wake-lock' => ['wakeLockScreen'],
    ];

    /**
     * The largest `expires` of a cookie, the end of the year 9999, as in Playwright.
     */
    private const int MAX_COOKIE_EXPIRES = 253_402_300_799;

    /**
     * @var list<string>
     */
    private array $initScripts = [];

    /**
     * @var list<Page>
     */
    private array $pages = [];

    private bool $offline;

    /**
     * The directory of the downloads, in the profile of the browser; null while they are denied.
     */
    private ?string $downloads = null;

    /**
     * @param  array<string, mixed>  $options  as `ContextOptions::context()` gives them
     */
    private function __construct(
        private readonly Chrome $chrome,
        private readonly string $id,
        private readonly array $options,
    ) {
        $this->offline = ($options['offline'] ?? false) === true;
    }

    /**
     * Checks the options as Playwright checks those of a new context, with its messages, before the
     * context exists.
     *
     * @param  array<array-key, mixed>  $options  the context options of Playwright
     */
    public static function create(Chrome $chrome, array $options): self
    {
        $options = ContextOptions::context($options);

        // Playwright names an unknown permission when it grants the permissions, after the context
        // exists; here no context is left behind for it.
        foreach (self::permissions($options) as $permission) {
            if (! isset(self::PERMISSIONS[$permission])) {
                throw new BrowserException('Unknown permission: '.$permission);
            }
        }

        $result = $chrome->send('Target.createBrowserContext', ['disposeOnDetach' => false]);

        return new self($chrome, Call::string($result, 'browserContextId'), $options);
    }

    /**
     * As `initialize()` of Playwright: the downloads, the block of service workers, and the
     * permissions for every origin. Chrome before `localNetwork` and `loopbackNetwork` refuses
     * them; then they go again with `localNetworkAccess` alone, as in Playwright.
     */
    public function initialize(): void
    {
        $downloads = $this->options['acceptDownloads'] ?? 'accept';

        if ($downloads !== 'internal-browser-default') {
            $this->downloads = $downloads === 'accept' ? $this->chrome->profile().'/downloads/'.$this->id : null;
            $this->chrome->send('Browser.setDownloadBehavior', [
                'behavior' => $downloads === 'accept' ? 'allowAndName' : 'deny',
                'browserContextId' => $this->id,
                ...($this->downloads === null ? [] : ['downloadPath' => $this->downloads]),
                'eventsEnabled' => true,
            ]);
        }

        if (($this->options['serviceWorkers'] ?? 'allow') === 'block') {
            $this->initScripts[] = ContextOptions::BLOCK_SERVICE_WORKERS;
        }

        if (! isset($this->options['permissions'])) {
            return;
        }

        try {
            $this->grant(self::PERMISSIONS);
        } catch (BrowserException) {
            $this->grant(['local-network-access' => ['localNetworkAccess']] + self::PERMISSIONS);
        }
    }

    /**
     * The directory where a download of the context goes, as a file named by its id; null while
     * the context denies downloads. It goes with the context.
     */
    public function downloads(): ?string
    {
        return $this->downloads;
    }

    /**
     * Sets the cookies in the context, as `addCookies()` of Playwright: the first wrong value fails
     * with the message of the validator, a wrong combination of fields with the message of
     * `rewriteCookies()`.
     *
     * @param  array<array-key, mixed>  $cookies
     */
    public function addCookies(array $cookies): void
    {
        $cookies = Validator::array($cookies, 'cookies', $this->cookie(...));

        $this->chrome->send('Storage.setCookies', [
            'cookies' => array_map($this->chromeCookie(...), array_map($this->rewriteCookie(...), $cookies)),
            'browserContextId' => $this->id,
        ]);
    }

    /**
     * Takes each page of the context off the network, or puts it back, as `setOffline()` of
     * Playwright; a later page follows.
     */
    public function setOffline(bool $offline): void
    {
        if ($offline === $this->offline) {
            return;
        }

        // First, so a frame of another site that attaches during the calls gets the new state.
        $this->offline = $offline;

        foreach ($this->pages as $page) {
            $this->emulateNetwork($page, $offline);
        }
    }

    /**
     * @param  string|null  $host  the host of `withHost()`, which a path of `navigate()` keeps
     */
    public function newPage(?string $host = null): Page
    {
        $result = $this->chrome->send('Target.createTarget', ['url' => 'about:blank', 'browserContextId' => $this->id]);
        $targetId = Call::string($result, 'targetId');
        try {
            $cdpPage = $this->chrome->browser()->getPage($targetId);
        } catch (OperationTimedOut|NoResponseAvailable) {
            throw new TimeoutException(sprintf('The browser did not set up the page %s within %d ms.', $targetId, Defaults::callTimeout()));
        } catch (CommunicationException $communicationException) {
            throw new BrowserException(sprintf('The page %s could not be set up: %s', $targetId, $communicationException->getMessage()), previous: $communicationException);
        }

        if (! $cdpPage instanceof CdpPage) {
            throw new BrowserException(sprintf('The target %s is not a page.', $targetId));
        }

        $session = $cdpPage->getSession();
        $connection = $this->chrome->connection();
        // As Playwright without a handler: each dialog is dismissed, a `beforeunload` accepted.
        $session->on('method:Page.javascriptDialogOpening', static function (array $params) use ($connection, $session): void {
            $connection->sendWithoutAnswer($session, new Message('Page.handleJavaScriptDialog', ['accept' => ($params['type'] ?? null) === 'beforeunload']));
        });

        $page = new Page($cdpPage, $this, $host);
        // chrome-php enables the network, and each event of a request then carries its whole body:
        // a form post of 25 MB took more than 128 MB of memory to read. Nothing here listens to
        // it; `networkidle` comes from `Page.lifecycleEvent`.
        $page->send('Network.disable');
        // For `Inspector.targetCrashed`: a crashed page then fails at once, not at the timeout.
        $page->send('Inspector.enable');
        // As 5.3.0: the reports of `InitScript` come to PHP, so a navigation or page code cannot
        // take them away.
        $page->send('Runtime.addBinding', ['name' => InitScript::BINDING_NAME]);
        // As Playwright: each page has the focus, also behind another tab, so a field keeps its
        // caret between two calls and fires no extra `blur` or `focus`.
        $page->send('Emulation.setFocusEmulationEnabled', ['enabled' => true]);
        $this->emulate($page);

        foreach ($this->initScripts as $script) {
            $page->send('Page.addScriptToEvaluateOnNewDocument', ['source' => $script]);
        }

        // As `crPage.ts`: a frame of another site runs in its own process, and comes as a target
        // of its own, which `FrameManager` sets up and lets run.
        $page->send('Target.setAutoAttach', FrameManager::AUTO_ATTACH);
        $this->pages[] = $page;

        return $page;
    }

    /**
     * Runs the script in each document of this context before its own scripts, from the next
     * document on, as in Playwright.
     */
    public function addInitScript(string $script): void
    {
        $this->initScripts[] = $script;

        foreach ($this->pages as $page) {
            $page->send('Page.addScriptToEvaluateOnNewDocument', ['source' => $script]);
        }
    }

    /**
     * Closes the context and its pages. A call after the browser ended does nothing.
     */
    public function close(): void
    {
        if (! $this->chrome->isRunning()) {
            return;
        }

        try {
            $this->chrome->send('Target.disposeBrowserContext', ['browserContextId' => $this->id]);
        } catch (Throwable) {
            // The browser ends at the end of the run in any case.
        }

        if ($this->downloads !== null) {
            UserDataDirectory::remove($this->downloads);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * The calls that set up a frame of another site in its own process, as `crPage.ts` sets up
     * each session of a page: the emulation of the context, the network, the binding of the
     * reports and the init scripts.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function frameSetup(): array
    {
        return [
            ...$this->emulation(),
            ...($this->offline ? $this->network(true) : []),
            ['Runtime.addBinding', ['name' => InitScript::BINDING_NAME]],
            ...array_map(static fn (string $script): array => ['Page.addScriptToEvaluateOnNewDocument', ['source' => $script]], $this->initScripts),
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private static function permissions(array $options): array
    {
        /** @var list<string> $permissions */
        $permissions = $options['permissions'] ?? [];

        return $permissions;
    }

    /**
     * As `Network.emulateNetworkConditions` of `crNetworkManager.ts`: a latency of 0 and a
     * throughput of -1 remove any throttling. Chrome stops a request of the page itself, such as a
     * `fetch()`, only while the domain `Network` is on, so it is on only while the page is offline,
     * as in Playwright: its requests then end before the network (P1). As in `crNetworkManager.ts`,
     * each frame of another site gets the calls in its own session.
     */
    private function emulateNetwork(Page $page, bool $offline): void
    {
        foreach ($this->network($offline) as [$method, $params]) {
            $page->send($method, $params);

            foreach ($page->frames()->sessions() as $session) {
                try {
                    Call::send($session, $method, $params);
                } catch (BrowserException|GoneException) {
                    // As `_forEachSession()`: a frame of another site that just left takes nothing.
                }
            }
        }
    }

    /**
     * @return list<array{string, array<string, mixed>}>
     */
    private function network(bool $offline): array
    {
        $conditions = ['Network.emulateNetworkConditions', ['offline' => $offline, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]];

        return $offline ? [['Network.enable', []], $conditions] : [$conditions, ['Network.disable', []]];
    }

    /**
     * As the type `SetNetworkCookie` of the protocol of Playwright: the fields it knows, in its
     * order; any other is dropped.
     *
     * @return array<string, string|float|bool>
     */
    private function cookie(mixed $value, string $path): array
    {
        $cookie = Validator::object($value, $path);
        $string = Validator::string(...);
        $boolean = Validator::boolean(...);

        return array_filter([
            'name' => Validator::required($cookie, 'name', $path, 'string', $string),
            'value' => Validator::required($cookie, 'value', $path, 'string', $string),
            'url' => Validator::optional($cookie, 'url', $path, $string),
            'domain' => Validator::optional($cookie, 'domain', $path, $string),
            'path' => Validator::optional($cookie, 'path', $path, $string),
            'expires' => Validator::optional($cookie, 'expires', $path, Validator::float(...)),
            'httpOnly' => Validator::optional($cookie, 'httpOnly', $path, $boolean),
            'secure' => Validator::optional($cookie, 'secure', $path, $boolean),
            'sameSite' => Validator::optional($cookie, 'sameSite', $path, static fn (mixed $sameSite, string $at): string => Validator::enum($sameSite, $at, ['Strict', 'Lax', 'None'])),
            'partitionKey' => Validator::optional($cookie, 'partitionKey', $path, $string),
            '_crHasCrossSiteAncestor' => Validator::optional($cookie, '_crHasCrossSiteAncestor', $path, $boolean),
        ], static fn (string|float|bool|null $field): bool => $field !== null);
    }

    /**
     * As `rewriteCookies()` of Playwright: a cookie needs a URL or a domain with a path, and a URL
     * gives the domain, the path and `secure`. A field that JavaScript reads as false, such as an
     * empty string, counts as missing.
     *
     * @param  array<string, string|float|bool>  $cookie
     * @return array<string, string|float|bool>
     */
    private function rewriteCookie(array $cookie): array
    {
        $url = (string) ($cookie['url'] ?? '');
        $expires = (float) ($cookie['expires'] ?? 0);
        $name = (string) $cookie['name'];

        match (true) {
            $url === '' && (($cookie['domain'] ?? '') === '' || ($cookie['path'] ?? '') === '') => throw new BrowserException('Cookie should have a url or a domain/path pair'),
            $url !== '' && ($cookie['domain'] ?? '') !== '' => throw new BrowserException('Cookie should have either url or domain'),
            $url !== '' && ($cookie['path'] ?? '') !== '' => throw new BrowserException('Cookie should have either url or path'),
            $expires < 0 && $expires !== -1.0, $expires > self::MAX_COOKIE_EXPIRES => throw new BrowserException('Cookie should have a valid expires, only -1 or a positive number for the unix timestamp in seconds is allowed'),
            $url === 'about:blank' => throw new BrowserException(sprintf('Blank page can not have cookie "%s"', $name)),
            str_starts_with($url, 'data:') => throw new BrowserException(sprintf('Data URL page can not have cookie "%s"', $name)),
            default => null,
        };

        if ($url === '') {
            return $cookie;
        }

        // As `new URL()`, which fails on a URL without a scheme.
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'])) {
            throw new BrowserException('Invalid URL');
        }

        $path = $parts['path'] ?? '/';

        return [
            ...$cookie,
            'domain' => strtolower($parts['host'] ?? ''),
            'path' => substr($path, 0, (int) strrpos($path, '/') + 1),
            'secure' => strtolower($parts['scheme']) === 'https',
        ];
    }

    /**
     * As `toChromiumCookie()` of Playwright: the fields of `Network.CookieParam`, with the
     * partition key as its top-level site.
     *
     * @param  array<string, string|float|bool>  $cookie
     * @return array<string, mixed>
     */
    private function chromeCookie(array $cookie): array
    {
        $partitionKey = $cookie['partitionKey'] ?? '';
        $crossSite = $cookie['_crHasCrossSiteAncestor'] ?? true;
        unset($cookie['partitionKey'], $cookie['_crHasCrossSiteAncestor']);

        return $partitionKey === '' ? $cookie : [...$cookie, 'partitionKey' => ['topLevelSite' => $partitionKey, 'hasCrossSiteAncestor' => $crossSite]];
    }

    /**
     * Sends `Browser.grantPermissions` for every origin with the permissions of Chrome that the
     * table gives.
     *
     * @param  array<string, list<string>>  $table
     */
    private function grant(array $table): void
    {
        $this->chrome->send('Browser.grantPermissions', [
            'browserContextId' => $this->id,
            'permissions' => array_merge(...array_map(static fn (string $permission): array => $table[$permission], self::permissions($this->options))),
        ]);
    }

    /**
     * As `_initialize()` of a frame session of Playwright, for the main frame: the viewport and
     * the screen, unless `noDefaultViewport`, then the emulation of each session.
     */
    private function emulate(Page $page): void
    {
        /** @var array{width: int, height: int}|null $viewport */
        $viewport = $this->options['viewport'] ?? null;

        if ($viewport !== null) {
            /** @var array{width: int, height: int} $screen */
            $screen = $this->options['screen'] ?? $viewport;
            $page->emulateViewport($viewport['width'], $viewport['height'], $screen);
        }

        foreach ($this->emulation() as [$method, $params]) {
            $page->send($method, $params);
        }

        if ($this->offline) {
            $this->emulateNetwork($page, true);
        }
    }

    /**
     * The emulation of the context for each session of a page, in the order of `_initialize()` of a
     * frame session of Playwright, without the viewport and the network, which belong to the tab.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function emulation(): array
    {
        $option = fn (string $name): mixed => $this->options[$name] ?? null;
        $locale = $option('locale');
        $userAgent = $option('userAgent');

        /** @var list<array{string, array<string, mixed>}> $calls */
        $calls = array_values(array_filter([
            $option('bypassCSP') === true ? ['Page.setBypassCSP', ['enabled' => true]] : null,
            $option('ignoreHTTPSErrors') === true ? ['Security.setIgnoreCertificateErrors', ['ignore' => true]] : null,
            $option('hasTouch') === true ? ['Emulation.setTouchEmulationEnabled', ['enabled' => true]] : null,
            $option('javaScriptEnabled') === false ? ['Emulation.setScriptExecutionDisabled', ['value' => true]] : null,
            is_string($userAgent) || is_string($locale) ? ['Emulation.setUserAgentOverride', [
                // As Playwright: an empty user agent keeps the one of the browser, and asks for none.
                'userAgent' => is_string($userAgent) ? $userAgent : '',
                ...(is_string($locale) ? ['acceptLanguage' => $locale] : []),
            ]] : null,
            is_string($locale) ? ['Emulation.setLocaleOverride', ['locale' => $locale]] : null,
            is_string($option('timezoneId')) ? ['Emulation.setTimezoneOverride', ['timezoneId' => $option('timezoneId')]] : null,
            is_array($option('geolocation')) ? ['Emulation.setGeolocationOverride', $option('geolocation')] : null,
            ['Emulation.setEmulatedMedia', ['media' => '', 'features' => $this->mediaFeatures()]],
        ]));

        return $calls;
    }

    /**
     * As `emulatedMedia()` of Playwright: the default of each feature, and `no-override`, which
     * leaves the feature to the browser, as an empty value.
     *
     * @return list<array{name: string, value: string}>
     */
    private function mediaFeatures(): array
    {
        /** @var array<string, string> $features */
        $features = [
            'prefers-color-scheme' => $this->options['colorScheme'] ?? 'light',
            'prefers-reduced-motion' => $this->options['reducedMotion'] ?? 'no-preference',
            'forced-colors' => $this->options['forcedColors'] ?? 'none',
            'prefers-contrast' => $this->options['contrast'] ?? 'no-preference',
        ];

        return array_map(static fn (string $name, string $value): array => ['name' => $name, 'value' => $value === 'no-override' ? '' : $value], array_keys($features), $features);
    }
}
