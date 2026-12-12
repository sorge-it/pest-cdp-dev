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
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;
use Throwable;

/**
 * A browser context of CDP: its own cookies, storage and cache, as a context of Playwright. Each
 * page of it gets the viewport, locale, timezone, colour scheme, reduced motion and user agent of
 * the options.
 *
 * @internal
 */
final class Context
{
    /**
     * The context options of Playwright that this context knows.
     */
    public const array OPTIONS = ['colorScheme', 'deviceScaleFactor', 'hasTouch', 'isMobile', 'locale', 'reducedMotion', 'timezoneId', 'userAgent', 'viewport'];

    /**
     * @var list<string>
     */
    private array $initScripts = [];

    /**
     * @var list<Page>
     */
    private array $pages = [];

    /**
     * @param  array<string, mixed>  $options
     */
    private function __construct(
        private readonly Chrome $chrome,
        private readonly string $id,
        private readonly array $options,
    ) {}

    /**
     * @param  array<string, mixed>  $options  `viewport`, `deviceScaleFactor`, `isMobile`, `hasTouch`,
     *                                         `locale`, `timezoneId`, `colorScheme`, `reducedMotion`
     *                                         and `userAgent`
     */
    public static function create(Chrome $chrome, array $options): self
    {
        $result = $chrome->send('Target.createBrowserContext', ['disposeOnDetach' => false]);

        return new self($chrome, Call::string($result, 'browserContextId'), $options);
    }

    public function newPage(): Page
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

        $page = new Page($cdpPage, $this);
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
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }

    private function emulate(Page $page): void
    {
        $viewport = $this->options['viewport'] ?? null;
        $width = is_array($viewport) && is_int($viewport['width'] ?? null) ? $viewport['width'] : 1280;
        $height = is_array($viewport) && is_int($viewport['height'] ?? null) ? $viewport['height'] : 720;
        $page->emulateViewport($width, $height);

        if (($this->options['hasTouch'] ?? false) === true) {
            $page->send('Emulation.setTouchEmulationEnabled', ['enabled' => true]);
        }

        $locale = $this->options['locale'] ?? null;

        if (is_string($locale)) {
            $page->send('Emulation.setLocaleOverride', ['locale' => $locale]);
        }

        $timezone = $this->options['timezoneId'] ?? null;

        if (is_string($timezone)) {
            $page->send('Emulation.setTimezoneOverride', ['timezoneId' => $timezone]);
        }

        $features = [];

        // As Playwright: reduced motion is `no-preference` unless set, and `no-override` leaves the
        // feature to the browser.
        foreach (['colorScheme' => ['prefers-color-scheme', null], 'reducedMotion' => ['prefers-reduced-motion', 'no-preference']] as $option => [$feature, $default]) {
            $value = $this->options[$option] ?? $default;

            if (is_string($value) && $value !== 'no-override') {
                $features[] = ['name' => $feature, 'value' => $value];
            }
        }

        if ($features !== []) {
            $page->send('Emulation.setEmulatedMedia', ['features' => $features]);
        }

        $userAgent = $this->options['userAgent'] ?? null;

        if (is_string($userAgent) || is_string($locale)) {
            $page->send('Emulation.setUserAgentOverride', [
                // As Playwright: an empty user agent keeps the one of the browser, and asks for none.
                'userAgent' => is_string($userAgent) ? $userAgent : '',
                ...(is_string($locale) ? ['acceptLanguage' => $locale] : []),
            ]);
        }
    }
}
