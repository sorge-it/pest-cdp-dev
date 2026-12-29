<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The methods of `Frame`.
 *
 * @internal
 */
final readonly class FrameCalls extends ElementCalls
{
    protected const array SLOW = [
        'blur', 'check', 'click', 'dblclick', 'dispatchEvent', 'dragAndDrop', 'drop', 'fill', 'focus', 'goto', 'hover', 'press', 'selectOption', 'setInputFiles',
        'tap', 'type', 'uncheck',
    ];

    private const string WEBMCP = 'WebMCP is not enabled. Launch the browser with the "--enable-features=WebMCP" argument.';

    /**
     * As `addScriptTag()` and `addStyleTag()` of Playwright. The policy of the page stops a style in
     * the document without an event of the style, so that of the policy ends the wait, unless the
     * policy only reports.
     */
    private const string ADD_TAG = <<<'JS'
        async ({ method, url, content, type }) => {
            const node = document.createElement(method === 'addScriptTag' ? 'script' : url === null ? 'style' : 'link');
            const isInline = method === 'addScriptTag' && url === null;
            const end = new AbortController();
            const loaded = isInline ? null : new Promise((resolve, reject) => {
                node.onload = resolve;
                node.onerror = () => reject(new Error(`Failed to load ${method === 'addScriptTag' ? 'script' : 'style'} at ${node.src ?? node.href}`));
                document.addEventListener('securitypolicyviolation', (event) => event.disposition === 'enforce' && reject(event), { signal: end.signal });
            });

            if (isInline) {
                Object.assign(node, { type: type || 'text/javascript', text: content });
            } else if (method === 'addScriptTag') {
                Object.assign(node, { src: url, ...(type ? { type } : {}) });
            } else {
                Object.assign(node, url === null ? { type: 'text/css', textContent: content } : { rel: 'stylesheet', href: url });
            }

            document.head.append(node);

            try {
                await loaded;
            } finally {
                end.abort();
            }

            return node;
        }
        JS;

    /** @return array<string, mixed>|null the result of the protocol; null for a method that is not one of them */
    public function result(): ?array
    {
        return match ($this->method) {
            'addScriptTag', 'addStyleTag' => $this->addTag(),
            'ariaSnapshot', 'ariaSnapshotJSON' => $this->ariaSnapshot(),
            'blur' => $this->done($this->locator()->blur(...)),
            'content' => $this->content(),
            'dragAndDrop' => $this->dragAndDrop(),
            'drop' => $this->drop(),
            'expect' => $this->expect(),
            'frameElement' => $this->frameElement(),
            'goto' => $this->goto(),
            'hideHighlight' => $this->highlight(static fn (Locator $locator) => $locator->hideHighlight()),
            'highlight' => $this->highlight(static fn (Locator $locator, string $style) => $locator->highlight($style)),
            'queryCount' => $this->value($this->locatorWithoutStrict()->count(...)),
            'resolveSelector' => $this->resolveSelector(),
            'setContent' => $this->setContent(),
            'title' => $this->value($this->page->title(...)),
            'waitForFunction' => $this->waitForFunction(),
            'waitForTimeout' => $this->waitForTimeout(),
            'webmcpCallTool' => $this->webmcpCallTool(),
            'webmcpTools' => ['tools' => $this->run($this->webmcpTools(...))],
            default => $this->evaluation() ?? $this->onElement(),
        };
    }

    protected function type(): string
    {
        return 'Frame';
    }

    protected function locator(): Locator
    {
        return $this->search();
    }

    protected function search(bool $all = false): Locator
    {
        return new Locator($this->page, $this->required('selector'), ! $all && $this->strict());
    }

    protected function subject(): Element|JSHandle|null
    {
        return null;
    }

    /** @return array<string, mixed> an `ExpectedTextValue` */
    private static function expectedText(mixed $value, string $path): array
    {
        $text = Validator::object($value, $path);

        return array_filter([
            'string' => Validator::optional($text, 'string', $path, Validator::string(...)),
            'regexSource' => Validator::optional($text, 'regexSource', $path, Validator::string(...)),
            'regexFlags' => Validator::optional($text, 'regexFlags', $path, Validator::string(...)),
            'matchSubstring' => Validator::optional($text, 'matchSubstring', $path, Validator::boolean(...)),
            'ignoreCase' => Validator::optional($text, 'ignoreCase', $path, Validator::boolean(...)),
            'normalizeWhiteSpace' => Validator::optional($text, 'normalizeWhiteSpace', $path, Validator::boolean(...)),
        ], static fn (string|bool|null $key): bool => $key !== null);
    }

    /** @return array<string, mixed> */
    private function addTag(): array
    {
        $tag = ['method' => $this->method, 'url' => $this->string('url'), 'content' => $this->string('content'), 'type' => $this->method === 'addScriptTag' ? $this->string('type') : null];

        return ['element' => $this->run(function () use ($tag): array {
            if (in_array($tag['url'], [null, ''], true) && in_array($tag['content'], [null, ''], true)) {
                throw new BrowserException('Provide an object with a `url`, `path` or `content` property');
            }

            return self::handle($this->withPolicyError(fn (): Handle => new Evaluation(self::ADD_TAG, $tag, true)->handle($this->page)));
        })];
    }

    /**
     * As `_raceWithCSPError()` of Playwright: an error of the content security policy in the console
     * during the call fails it with its text.
     *
     * @param  Closure(): Handle  $call
     */
    private function withPolicyError(Closure $call): Handle
    {
        // An error from before the call has nothing to do with it.
        $this->page->readReports();
        $error = null;
        $entry = static function (array $params) use (&$error): void {
            $entry = is_array($params['entry'] ?? null) ? $params['entry'] : [];
            $text = $entry['text'] ?? null;

            if (($entry['level'] ?? null) === 'error' && is_string($text) && preg_match('/Content[ -]Security[ -]Policy/', $text) === 1) {
                $error ??= $text;
            }
        };
        $this->page->frames()->on('Log.entryAdded', $entry);

        try {
            $handle = $call();
            $this->page->readReports();
        } catch (BrowserException $browserException) {
            $this->page->readReports();

            throw $error === null ? $browserException : new BrowserException($error, previous: $browserException);
        } finally {
            $this->page->frames()->off('Log.entryAdded', $entry);
        }

        return $error === null ? $handle : throw new BrowserException($error);
    }

    /** @return array<string, mixed> */
    private function ariaSnapshot(): array
    {
        $ai = Validator::optional($this->params, 'mode', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['ai', 'default'])) === 'ai';
        $selector = $this->string('selector');
        $depth = Validator::optional($this->params, 'depth', '', Validator::integer(...));
        $boxes = $this->boolean('boxes');

        return ['snapshot' => $this->run(function () use ($ai, $selector, $depth, $boxes): string|array {
            $snapshot = new AriaSnapshot($this->page, $ai, $boxes);
            $nodes = $snapshot->nodes($selector, $depth);

            return $this->method === 'ariaSnapshot' ? $snapshot->yaml($nodes) : $nodes;
        })];
    }

    /** @return array<string, mixed> */
    private function content(): array
    {
        $includeShadow = $this->boolean('includeShadow');

        return $this->value(fn (): string => $this->page->content($includeShadow));
    }

    /** @return array<string, mixed> */
    private function dragAndDrop(): array
    {
        [$source, $target] = [$this->required('source'), $this->required('target')];
        $options = $this->options('force', 'scroll', 'trial');
        Validator::optional($this->params, 'sourcePosition', '', Validator::point(...));
        Validator::optional($this->params, 'targetPosition', '', Validator::point(...));
        $strict = $this->strict();
        $options += [...$this->options('steps'), ...array_intersect_key($this->params, ['sourcePosition' => true, 'targetPosition' => true])];

        return $this->done(fn () => new Locator($this->page, $source, $strict)->dragTo(new Locator($this->page, $target, $strict), $options));
    }

    /** @return array<string, mixed> */
    private function drop(): array
    {
        $locator = $this->locator();
        $position = Validator::optional($this->params, 'position', '', Validator::point(...));
        // As Playwright, a directory is no parameter of it.
        $files = FileUpload::from(array_diff_key($this->params, ['localDirectory' => true, 'directoryStream' => true]), $this->reference);
        $data = Validator::optional($this->params, 'data', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, static function (mixed $entry, string $at): array {
            $entry = Validator::object($entry, $at);

            return [
                'mimeType' => Validator::required($entry, 'mimeType', $at, 'string', Validator::string(...)),
                'value' => Validator::required($entry, 'value', $at, 'string', Validator::string(...)),
            ];
        })) ?? [];

        return $this->done(static function () use ($locator, $position, $files, $data): void {
            if ($files->isEmpty() && $data === []) {
                throw new BrowserException('At least one of "files" or "data" must be provided.');
            }

            $locator->drop($files->isEmpty() ? [] : $files->contents(), $data, $position);
        });
    }

    /** @return array<string, mixed> */
    private function expect(): array
    {
        $selector = $this->string('selector');
        $matcher = [
            'expression' => $this->required('expression'),
            'expressionArg' => $this->params['expressionArg'] ?? null,
            'pseudo' => Validator::optional($this->params, 'pseudo', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['before', 'after'])),
            'expectedText' => Validator::optional($this->params, 'expectedText', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, self::expectedText(...))),
            'expectedNumber' => Validator::optional($this->params, 'expectedNumber', '', Validator::float(...)),
            'expectedValue' => Validator::optional($this->params, 'expectedValue', '', $this->argument(...)) ?? [['v' => 'undefined'], []],
            'useInnerText' => Validator::optional($this->params, 'useInnerText', '', Validator::boolean(...)),
        ];
        $isNot = Validator::required($this->params, 'isNot', '', 'boolean', Validator::boolean(...));
        [$matcher['expectedValue'], $handles] = $matcher['expectedValue'];

        $isTemplate = $matcher['expression'] === 'to.match.aria';
        $list = $matcher['expression'] === 'to.have.count' || str_ends_with($matcher['expression'], '.array');

        return $this->done(function () use ($selector, $matcher, $handles, $isNot, $isTemplate, $list): void {
            try {
                if ($isTemplate) {
                    $matcher['expectedValue'] = $this->ariaTemplate($matcher['expectedValue']);
                }

                new Locator($this->page, $selector ?? ($isTemplate ? 'body' : ':root'), ! $list)->withObjects($handles)->expect($matcher, $isNot);
            } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
                throw new BrowserException('Expect failed: '.$exception->getMessage(), previous: $exception);
            }
        });
    }

    /**
     * The nodes of an ARIA template, which the document reads.
     *
     * @param  array<string, mixed>  $value  the YAML as a `SerializedValue`
     * @return array<string, mixed>
     */
    private function ariaTemplate(array $value): array
    {
        $text = is_string($value['s'] ?? null) ? $value['s'] : null;

        // As Playwright: an empty template matches nothing.
        if ($text === '') {
            return [];
        }

        $read = rtrim((string) file_get_contents(__DIR__.'/ariaTemplate.js'));
        $answer = $this->page->frame()->evaluateRaw(sprintf('%s(%s)', $read, json_encode($text ?? '', JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), isolated: true);
        assert(is_array($answer));
        /** @var array<string, mixed>|null $template */
        $template = $answer['template'] ?? null;

        return $template ?? throw new BrowserException(Call::string($answer, 'error'));
    }

    /** @return array<string, mixed> */
    private function frameElement(): array
    {
        return ['element' => $this->run(function (): array {
            [$parent, $object] = $this->page->frame()->owner();

            return self::handle(new Element($this->page->inFrame($parent), $object));
        })];
    }

    /** @return array<string, mixed> */
    private function goto(): array
    {
        $url = $this->required('url');
        $options = ContextOptions::goto(array_diff_key($this->params, ['timeout' => true]));

        return $this->done(fn (): Page => $this->page->goto($url, $options));
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @param  Closure(Locator, string): void  $call
     * @return array<string, mixed>
     */
    private function highlight(Closure $call): array
    {
        $call($this->locatorWithoutStrict(), $this->method === 'highlight' ? $this->string('style') ?? '' : '');

        return [];
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function resolveSelector(): array
    {
        $locator = $this->locatorWithoutStrict();
        $language = Validator::optional($this->params, 'sdkLanguage', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['javascript', 'python', 'java', 'csharp']));
        $testId = $this->page->context()->options()['testIdAttributeName'] ?? null;

        $selector = $locator->resolve(is_string($testId) ? $testId : 'data-testid');

        return ['resolvedSelector' => $selector, ...($language === null ? [] : [
            'locatorCode' => $this->page->frame()->evaluateRaw(sprintf('%s(%s, %s)', ConsoleApi::asLocator(), json_encode($language, JSON_THROW_ON_ERROR), json_encode($selector, JSON_THROW_ON_ERROR)), isolated: true),
        ])];
    }

    /** @return array<string, mixed> */
    private function setContent(): array
    {
        $html = $this->required('html');
        $waitUntil = $this->waitUntil();

        return $this->done(fn (): Page => $this->page->setContent($html, $waitUntil));
    }

    /** @return array<string, mixed> */
    private function waitForFunction(): array
    {
        $code = Evaluation::from($this->params, $this->reference);
        $interval = Validator::optional($this->params, 'pollingInterval', '', Validator::float(...));
        $locator = $this->string('selector') === null ? null : $this->locator();

        if ($locator instanceof Locator) {
            return $this->done(static fn () => $locator->withObjects($code->handles())->callUntilTrue($code->source(asJson: false)));
        }

        $this->strict();

        return ['handle' => $this->run(fn (): array => self::handle($code->wait($this->page, $interval)))];
    }

    /** @return array<string, mixed> */
    private function waitForTimeout(): array
    {
        $milliseconds = Validator::required($this->params, 'waitTimeout', '', 'float', Validator::float(...));

        return $this->done(function () use ($milliseconds): void {
            $timeout = Defaults::callTimeout();
            $this->page->wait(min($milliseconds, $timeout) / 1_000);

            if ($milliseconds > $timeout) {
                throw TimeoutException::waiting('The end of the wait', $this->page->frame()->url(), $timeout);
            }
        });
    }

    /** @return array<string, mixed> */
    private function webmcpCallTool(): array
    {
        $name = $this->required('name');
        [$input, $handles] = Validator::required($this->params, 'input', '', 'object', $this->argument(...));

        return ['result' => $this->run(function () use ($name, $input, $handles): array {
            $names = array_filter(array_column($this->webmcpTools(), 'name'), is_string(...));

            if (! in_array($name, $names, true)) {
                throw new BrowserException(sprintf('No WebMCP tool named "%s".%s', $name, $names === [] ? ' The frame does not register any WebMCP tools.' : sprintf(' Available tools: %s.', implode(', ', $names))));
            }

            return SerializedValue::fromPage(new Locator($this->page, ':root')->withObjects($handles)->callWebMcpTool($name, $input));
        })];
    }

    /** @return list<array<array-key, mixed>> */
    private function webmcpTools(): array
    {
        $features = array_merge(...array_map(static fn (string $argument): array => str_starts_with($argument, '--enable-features=') ? explode(',', substr($argument, strlen('--enable-features='))) : [], Chromium::arguments()));

        if (! in_array('WebMCP', $features, true)) {
            throw new BrowserException(self::WEBMCP);
        }

        return new Locator($this->page, ':root')->webMcpTools();
    }

    private function locatorWithoutStrict(): Locator
    {
        return new Locator($this->page, $this->required('selector'), $this->strictSelectors());
    }
}
