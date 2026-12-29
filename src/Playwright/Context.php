<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use HeadlessChromium\Exception\CommunicationException;
use HeadlessChromium\Exception\NoResponseAvailable;
use HeadlessChromium\Exception\OperationTimedOut;
use HeadlessChromium\Exception\TargetDestroyed;
use HeadlessChromium\Page as CdpPage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\UserDataDirectory;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use SorgeIt\PestPluginBrowserCdp\Support\Files;
use Throwable;

/**
 * A browser context of CDP: its own cookies, storage and cache, as a context of Playwright. Each
 * page, frame of another site and worker gets the state of the options of `ContextOptions`.
 *
 * Public API are the methods that `Context` of pest-plugin-browser 5.3.0 has.
 *
 * @phpstan-type Cookie array{name: string, value: string, domain: string, path: string, expires: int|float, httpOnly: bool, secure: bool, sameSite: string, partitionKey?: string, _crHasCrossSiteAncestor?: bool}
 * @phpstan-type StorageState array{cookies?: list<array<string, string|float|bool>>, origins?: list<array{origin: string}>, credentials?: list<array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: ?int}>}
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

    /** The largest `expires` of a cookie, the end of the year 9999, as in Playwright. */
    private const int MAX_COOKIE_EXPIRES = 253_402_300_799;

    /** The hosts of the loopback that `shouldProxyLoopback()` of Playwright reads in `bypass`. */
    private const array LOOPBACK = ['localhost', '127.0.0.1', '::1', '[::]', '[::1]', '<loopback>', '<-loopback>'];

    /** The platform that the client hints name, by the user agent; the group is its version. */
    private const array PLATFORMS = [
        '/Android (\d+(\.\d+)?(\.\d+)?)/' => 'Android',
        '/iPhone OS (\d+(_\d+)?)/' => 'iOS',
        '/iPad; CPU OS (\d+(_\d+)?)/' => 'iOS',
        '/Mac OS X (\d+(_\d+)?(_\d+)?)/' => 'macOS',
        '/Windows\D+(\d+(\.\d+)?(\.\d+)?)/' => 'Windows',
        '/linux/i' => 'Linux',
    ];

    /**
     * The scripts of `addInitScript()` by their guid.
     *
     * @var array<string, PageScript>
     */
    private array $initScripts = [];

    /**
     * The origins of the documents that the frames of the context have shown, for its storage state.
     *
     * @var list<string>
     */
    private array $origins = [];

    /** @var list<Page> */
    private array $pages = [];

    private readonly NetworkManager $network;

    private readonly Credentials $credentials;

    /** @var array<string, CdpSession> */
    private array $cdpSessions = [];

    /**
     * The permissions of each origin, `*` for every origin.
     *
     * @var array<string, list<string>>
     */
    private array $permissions = [];

    /**
     * The names of the bindings of CDP that `Page` answers.
     *
     * @var list<string>
     */
    private array $answered = [InitScript::BINDING_NAME];

    /** The directory of the files that the test writes for an upload; null before the first. */
    private ?string $uploads = null;

    /** The script of `exposeConsole()`; null before it. */
    private ?PageScript $console = null;

    private readonly Tracing $tracing;

    /**
     * The script of each binding by its name; null for that of the reports, which each page has.
     *
     * @var array<array-key, string|null>
     */
    private array $bindings = [];

    private bool $closed = false;

    /** Named as in 5.3.0: a test that calls `Playwright\Client` reads it. */
    private readonly string $guid;

    private readonly Clock $clock;

    private readonly ContextEvents $events;

    private readonly Bindings $functions;

    private readonly WebSocketRoutes $webSocketRoutes;

    private readonly Recorder $recorder;

    private readonly Videos $videos;

    private readonly Downloads $downloads;

    /** @param  array<string, mixed>  $options  as `ContextOptions::context()` gives them */
    private function __construct(
        private readonly Chrome $chrome,
        private readonly string $id,
        private array $options,
        private readonly ServiceWorkers $workers,
    ) {
        $this->guid = 'browser-context@'.$id;
        $this->clock = new Clock($this);
        $this->functions = new Bindings($this);
        $this->webSocketRoutes = new WebSocketRoutes($this);
        $this->recorder = new Recorder($this, $chrome);
        $this->videos = new Videos($this, $chrome);
        $this->downloads = new Downloads($this, $chrome, $id);
        $this->credentials = new Credentials($this);
        /** @var array{username: ?string, password: ?string}|null $proxy */
        $proxy = $options['proxy'] ?? null;
        $username = $proxy['username'] ?? '';
        /** @var list<array{name: string, value: string}> $headers */
        $headers = $options['extraHTTPHeaders'] ?? [];
        /** @var list<array{username: string, password: string, origin: ?string, send: ?string}> $credentials */
        $credentials = $options['httpCredentials'] ?? [];
        $this->network = new NetworkManager($headers, $credentials, $username === '' ? null : ['username' => $username, 'password' => $proxy['password'] ?? ''], ($options['offline'] ?? false) === true);
        $this->events = new ContextEvents($this->guid, function (array $routed): void {
            $calls = $this->network->read();

            foreach ($this->openPages() as $page) {
                $isRouted = $routed[$page->guid()] ?? null;
                $this->emulateNetwork($page, [...$calls, ...($isRouted === null ? [] : $this->network->route($isRouted))]);
            }

            $isRouted = $routed[$this->guid] ?? null;

            foreach ($this->workers->sessions($this->id) as $session) {
                $this->sendAll($session, [...$calls, ...($isRouted === null ? [] : $this->network->route($isRouted))]);
            }
        });
        $this->tracing = new Tracing($options, $this->trace(...), $this->untrace(...));
        $workers->add($id, $this);
    }

    /** The page of the new target, with all that `newPage()` gives it. */
    private function setUp(string $targetId, ?string $host, bool $forStorageState): Page
    {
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
        $page = new Page($cdpPage, $this, $host);
        $requests = $forStorageState ? null : $this->events->listen($page);
        // chrome-php enables the network, and each event of a request then carries its whole body:
        // a form post of 25 MB took more than 128 MB of memory to read. A trace turns it on again
        // without the bodies; `networkidle` comes from `Page.lifecycleEvent`.
        $page->send('Network.disable');
        // For `Inspector.targetCrashed`: a crashed page then fails at once, not at the timeout.
        $page->send('Inspector.enable');

        $this->network->listen($session, $forStorageState, $requests);
        $requests?->listen($session);
        $this->events->webSockets($page)?->listen($session);
        $this->tracing->listenNetwork($session, $page);

        foreach ($this->network->setup(blank: $forStorageState, routed: $this->events->isRouting($page)) as [$method, $params]) {
            $page->send($method, $params);
        }

        if ($forStorageState) {
            $page->send('Network.setBypassServiceWorker', ['bypass' => true]);

            return $page;
        }

        // As Playwright, for the messages of the browser itself in the console.
        $page->send('Log.enable');

        // As 5.3.0: the reports of `InitScript` come to PHP, so a navigation or page code cannot
        // take them away.
        foreach ($this->bindings() as [$method, $params]) {
            $page->send($method, $params);
        }

        // As Playwright: each page has the focus, also behind another tab, so a field keeps its
        // caret between two calls and fires no extra `blur` or `focus`.
        $page->send('Emulation.setFocusEmulationEnabled', ['enabled' => true]);
        $this->emulate($page);

        $page->frames()->on('Page.frameNavigated', $this->visited(...));

        foreach ($this->scripts($session) as [$method, $params, $keep]) {
            $answer = $page->send($method, $params);

            if ($keep instanceof Closure) {
                $keep($answer);
            }
        }

        // As `crPage.ts`: a frame of another site and a dedicated worker run in a process or a
        // thread of their own, each a target, which `FrameManager` sets up and lets run.
        $page->send('Target.setAutoAttach', FrameManager::AUTO_ATTACH);
        // As Playwright, the video before the trace: the first one sets the size of the pictures.
        $this->videos->open($page);
        $this->tracing->onPageOpen($page);
        // Last, so no later call reaches a page whose set-up failed and that closes.
        $this->pages[] = $page;
        $this->events->open($page);
        $this->recorder->opened($page);

        return $page;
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
        self::checkPermissions(self::permissions($options));

        /** @var array{server: string, bypass: ?string}|null $proxy */
        $proxy = $options['proxy'] ?? null;
        $workers = ServiceWorkers::of($chrome);
        $result = $chrome->send('Target.createBrowserContext', ['disposeOnDetach' => false, ...($proxy === null ? [] : self::proxy($proxy))]);

        return new self($chrome, Call::string($result, 'browserContextId'), $options, $workers);
    }

    /**
     * As `initialize()` of Playwright: the downloads, the block of service workers, the permissions
     * for every origin, then the storage state.
     */
    public function initialize(): void
    {
        if (($this->options['acceptDownloads'] ?? null) !== 'internal-browser-default') {
            $directory = $this->downloads();
            $this->chrome->send('Browser.setDownloadBehavior', [
                'behavior' => $directory === null ? 'deny' : 'allowAndName',
                'browserContextId' => $this->id,
                ...($directory === null ? [] : ['downloadPath' => $directory]),
                'eventsEnabled' => true,
            ]);
        }

        if (($this->options['serviceWorkers'] ?? 'allow') === 'block') {
            $this->addPageScript(ContextOptions::BLOCK_SERVICE_WORKERS);
        }

        if (isset($this->options['permissions'])) {
            $this->grantPermissions(self::permissions($this->options));
        }

        /** @var StorageState|null $state */
        $state = $this->options['storageState'] ?? null;

        if ($state !== null) {
            $this->setStorageState($state);
        }
    }

    /**
     * The directory where a download of the context goes, as a file named by its id; null while
     * the context denies downloads. It goes with the context.
     */
    public function downloads(): ?string
    {
        return ($this->options['acceptDownloads'] ?? 'accept') === 'accept' ? $this->downloads->directory() : null;
    }

    /** A new directory for files of an upload, which goes with the context. */
    public function makeUploads(): string
    {
        $this->uploads ??= $this->chrome->profile().'/uploads/'.$this->id;

        $directory = $this->uploads.'/'.bin2hex(random_bytes(8));
        Files::directoryOf($directory.'/.');

        return $directory;
    }

    /**
     * Sets the cookies in the context, as `addCookies()` of Playwright: the first wrong value fails
     * with the message of the validator, a wrong combination of fields with the message of
     * `rewriteCookies()`.
     *
     * @param  array<array-key, mixed>  $cookies
     */
    public function addCookies(array $cookies): self
    {
        $this->ensureOpen();
        $cookies = Validator::array(ContextOptions::json($cookies), 'cookies', ContextOptions::cookie(...));

        $this->chrome->send('Storage.setCookies', [
            'cookies' => array_map($this->chromeCookie(...), array_map($this->rewriteCookie(...), $cookies)),
            'browserContextId' => $this->id,
        ]);

        return $this;
    }

    /**
     * The cookies of the context that a request to one of the URLs takes, or each one without a URL,
     * as `cookies()` of Playwright.
     *
     * @param  list<string>  $urls
     * @return list<Cookie>
     */
    public function cookies(array $urls = []): array
    {
        $this->ensureOpen();
        /** @var array{cookies: list<array{name: string, value: string, domain: string, path: string, expires: int|float, httpOnly: bool, secure: bool, sameSite?: string, partitionKey?: array{topLevelSite: string, hasCrossSiteAncestor: bool}}>} $answer */
        $answer = $this->chrome->send('Storage.getCookies', ['browserContextId' => $this->id]);
        $urls = array_map(static fn (string $url): CookieUrl => new CookieUrl($url), $urls);
        $cookies = array_map(static fn (array $cookie): array => [
            'name' => $cookie['name'],
            'value' => $cookie['value'],
            'domain' => $cookie['domain'],
            'path' => $cookie['path'],
            'expires' => $cookie['expires'],
            'httpOnly' => $cookie['httpOnly'],
            'secure' => $cookie['secure'],
            'sameSite' => $cookie['sameSite'] ?? 'Lax',
            ...(isset($cookie['partitionKey']) ? ['_crHasCrossSiteAncestor' => $cookie['partitionKey']['hasCrossSiteAncestor'], 'partitionKey' => $cookie['partitionKey']['topLevelSite']] : []),
        ], $answer['cookies']);

        return array_values(array_filter($cookies, static fn (array $cookie): bool => $urls === [] || array_any($urls, static fn (CookieUrl $url): bool => $url->takes($cookie))));
    }

    /**
     * Removes each cookie, or those that match each filter, as `clearCookies()` of Playwright.
     *
     * @param  array<string, string|array{source: string, flags: string}>  $filters  the text or the pattern of JavaScript of a field
     */
    public function clearCookies(array $filters = []): void
    {
        if ($filters === []) {
            $this->ensureOpen();
            $this->chrome->send('Storage.clearCookies', ['browserContextId' => $this->id]);

            return;
        }

        $cookies = $this->cookies();
        // JavaScript itself reads its patterns.
        $matches = $this->onBlankPage(static fn (Page $page): mixed => $page->call(<<<'JS'
            (cookies, filters) => {
                const matchers = Object.entries(filters).map(([field, filter]) => [field, typeof filter === 'string' ? filter : new RegExp(filter.source, filter.flags)]);

                return cookies.map((cookie) => matchers.every(([field, matcher]) => typeof matcher === 'string' ? cookie[field] === matcher : cookie[field].search(matcher) !== -1));
            }
            JS, [$cookies, $filters]));
        assert(is_array($matches));
        $expired = array_map(static fn (array $cookie): array => [...$cookie, 'expires' => 0], array_values(array_intersect_key($cookies, array_filter($matches))));

        if ($expired !== []) {
            $this->addCookies($expired);
        }
    }

    /**
     * Takes each page of the context off the network, or puts it back, as `setOffline()` of
     * Playwright; a later page follows.
     */
    public function setOffline(bool $offline): self
    {
        $this->ensureOpen();

        if ($offline === $this->network->isOffline()) {
            return $this;
        }

        // First, so a frame of another site that attaches during the calls gets the new state.
        $calls = $this->network->setOffline($offline);

        try {
            foreach ($this->openPages() as $page) {
                $this->emulateNetwork($page, $calls);
            }

            foreach ($this->workers->sessions($this->id) as $session) {
                $this->sendAll($session, $calls);
            }
        } catch (Throwable $throwable) {
            $calls = $this->network->setOffline(! $offline);

            foreach ($this->openPages() as $page) {
                $this->notifyAll([...$this->sessions($page), ...$page->frames()->workers()], $calls);
            }

            $this->notifyAll($this->workers->sessions($this->id), $calls);

            throw $throwable;
        }

        return $this;
    }

    /**
     * As `grantPermissions()` of Playwright: the origin, or every origin, keeps those that it has.
     *
     * @param  list<string>  $permissions
     */
    public function grantPermissions(array $permissions, ?string $origin = null): void
    {
        $this->ensureOpen();
        self::checkPermissions($permissions);
        $origin = in_array($origin, [null, ''], true) ? '*' : NetworkManager::origin($origin) ?? throw new BrowserException('Invalid URL');
        $permissions = $this->permissions[$origin] = array_values(array_unique([...$this->permissions[$origin] ?? [], ...$permissions]));

        try {
            $this->grant($permissions, $origin, self::PERMISSIONS);
        } catch (BrowserException) {
            // An older Chrome refuses `localNetwork`.
            $this->grant($permissions, $origin, ['local-network-access' => ['localNetworkAccess']] + self::PERMISSIONS);
        }
    }

    /** Takes back each permission, as `clearPermissions()` of Playwright. */
    public function clearPermissions(): void
    {
        $this->ensureOpen();
        $this->permissions = [];
        $this->chrome->send('Browser.resetPermissions', ['browserContextId' => $this->id]);
    }

    /**
     * The headers of each request of the context in place of those of its options, as
     * `setExtraHTTPHeaders()` of Playwright.
     *
     * @param  list<array{name: string, value: string}>  $headers
     */
    public function setExtraHttpHeaders(array $headers): void
    {
        $this->ensureOpen();
        // First, so a frame of another site that attaches during the calls gets the new headers.
        $before = $this->network->setHeaders($headers);

        try {
            foreach ($this->openPages() as $page) {
                $this->emulateNetwork($page, $this->network->headerCalls($page->extraHttpHeaders()));
            }

            foreach ($this->workers->sessions($this->id) as $session) {
                $this->sendAll($session, $this->network->headerCalls(null));
            }
        } catch (Throwable $throwable) {
            $this->network->setHeaders($before);

            foreach ($this->openPages() as $page) {
                $this->notifyAll([...$this->sessions($page), ...$page->frames()->workers()], $this->network->headerCalls($page->extraHttpHeaders()));
            }

            $this->notifyAll($this->workers->sessions($this->id), $this->network->headerCalls(null));

            throw $throwable;
        }
    }

    /**
     * The credentials of HTTP authentication in place of those of the options, as
     * `setHTTPCredentials()` of Playwright.
     *
     * @param  list<array{username: string, password: string, origin: ?string, send: ?string}>  $credentials
     */
    public function setHttpCredentials(array $credentials): void
    {
        $this->ensureOpen();
        $before = $this->network->credentials();
        $calls = $this->network->setCredentials($credentials);
        // The requests of the others pause for the test.
        $pages = array_filter($this->openPages(), fn (Page $page): bool => ! $this->events->isRouting($page));
        $workers = $this->events->isRouting(null) ? [] : $this->workers->sessions($this->id);

        try {
            foreach ($pages as $page) {
                $this->emulateNetwork($page, $calls);
            }

            foreach ($workers as $session) {
                $this->sendAll($session, $calls);
            }
        } catch (Throwable $throwable) {
            $back = $this->network->setCredentials($before);

            foreach ($pages as $page) {
                $this->notifyAll([...$this->sessions($page), ...$page->frames()->workers()], $back);
            }

            $this->notifyAll($workers, $back);

            throw $throwable;
        }
    }

    /**
     * Adds an engine to those of the option `selectorEngines`, as `selectors.register()` of
     * Playwright.
     *
     * @param  array{name: string, source: string, contentScript: bool}  $engine
     */
    public function registerSelectorEngine(array $engine): void
    {
        /** @var list<array{name: string, source: string, contentScript: bool}> $engines */
        $engines = $this->options['selectorEngines'] ?? [];
        ContextOptions::verifyEngine($engine['name'], array_column($engines, 'name'));
        $this->options['selectorEngines'] = [...$engines, $engine];
        $this->renewConsole();
    }

    public function setTestIdAttributeName(string $name): void
    {
        $this->options['testIdAttributeName'] = $name;
        $this->renewConsole();
    }

    /**
     * Gives each document of the context the object `playwright` for the console of the browser, as
     * `exposeConsoleApi()` of Playwright.
     */
    public function exposeConsole(): void
    {
        if (! $this->console instanceof PageScript) {
            $source = $this->consoleSource();
            $this->console = $this->addPageScript($source);
            $this->evaluateInFrames($source, false);
        }
    }

    /**
     * The state that `storageState` of a new context takes, as `storageState()` of Playwright: the
     * cookies and the storage of each origin that has one, on request with more.
     *
     * @return array<string, list<mixed>>
     */
    public function storageState(bool $indexedDB = false, bool $opfs = false, bool $credentials = false): array
    {
        $state = ['cookies' => $this->cookies(), 'origins' => [], ...($credentials ? ['credentials' => $this->credentials->get()] : [])];
        $left = $this->origins;
        $collect = static function (Page $page, string $origin) use ($indexedDB, $opfs, &$state): void {
            $storage = $page->call((string) file_get_contents(__DIR__.'/collectStorage.js'), [$indexedDB, $opfs]);

            if (! is_array($storage)) {
                throw new BrowserException(is_string($storage) ? $storage : 'The page gave no storage.');
            }

            if (array_any($storage, static fn (mixed $entries): bool => $entries !== [])) {
                $state['origins'][] = ['origin' => $origin, ...$storage];
            }
        };

        foreach ($this->openPages() as $page) {
            $origin = $this->origin((string) $page->frames()->url($page->frames()->main()->id()));

            if ($origin === null || ! in_array($origin, $left, true)) {
                continue;
            }

            try {
                $collect($page->inFrame($page->frames()->main()), $origin);
                $left = array_diff($left, [$origin]);
            } catch (BrowserException|GoneException|LimitException|TimeoutException) {
                // The empty page tries again.
            }
        }

        if ($left !== []) {
            $this->onBlankPage(static function (Page $page) use ($left, $collect): void {
                foreach ($left as $origin) {
                    $page->frame()->goto($origin);
                    $collect($page, $origin);
                }
            });
        }

        return $state;
    }

    /**
     * Drops the cache, the cookies, the credentials and the storage of the context, and sets the
     * state, as `setStorageState()` of Playwright.
     *
     * @param  StorageState  $state
     */
    public function replaceStorageState(array $state): void
    {
        $this->ensureOpen();

        try {
            foreach ($this->openPages() as $page) {
                $this->emulateNetwork($page, $this->network->clearCache($this->events->isRouting($page)));
            }

            $this->clearCookies();
            ($state['credentials'] ?? []) === [] ? $this->credentials->dispose() : $this->credentials->clear();
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            throw $this->storageStateFailure($exception);
        }

        $this->setStorageState($state);
    }

    /**
     * The milliseconds from the epoch to the time, as `new Date()` of JavaScript reads it in the time
     * zone of the machine, not in one that the context emulates.
     */
    public function parseTime(string $time): float
    {
        $parsed = $this->onBlankPage(static fn (Page $page): mixed => $page->call('(time) => { const parsed = Date.parse(time); return Number.isNaN(parsed) ? null : parsed; }', [$time]));

        return is_int($parsed) || is_float($parsed) ? (float) $parsed : throw new BrowserException('Invalid date: '.$time);
    }

    /**
     * Sets the position that each page of the context reads, as `setGeolocation()` of Playwright.
     *
     * @param  array{longitude: float, latitude: float, accuracy: float}|null  $geolocation  null for no position
     */
    public function setGeolocation(?array $geolocation): void
    {
        $this->ensureOpen();
        ContextOptions::verifyGeolocation($geolocation);
        $this->options['geolocation'] = $geolocation;

        foreach ($this->openPages() as $page) {
            $this->sendToFrames($page, [['Emulation.setGeolocationOverride', $geolocation ?? []]]);
        }
    }

    /** Sends the media of the page to it, as `updateEmulateMedia()` of Playwright. */
    public function updateMedia(Page $page): void
    {
        $this->sendToFrames($page, [$this->media($page)]);
    }

    /** Sends the media of the page to it after a failed call, without a wait, as Playwright. */
    public function restoreMedia(Page $page): void
    {
        $this->notifyAll($this->sessions($page), [$this->media($page)]);
    }

    /** Sends the headers of the context and of the page to it, as `updateExtraHTTPHeaders()` of Playwright. */
    public function updateHeaders(Page $page): void
    {
        $this->emulateNetwork($page, $this->network->setPageHeaders($page->extraHttpHeaders()));
    }

    /** Sends the headers to the page after a failed call, without a wait, as Playwright. */
    public function restoreHeaders(Page $page): void
    {
        $this->notifyAll([...$this->sessions($page), ...$page->frames()->workers()], $this->network->setPageHeaders($page->extraHttpHeaders()));
    }

    /** Gives each document of each page, also the open ones, a binding of CDP that `Page` answers. */
    public function addBinding(string $name): void
    {
        if (in_array($name, $this->answered, true)) {
            return;
        }

        // First, so a frame of another site that attaches during the calls gets it with its setup.
        $this->answered[] = $name;

        try {
            foreach ($this->openPages() as $page) {
                $this->sendToFrames($page, [['Runtime.addBinding', ['name' => $name]]]);
            }
        } catch (Throwable $throwable) {
            // The next call tries it again.
            $this->answered = array_values(array_diff($this->answered, [$name]));

            throw $throwable;
        }
    }

    /**
     * Gives each document, also the open ones, the binding and the script. It waits for no page: one
     * with an open dialog runs the script once the dialog has closed.
     */
    public function injectScript(string $binding, string $source): void
    {
        $this->ensureOpen();
        $this->answered[] = $binding;
        $script = $this->keepPageScript($source);

        foreach ($this->openPages() as $page) {
            $this->notifyAll($this->sessions($page), [['Runtime.addBinding', ['name' => $binding]]]);
            $this->sendScript($page, $script, true);
        }
    }

    /** The WebAuthn credentials of the context, as `context.credentials` of Playwright. */
    public function credentials(): Credentials
    {
        return $this->credentials;
    }

    /** Attaches a CDP session to the frame, as `newCDPSession()` of Playwright. */
    public function newCdpSession(Frame $frame): CdpSession
    {
        if (! $frame->ownsSession()) {
            throw new BrowserException("This frame does not have a separate CDP session, it is a part of the parent frame's session");
        }

        $session = new CdpSession($this->chrome, $frame->id());

        return $this->cdpSessions[$session->guid()] = $session;
    }

    /**
     * Runs a call of `Client::execute()`, whose timeout the test sets.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    public function callOfTest(Closure $call): mixed
    {
        return $this->chrome->stayDuring($call);
    }

    /** The CDP session of the id, unless it is detached. */
    public function cdpSession(string $guid): ?CdpSession
    {
        $session = $this->cdpSessions[$guid] ?? null;

        return $session?->isOpen() === true ? $session : null;
    }

    /** @return array{list<array{string, array<string, mixed>}>, list<array{string, array<string, mixed>}>} as `NetworkManager::watch()` */
    public function watchNetwork(): array
    {
        return $this->network->watch();
    }

    /**
     * @param  string|null  $host  the host of `withHost()`, which a path of `navigate()` keeps
     * @param  bool  $forStorageState  a page that sets the storage state: each request gets an empty page, and it has no emulation
     */
    public function newPage(?string $host = null, bool $forStorageState = false): Page
    {
        $this->ensureOpen();
        $result = $this->chrome->send('Target.createTarget', ['url' => 'about:blank', 'browserContextId' => $this->id]);
        $targetId = Call::string($result, 'targetId');

        try {
            return $this->setUp($targetId, $host, $forStorageState);
        } catch (Throwable $throwable) {
            // As Playwright: a page that is not set up does not stay open.
            $connection = $this->chrome->connection();
            $this->notify(static function (string $method, array $params) use ($connection): void {
                $connection->sendWithoutAnswer(null, new Message($method, $params));
            }, [['Target.closeTarget', ['targetId' => $targetId]]]);

            throw $throwable;
        }
    }

    /** The tracing of the context, which records from its `start()` to the end of the test. */
    public function tracing(): Tracing
    {
        return $this->tracing;
    }

    /** The id of the context for `Client::execute()`. */
    public function guid(): string
    {
        return $this->guid;
    }

    /** The events that the test asked for, and their objects. */
    public function events(): ContextEvents
    {
        return $this->events;
    }

    /** The functions that the test answers. */
    public function functions(): Bindings
    {
        return $this->functions;
    }

    public function webSocketRoutes(): WebSocketRoutes
    {
        return $this->webSocketRoutes;
    }

    public function recorder(): Recorder
    {
        return $this->recorder;
    }

    /** The videos of the pages. */
    public function videos(): Videos
    {
        return $this->videos;
    }

    /** A tab of its own for a comparison of pictures, which closes it. */
    public function pictureTab(): PictureTab
    {
        return new PictureTab($this->chrome);
    }

    /** The test calls `Client::execute()`: the events of the WebSockets come from now on, also for a page that waits for an answer. */
    public function observe(): void
    {
        $calls = $this->network->observe();

        foreach ($calls === [] ? [] : $this->openPages() as $page) {
            $this->notifyPage($page, $calls);
        }

        $this->notifyAll($calls === [] ? [] : $this->workers->sessions($this->id), $calls);
    }

    /** Whether `exposeBinding()` gave the documents a function of the name. */
    public function hasBinding(string $name): bool
    {
        return array_key_exists($name, $this->bindings);
    }

    /** The clock of each page of the context, as `context.clock` of Playwright. */
    public function clock(): Clock
    {
        return $this->clock;
    }

    /** The open page of the id. */
    public function page(string $guid): ?Page
    {
        return array_find($this->openPages(), static fn (Page $page): bool => $page->guid() === $guid);
    }

    /** The handle of the guid in an open page. */
    public function handle(string $guid): ?Handle
    {
        foreach ($this->openPages() as $page) {
            $handle = $page->keptHandle($guid);

            if ($handle instanceof Handle) {
                return $handle;
            }
        }

        return null;
    }

    /** The init script of the guid, of the context or of an open page. */
    public function pageScript(string $guid): ?PageScript
    {
        if (isset($this->initScripts[$guid])) {
            return $this->initScripts[$guid];
        }

        foreach ($this->openPages() as $page) {
            $script = $page->initScript($guid);

            if ($script instanceof PageScript) {
                return $script;
            }
        }

        return null;
    }

    /** The frame of the id in an open page: the page with the calls of a frame in it. */
    public function pageInFrame(string $guid): ?Page
    {
        if (! str_starts_with($guid, 'frame@')) {
            return null;
        }

        foreach ($this->openPages() as $page) {
            $frame = $page->frames()->frame(substr($guid, strlen('frame@')));

            if ($frame instanceof Frame) {
                return $page->inFrame($frame);
            }
        }

        return null;
    }

    /**
     * Runs the script where the page runs in each frame of the open pages, as
     * `safeNonStallingEvaluateInAllFrames()` of Playwright: a frame that goes meanwhile, or that
     * goes to another document, is left out.
     *
     * @param  bool  $throw  false to leave out an error of the script too
     * @param  Page|null  $only  for the frames of this page alone
     */
    public function evaluateInFrames(string $script, bool $throw = true, ?Page $only = null): void
    {
        foreach ($only instanceof Page ? [$only] : $this->openPages() as $page) {
            foreach ($page->frames()->all() as $frame) {
                try {
                    $frame->evaluateRaw($script);
                } catch (GoneException) {
                    continue;
                } catch (BrowserException $browserException) {
                    if ($throw && preg_match(Frame::DOCUMENT_LEFT, $browserException->getMessage()) !== 1) {
                        throw $browserException;
                    }
                }
            }
        }
    }

    /**
     * Runs the script in each document of this context before its own scripts, from the next
     * document on, as in Playwright.
     */
    public function addInitScript(string $script): self
    {
        $this->addPageScript($script);

        return $this;
    }

    /** As `addInitScript()`, with the script to dispose of. */
    public function addPageScript(string $source): PageScript
    {
        $this->ensureOpen();
        $script = $this->keepPageScript($source);

        foreach ($this->openPages() as $page) {
            $page->sendScript($script);
        }

        return $script;
    }

    /**
     * Gives each document of this context the function `window[$name]`, also the open ones, as
     * `exposeBinding()` of Playwright. As 5.3.0 answers only the binding of `InitScript`, a call
     * of any other gives a promise that stays pending.
     */
    public function exposeBinding(string $name): self
    {
        $this->ensureOpen();

        if ($this->hasBinding($name) || $this->functions->has($this, $name)) {
            throw new BrowserException(sprintf('Function "%s" has been already registered', $name));
        }

        $script = $name === InitScript::BINDING_NAME ? null : sprintf('globalThis[%s] = () => new Promise(() => {});', json_encode($name, JSON_THROW_ON_ERROR));
        $this->bindings[$name] = $script;

        if ($script !== null) {
            $call = ['Page.addScriptToEvaluateOnNewDocument', ['source' => $script, 'runImmediately' => true]];

            try {
                foreach ($this->openPages() as $page) {
                    $page->send(...$call);

                    foreach ($page->frames()->sessions() as $session) {
                        $this->sendAll($session, [$call]);
                    }
                }
            } catch (Throwable $throwable) {
                // The name is free again for another attempt.
                unset($this->bindings[$name]);

                throw $throwable;
            }
        }

        return $this;
    }

    /** @return list<Page> the open ones */
    public function pages(): array
    {
        return array_values($this->openPages());
    }

    /** The page that the context opened last and that is still open, if any. */
    public function lastPage(): ?Page
    {
        $open = $this->openPages();

        return $open === [] ? null : $open[array_key_last($open)];
    }

    public function browser(): Browser
    {
        return Browser::of($this->chrome);
    }

    /** Whether `close()` ran, also through the end of the test, or the browser ended. */
    public function isClosed(): bool
    {
        return $this->closed || ! $this->chrome->isRunning();
    }

    /** Closes the context and its pages, once. After the end of the browser, there is nothing to close. */
    public function close(): void
    {
        if ($this->isClosed()) {
            $this->closed = true;

            return;
        }

        try {
            $this->recorder->close();
        } finally {
            try {
                $this->videos->close();
            } finally {
                $this->dispose();
            }
        }
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * Sets up a frame of another site in its own process, as `crPage.ts` sets up each session of a
     * page: it answers the requests for credentials, and gets the calls of the network, the
     * emulation, the bindings and the init scripts.
     *
     * @param  Page  $page  the tab of the frame
     * @return list<array{0: string, 1: array<string, mixed>, 2?: (Closure(array<array-key, mixed>|null): void)|null}>
     */
    public function frameSetup(Session $session, Page $page): array
    {
        $requests = $this->events->requests($page);
        $this->network->listen($session, requests: $requests);
        $requests?->listen($session);
        $this->events->webSockets($page)?->listen($session);
        $this->tracing->listenNetwork($session, $page);

        return [
            ...$this->network->setup(headers: $page->extraHttpHeaders(), routed: $this->events->isRouting($page)),
            ...$this->emulation($page),
            ...$this->bindings(),
            ...$this->scripts($session),
        ];
    }

    /**
     * Sets up a dedicated worker of a page, as `_initializeWorker()`: the user agent when the options
     * set it, then the network of the page.
     *
     * @param  Page  $page  the tab of the worker, whose main frame its requests belong to
     * @return list<array{string, array<string, mixed>}>
     */
    public function workerSetup(Session $session, Page $page): array
    {
        // Its requests pause in the session of the page.
        $this->network->listen($session);
        $this->events->requests($page)?->listen($session, $page->frames()->main()->id());
        $this->events->webSockets($page)?->listen($session);
        $this->tracing->listenNetwork($session, $page, $page->frames()->main()->id());

        return [...(isset($this->options['userAgent']) || isset($this->options['locale']) ? [$this->userAgent()] : []), ...$this->network->setup(headers: $page->extraHttpHeaders(), routed: $this->events->isRouting($page))];
    }

    /**
     * Sets up a service worker of the context, as `CRServiceWorker`: the user agent, then the
     * network with the headers as they are.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    public function serviceWorkerSetup(Session $session): array
    {
        $guid = 'worker@'.$session->getTargetId();
        $requests = new Requests($this->events, $this, null, $guid);
        $this->network->listen($session, requests: $requests);
        $requests->listen($session);
        $this->tracing->listenNetwork($session, null, serviceWorker: $guid);

        return [$this->userAgent(), ...$this->network->setup(merged: false, routed: $this->events->isRouting(null))];
    }

    /**
     * The calls for the tab and for each frame of another site in its own session.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    public function sendToFrames(Page $page, array $calls): void
    {
        foreach ($calls as [$method, $params]) {
            $page->send($method, $params);
        }

        foreach ($page->frames()->sessions() as $session) {
            $this->sendAll($session, $calls);
        }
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

    /** @param  list<string>  $permissions */
    private static function checkPermissions(array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (! isset(self::PERMISSIONS[$permission])) {
                throw new BrowserException('Unknown permission: '.$permission);
            }
        }
    }

    /**
     * As `doCreateNewContext()` of Playwright: the loopback goes through the proxy unless `bypass`
     * names a host of it, as `shouldProxyLoopback()`.
     *
     * @param  array{server: string, bypass: ?string}  $proxy
     * @return array{proxyServer: string, proxyBypassList: string}
     */
    private static function proxy(array $proxy): array
    {
        $bypass = $proxy['bypass'] ?? '';
        $loopback = array_intersect(self::LOOPBACK, array_map(trim(...), explode(',', $bypass))) === [];

        return ['proxyServer' => $proxy['server'], 'proxyBypassList' => $loopback ? '<-loopback>'.($bypass === '' ? '' : ','.$bypass) : $bypass];
    }

    /** Ends the context in the browser, with its files. */
    private function dispose(): void
    {
        $this->closed = true;
        $this->workers->remove($this->id);
        $this->downloads->close();

        try {
            $this->chrome->send('Target.disposeBrowserContext', ['browserContextId' => $this->id]);
        } catch (Throwable $throwable) {
            // The browser ends at the end of the run in any case. It still runs after a timeout that
            // the test has set itself.
            if ($throwable instanceof TimeoutException && $this->chrome->isRunning()) {
                throw $throwable;
            }
        } finally {
            foreach (array_filter([$this->downloads(), $this->uploads]) as $directory) {
                UserDataDirectory::remove($directory);
            }

            $this->events->emit('close');
        }
    }

    /** Before the calls to the open pages, so a frame of another site that attaches meanwhile gets the script too. */
    private function keepPageScript(string $source): PageScript
    {
        $script = new PageScript($source, function (string $guid): void {
            unset($this->initScripts[$guid]);
        });

        return $this->initScripts[$script->guid()] = $script;
    }

    /** Fails as the server of Playwright does on a context that has closed, with its message. */
    private function ensureOpen(): void
    {
        if ($this->closed || ! $this->chrome->isRunning()) {
            throw new GoneException('Target page, context or browser has been closed');
        }
    }

    private function consoleSource(): string
    {
        $testId = $this->options['testIdAttributeName'] ?? null;
        /** @var list<array{name: string, source: string, contentScript: bool}> $engines */
        $engines = $this->options['selectorEngines'] ?? [];

        return ConsoleApi::source(is_string($testId) ? $testId : 'data-testid', $engines);
    }

    /**
     * The next documents get the object with the options of now, as the injected script of
     * Playwright. It waits for no answer, which a page with an open dialog does not give. So the
     * next document can still run the old script first, and the new one replaces its object.
     */
    private function renewConsole(): void
    {
        if (! $this->console instanceof PageScript) {
            return;
        }

        $this->console->dispose();
        $script = $this->keepPageScript('delete globalThis.playwright; '.$this->consoleSource());
        $this->console = $script;

        foreach ($this->openPages() as $page) {
            $this->sendScript($page, $script, false);
        }
    }

    /** Gives the page the script without a wait for the answer. */
    private function sendScript(Page $page, PageScript $script, bool $runImmediately): void
    {
        $connection = $this->chrome->connection();

        foreach ($this->sessions($page) as $session) {
            $this->notify(static function (string $method, array $params) use ($connection, $session, $script): void {
                $connection->sendWithCallback($session, new Message($method, $params), static function (?array $answer) use ($session, $script): void {
                    $script->keep($session, $answer);
                });
            }, [$script->call($runImmediately)]);
        }
    }

    /** @return list<array{string, array<string, mixed>}> */
    private function bindings(): array
    {
        return array_map(static fn (string $name): array => ['Runtime.addBinding', ['name' => $name]], $this->answered);
    }

    /**
     * The scripts of each document, also of the empty one that a page opens with: the bindings
     * first, as `allInitScripts()` of Playwright. Each call comes with what takes its answer.
     *
     * @return list<array{string, array<string, mixed>, (Closure(array<array-key, mixed>|null): void)|null}>
     */
    private function scripts(Session $session): array
    {
        return [
            ...array_map(static fn (string $script): array => ['Page.addScriptToEvaluateOnNewDocument', ['source' => $script, 'runImmediately' => true], null], array_values(array_filter($this->bindings, is_string(...)))),
            ...array_map(static fn (PageScript $script): array => $script->setup($session), array_values($this->initScripts)),
        ];
    }

    /** @param  array<array-key, mixed>  $params  of `Page.frameNavigated` */
    private function visited(array $params): void
    {
        $frame = is_array($params['frame'] ?? null) ? $params['frame'] : [];
        $origin = $this->origin(Call::string($frame, 'url'));

        if ($origin !== null && ! in_array($origin, $this->origins, true)) {
            $this->origins[] = $origin;
        }
    }

    /** As `Frame.origin()` of Playwright: only a URL of HTTP has one. */
    private function origin(string $url): ?string
    {
        return str_starts_with($url, 'http') ? NetworkManager::origin($url) : null;
    }

    /**
     * Runs the function on a page of its own whose requests each get an empty page, and closes it.
     *
     * @template T
     *
     * @param  Closure(Page): T  $use
     * @return T
     */
    private function onBlankPage(Closure $use): mixed
    {
        $page = $this->newPage(forStorageState: true);
        $close = fn (): array => $this->chrome->send('Target.closeTarget', ['targetId' => $page->frame()->id()]);

        try {
            $result = $use($page);
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            try {
                $close();
            } catch (BrowserException|GoneException|LimitException|TimeoutException) {
                // The page goes with the context in any case; the first failure is the cause.
            }

            throw $exception;
        }

        $close();

        return $result;
    }

    /**
     * The trace has started: it records each open page and each worker of the context, as `start()`
     * of `tracing.ts`. It listens to each session before the first call, so a frame that attaches
     * during the calls is not recorded twice.
     */
    private function trace(): void
    {
        $this->ensureOpen();
        $calls = $this->network->trace();
        $workers = $this->workers->sessions($this->id);
        $pages = $this->openPages();

        foreach ($workers as $session) {
            $this->tracing->listenNetwork($session, null, serviceWorker: 'worker@'.$session->getTargetId());
        }

        foreach ($pages as $page) {
            $frames = $page->frames();
            $main = $frames->main()->id();

            foreach ([$frames->session($main), ...$frames->sessions()] as $session) {
                assert($session instanceof Session);
                $this->tracing->listenNetwork($session, $page);
            }

            foreach ($frames->workers() as $session) {
                $this->tracing->listenNetwork($session, $page, $main);
            }
        }

        foreach ($workers as $session) {
            $this->sendAll($session, $calls);
        }

        foreach ($pages as $page) {
            $this->emulateNetwork($page, $calls);
            $this->tracing->onPageOpen($page);
        }
    }

    /**
     * The trace has stopped: each session turns off the events of the network, and each open page
     * its screencast. Nothing waits for the answers, so a page that does not answer does not hold up
     * the end.
     */
    private function untrace(): void
    {
        $network = $this->network->untrace();

        foreach ($this->openPages() as $page) {
            $this->notifyPage($page, $network);
            $this->events->screencast($page)?->stopTrace();
        }

        foreach ($this->workers->sessions($this->id) as $session) {
            $this->notifySession($session, $network);
        }
    }

    /**
     * Sends the calls to each session of the page without a wait for their answers.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function notifyPage(Page $page, array $calls): void
    {
        $this->notify($page->notify(...), $calls);

        foreach ([...$page->frames()->sessions(), ...$page->frames()->workers()] as $session) {
            $this->notifySession($session, $calls);
        }
    }

    /**
     * As `notify()`, to the session of a frame of another site or of a worker, which can leave at
     * any time and then gives no answer.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function notifySession(Session $session, array $calls): void
    {
        $connection = $this->chrome->connection();

        $this->notify(static function (string $method, array $params) use ($connection, $session): void {
            $connection->sendWithoutAnswer($session, new Message($method, $params));
        }, $calls);
    }

    /**
     * Sends the calls without a wait for their answers.
     *
     * @param  Closure(string, array<string, mixed>): void  $send
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function notify(Closure $send, array $calls): void
    {
        try {
            foreach ($calls as [$method, $params]) {
                $send($method, $params);
            }
        } catch (CommunicationException|TargetDestroyed) {
            // A session that has gone, or a browser that has ended, has nothing to set up or to turn off.
        }
    }

    /**
     * The pages that a call can reach: not closed and not crashed.
     *
     * @return array<int, Page>
     */
    private function openPages(): array
    {
        return array_filter($this->pages, static fn (Page $page): bool => $page->isOpen());
    }

    /**
     * The cookies, the credentials, then the storage of each origin of the state and of each one that
     * the context has shown, which loses what it has. A failure names the storage state.
     *
     * @param  StorageState  $state
     */
    private function setStorageState(array $state): void
    {
        try {
            if (isset($state['cookies'])) {
                $this->addCookies($state['cookies']);
            }

            foreach ($state['credentials'] ?? [] as $credential) {
                $this->credentials->create($credential);
                $this->credentials->inject();
            }

            $origins = array_column($state['origins'] ?? [], null, 'origin');
            $all = [...array_fill_keys($this->origins, null), ...$origins];

            if ($all !== []) {
                $this->onBlankPage(function (Page $page) use ($all): void {
                    $this->restore($page, $all);
                });
            }

            $this->origins = array_map(strval(...), array_keys($origins));
        } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
            throw $this->storageStateFailure($exception);
        }
    }

    /** As Playwright, which rewrites the message of any error there; the type stays. */
    private function storageStateFailure(BrowserException|GoneException|LimitException|TimeoutException $exception): BrowserException|GoneException|LimitException|TimeoutException
    {
        return new ($exception::class)("Error setting storage state:\n".$exception->getMessage(), previous: $exception);
    }

    /**
     * Runs `storage.js` on each origin. Its navigations are not actions, so slowMo does not wait.
     *
     * @param  array<array-key, array{origin: string}|null>  $origins  the state of each origin; null for none
     */
    private function restore(Page $page, array $origins): void
    {
        foreach ($origins as $origin => $state) {
            $page->frame()->goto((string) $origin);
            $error = $page->call((string) file_get_contents(__DIR__.'/storage.js'), [$state]);

            if (is_string($error)) {
                throw new BrowserException($error);
            }
        }
    }

    /**
     * As `calculateUserAgentMetadata()` of Playwright: the client hints that fit the user agent,
     * which Chrome drops without them.
     *
     * @return array{mobile: bool, model: string, architecture: string, platform: string, platformVersion: string}
     */
    private function clientHints(string $userAgent, bool $mobile): array
    {
        [$platform, $version] = ['Windows', ''];

        foreach (self::PLATFORMS as $pattern => $name) {
            if (preg_match($pattern, $userAgent, $match) === 1) {
                [$platform, $version] = [$name, $match[1] ?? ''];

                break;
            }
        }

        $arm = in_array($platform, ['Android', 'iOS'], true) || ($platform === 'macOS' && ! str_contains($userAgent, 'Intel')) || str_contains($userAgent, 'ARM');

        return ['mobile' => $mobile, 'model' => '', 'architecture' => $arm ? 'arm' : 'x86', 'platform' => $platform, 'platformVersion' => $version];
    }

    /**
     * As `_updateUserAgent()`: an empty user agent keeps the one of the browser.
     *
     * @return array{string, array<string, mixed>}
     */
    private function userAgent(): array
    {
        $userAgent = $this->options['userAgent'] ?? null;
        $locale = $this->options['locale'] ?? null;

        return ['Emulation.setUserAgentOverride', [
            'userAgent' => is_string($userAgent) ? $userAgent : '',
            ...(is_string($locale) ? ['acceptLanguage' => $locale] : []),
            ...(is_string($userAgent) && $userAgent !== '' ? ['userAgentMetadata' => $this->clientHints($userAgent, ($this->options['isMobile'] ?? false) === true)] : []),
        ]];
    }

    /**
     * The calls of the network for the tab and, as `_forEachSession()`, for each frame of another
     * site and each dedicated worker in its own session.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function emulateNetwork(Page $page, array $calls): void
    {
        $this->sendToFrames($page, $calls);

        foreach ($page->frames()->workers() as $session) {
            $this->sendAll($session, $calls);
        }
    }

    /** @return list<Session> that of the tab and of each frame of another site */
    private function sessions(Page $page): array
    {
        return array_values(array_filter([$page->frames()->session($page->frames()->main()->id()), ...$page->frames()->sessions()], static fn (?Session $session): bool => $session instanceof Session));
    }

    /**
     * Sends the calls to each session without a wait for the answers.
     *
     * @param  list<Session>  $sessions
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function notifyAll(array $sessions, array $calls): void
    {
        foreach ($sessions as $session) {
            $this->notifySession($session, $calls);
        }
    }

    /**
     * Sends the calls one after the other; a session that just left takes nothing, as in Playwright.
     *
     * @param  list<array{string, array<string, mixed>}>  $calls
     */
    private function sendAll(Session $session, array $calls): void
    {
        foreach ($calls as [$method, $params]) {
            try {
                Call::send($session, $method, $params);
            } catch (BrowserException|GoneException) {
                return;
            }
        }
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
     * Sends `Browser.grantPermissions` with the permissions of Chrome that the table gives.
     *
     * @param  list<string>  $permissions
     * @param  string  $origin  `*` for every origin
     * @param  array<string, list<string>>  $table
     */
    private function grant(array $permissions, string $origin, array $table): void
    {
        $this->chrome->send('Browser.grantPermissions', [
            ...($origin === '*' ? [] : ['origin' => $origin]),
            'browserContextId' => $this->id,
            'permissions' => array_merge(...array_map(static fn (string $permission): array => $table[$permission], $permissions)),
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

        foreach ($this->emulation($page) as [$method, $params]) {
            $page->send($method, $params);
        }
    }

    /**
     * The emulation of the context for each session of a page, in the order of `_initialize()` of a
     * frame session of Playwright, without the viewport and the network, which belong to the tab.
     *
     * @return list<array{string, array<string, mixed>}>
     */
    private function emulation(Page $page): array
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
            is_string($userAgent) || is_string($locale) ? $this->userAgent() : null,
            is_string($locale) ? ['Emulation.setLocaleOverride', ['locale' => $locale]] : null,
            is_string($option('timezoneId')) ? ['Emulation.setTimezoneOverride', ['timezoneId' => $option('timezoneId')]] : null,
            is_array($option('geolocation')) ? ['Emulation.setGeolocationOverride', $option('geolocation')] : null,
            $this->media($page),
        ]));

        return $calls;
    }

    /**
     * As `emulatedMedia()` of Playwright: the media of the page, then the option of the context, then
     * the default. `no-override`, which leaves a feature to the browser, goes as an empty value.
     *
     * @return array{string, array<string, mixed>}
     */
    private function media(Page $page): array
    {
        $media = $page->media();
        /** @var array<string, string> $options */
        $options = $this->options;
        $features = [
            'prefers-color-scheme' => $media['colorScheme'] ?? $options['colorScheme'] ?? 'light',
            'prefers-reduced-motion' => $media['reducedMotion'] ?? $options['reducedMotion'] ?? 'no-preference',
            'forced-colors' => $media['forcedColors'] ?? $options['forcedColors'] ?? 'none',
            'prefers-contrast' => $media['contrast'] ?? $options['contrast'] ?? 'no-preference',
        ];
        $value = static fn (string $value): string => $value === 'no-override' ? '' : $value;

        return ['Emulation.setEmulatedMedia', [
            'media' => $value($media['media'] ?? ''),
            'features' => array_map(static fn (string $name, string $feature): array => ['name' => $name, 'value' => $value($feature)], array_keys($features), $features),
        ]];
    }
}
