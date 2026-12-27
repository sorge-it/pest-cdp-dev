<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\LimitException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\NotImplementedException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * One call of a method of `Frame` in the protocol of Playwright 1.65.1, for `Client::execute()`. The
 * parameters go through the validator in the order of the scheme, before the call goes into the
 * trace.
 *
 * @internal
 *
 * @phpstan-import-type Payload from FileUpload
 */
final readonly class FrameCalls
{
    /** The methods with `slowMo` in `protocolMetainfo.ts`. */
    private const array SLOW = [
        'blur', 'check', 'click', 'dblclick', 'dragAndDrop', 'drop', 'fill', 'focus', 'goto', 'hover', 'press', 'selectOption', 'setInputFiles', 'tap', 'type',
        'uncheck',
    ];

    private const string TAP = 'The page does not support tap. Use hasTouch context option to enable touch support.';

    private const string WEBMCP = 'WebMCP is not enabled. Launch the browser with the "--enable-features=WebMCP" argument.';

    /**
     * @param  Page  $page  with the frame of the call
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  the object that a value names, by the path of the value and the type
     */
    public function __construct(
        private Page $page,
        private string $method,
        private array $params,
        private Closure $reference,
    ) {}

    /** @return array<string, mixed>|null the result of the protocol; null for a method that is not one of them */
    public function result(): ?array
    {
        return match ($this->method) {
            'ariaSnapshot', 'ariaSnapshotJSON' => $this->ariaSnapshot(),
            'blur' => $this->done($this->locator()->blur(...)),
            'check' => $this->act(static fn (Locator $locator, array $options) => $locator->check($options), 'force', 'scroll', 'position', 'trial'),
            'click' => $this->act(static fn (Locator $locator, array $options) => $locator->click($options), 'force', 'scroll', 'noWaitAfter', 'modifiers', 'position', 'delay', 'button', 'clickCount', 'trial', 'steps'),
            'content' => $this->content(),
            'dblclick' => $this->act(static fn (Locator $locator, array $options) => $locator->dblclick($options), 'force', 'scroll', 'modifiers', 'position', 'delay', 'button', 'trial', 'steps'),
            'dragAndDrop' => $this->dragAndDrop(),
            'drop' => $this->drop(),
            'expect' => $this->expect(),
            'fill' => $this->write('value', static fn (Locator $locator, string $value, array $options) => $locator->fill($value, $options), 'force'),
            'focus' => $this->done($this->locator()->focus(...)),
            'getAttribute' => $this->getAttribute(),
            'goto' => $this->goto(),
            'hideHighlight' => $this->highlight(static fn (Locator $locator) => $locator->hideHighlight()),
            'highlight' => $this->highlight(static fn (Locator $locator, string $style) => $locator->highlight($style)),
            'hover' => $this->act(static fn (Locator $locator, array $options) => $locator->hover($options), 'force', 'scroll', 'modifiers', 'position', 'trial'),
            'innerHTML' => $this->value($this->locator()->innerHTML(...)),
            'innerText' => $this->value($this->locator()->innerText(...)),
            'inputValue' => $this->value($this->locator()->inputValue(...)),
            'isChecked' => $this->value($this->locator()->isChecked(...)),
            'isDisabled' => $this->value($this->locator()->isDisabled(...)),
            'isEditable' => $this->value($this->locator()->canBeEdited(...)),
            'isEnabled' => $this->value($this->locator()->isEnabled(...)),
            'isHidden' => $this->value($this->locator()->isHidden(...)),
            'isVisible' => $this->value($this->locator()->isVisible(...)),
            'press' => $this->write('key', $this->press(...), 'delay', 'noWaitAfter'),
            'queryCount' => $this->value($this->locatorWithoutStrict()->count(...)),
            'resolveSelector' => $this->resolveSelector(),
            'selectOption' => $this->selectOption(),
            'setContent' => $this->setContent(),
            'setInputFiles' => $this->setInputFiles(),
            'tap' => $this->act($this->tap(...), 'force', 'scroll', 'modifiers', 'position', 'trial'),
            'textContent' => $this->value($this->locator()->textContent(...)),
            'title' => $this->value($this->page->title(...)),
            'type' => $this->write('text', static fn (Locator $locator, string $text, array $options) => $locator->type($text, $options), 'delay'),
            'uncheck' => $this->act(static fn (Locator $locator, array $options) => $locator->uncheck($options), 'force', 'scroll', 'position', 'trial'),
            'waitForSelector' => $this->waitForSelector(),
            'waitForTimeout' => $this->waitForTimeout(),
            'webmcpCallTool' => $this->webmcpCallTool(),
            'webmcpTools' => ['tools' => $this->run($this->webmcpTools(...))],
            default => null,
        };
    }

    /** @return array{valueOrLabel?: string, value?: string, label?: string, index?: int} */
    private static function choice(mixed $value, string $path): array
    {
        $choice = Validator::object($value, $path);

        return array_filter([
            'valueOrLabel' => Validator::optional($choice, 'valueOrLabel', $path, Validator::string(...)),
            'value' => Validator::optional($choice, 'value', $path, Validator::string(...)),
            'label' => Validator::optional($choice, 'label', $path, Validator::string(...)),
            'index' => Validator::optional($choice, 'index', $path, Validator::integer(...)),
        ], static fn (string|int|null $key): bool => $key !== null);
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
        $files = FileUpload::from($this->params, $this->reference);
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
            'expectedValue' => Validator::optional($this->params, 'expectedValue', '', $this->argument(...)) ?? ['v' => 'undefined'],
            'useInnerText' => Validator::optional($this->params, 'useInnerText', '', Validator::boolean(...)),
        ];
        $isNot = Validator::required($this->params, 'isNot', '', 'boolean', Validator::boolean(...));

        if ($matcher['expression'] === 'to.match.aria') {
            throw NotImplementedException::outOfScope('`to.match.aria` of `expect` of `Playwright\Client::execute()`');
        }

        $list = $matcher['expression'] === 'to.have.count' || str_ends_with($matcher['expression'], '.array');

        return $this->done(function () use ($selector, $matcher, $isNot, $list): void {
            try {
                new Locator($this->page, $selector ?? ':root', ! $list)->expect($matcher, $isNot);
            } catch (BrowserException|GoneException|LimitException|TimeoutException $exception) {
                throw new BrowserException('Expect failed: '.$exception->getMessage(), previous: $exception);
            }
        });
    }

    /** @return array<string, mixed> */
    private function getAttribute(): array
    {
        $locator = $this->locator();
        $name = $this->required('name');

        return $this->value(static fn (): ?string => $locator->getAttribute($name));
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

    /** @param  array<string, mixed>  $options */
    private function press(Locator $locator, string $key, array $options): void
    {
        if (! Keyboard::knows($key)) {
            throw new BrowserException(sprintf('Unknown key: "%s"', $key));
        }

        $locator->press($key, $options);
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function resolveSelector(): array
    {
        $locator = $this->locatorWithoutStrict();

        if ($this->string('sdkLanguage') !== null) {
            throw NotImplementedException::outOfScope('`sdkLanguage` of `resolveSelector` of `Playwright\Client::execute()`');
        }

        $testId = $this->page->context()->options()['testIdAttributeName'] ?? null;

        return ['resolvedSelector' => $locator->resolve(is_string($testId) ? $testId : 'data-testid')];
    }

    /** @return array<string, mixed> */
    private function selectOption(): array
    {
        $locator = $this->locator();
        Validator::optional($this->params, 'elements', '', fn (mixed $value, string $path): array => Validator::array($value, $path, fn (mixed $element, string $at): object => ($this->reference)($element, $at, 'ElementHandle')));
        $choices = Validator::optional($this->params, 'options', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, self::choice(...))) ?? [];
        $force = $this->boolean('force');

        return ['values' => $this->run(static fn (): array => $locator->select($choices, $force))];
    }

    /** @return array<string, mixed> */
    private function setContent(): array
    {
        $html = $this->required('html');
        $waitUntil = ContextOptions::goto(array_intersect_key($this->params, ['waitUntil' => true]))['waitUntil'] ?? 'load';

        return $this->done(fn (): Page => $this->page->setContent($html, $waitUntil));
    }

    /** @return array<string, mixed> */
    private function setInputFiles(): array
    {
        $locator = $this->locator();
        $files = FileUpload::from($this->params, $this->reference);

        return $this->done(static function () use ($locator, $files): void {
            $files->assertOneSource();
            $files->payloads === null
                ? $locator->uploadPaths($files->paths ?? [(string) $files->directory], $files->paths === null)
                : $locator->upload($files->payloads);
        });
    }

    /** @param  array<string, mixed>  $options */
    private function tap(Locator $locator, array $options): void
    {
        if (($this->page->context()->options()['hasTouch'] ?? false) !== true) {
            throw new BrowserException(self::TAP);
        }

        $locator->touch(ClickOptions::from($options));
    }

    /** @return array<string, mixed> */
    private function waitForSelector(): array
    {
        $locator = $this->locator();
        $state = Validator::optional($this->params, 'state', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['attached', 'detached', 'visible', 'hidden'])) ?? 'visible';
        $omit = $this->boolean('omitReturnValue');

        $element = $this->run(static fn (): ?Element => $locator->waitForElement($state));

        return $element instanceof Element && ! $omit ? ['element' => ['guid' => $element->guid()]] : [];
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
        $input = Validator::required($this->params, 'input', '', 'object', $this->argument(...));

        return ['result' => $this->run(function () use ($name, $input): mixed {
            $names = array_filter(array_column($this->webmcpTools(), 'name'), is_string(...));

            if (! in_array($name, $names, true)) {
                throw new BrowserException(sprintf('No WebMCP tool named "%s".%s', $name, $names === [] ? ' The frame does not register any WebMCP tools.' : sprintf(' Available tools: %s.', implode(', ', $names))));
            }

            return new Locator($this->page, ':root')->callWebMcpTool($name, $input);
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

    /** The locator of the parameters `selector` and `strict`. */
    private function locator(): Locator
    {
        return new Locator($this->page, $this->required('selector'), $this->strict());
    }

    /** The locator of a method that has no parameter `strict`. */
    private function locatorWithoutStrict(): Locator
    {
        return new Locator($this->page, $this->required('selector'), $this->strictSelectors());
    }

    private function strict(): bool
    {
        return Validator::optional($this->params, 'strict', '', Validator::boolean(...)) ?? $this->strictSelectors();
    }

    /** The option of the context, which holds without the parameter `strict`. */
    private function strictSelectors(): bool
    {
        return ($this->page->context()->options()['strictSelectors'] ?? false) === true;
    }

    private function required(string $key): string
    {
        return Validator::required($this->params, $key, '', 'string', Validator::string(...));
    }

    private function string(string $key): ?string
    {
        return Validator::optional($this->params, $key, '', Validator::string(...));
    }

    private function boolean(string $key): bool
    {
        return Validator::optional($this->params, $key, '', Validator::boolean(...)) ?? false;
    }

    /**
     * The parameters of these keys, checked as the options of a click.
     *
     * @return array<string, mixed>
     */
    private function options(string ...$keys): array
    {
        $options = array_intersect_key($this->params, array_flip($keys));
        ClickOptions::from($options);

        return $options;
    }

    /**
     * Runs the action on the locator with the options of these keys.
     *
     * @param  Closure(Locator, array<string, mixed>): void  $action
     * @return array<string, mixed>
     */
    private function act(Closure $action, string ...$keys): array
    {
        $locator = $this->locator();
        $options = $this->options(...$keys);

        return $this->done(static fn () => $action($locator, $options));
    }

    /**
     * Runs the action on the locator with the text of the parameter and the options of these keys.
     *
     * @param  Closure(Locator, string, array<string, mixed>): void  $action
     * @return array<string, mixed>
     */
    private function write(string $key, Closure $action, string ...$keys): array
    {
        $locator = $this->locator();
        $text = $this->required($key);
        $options = $this->options(...$keys);

        return $this->done(static fn () => $action($locator, $text, $options));
    }

    /** @return array<string, mixed> without the value for null, which JSON leaves out as `undefined` */
    private function value(Closure $read): array
    {
        $value = $this->run(static fn (): mixed => $read());

        return $value === null ? [] : ['value' => $value];
    }

    /** @return array<string, mixed> */
    private function done(Closure $call): array
    {
        $this->run(static fn (): mixed => $call());

        return [];
    }

    /**
     * Runs the call as the method in the trace, and an action with the wait for slowMo after it.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     */
    private function run(Closure $call): mixed
    {
        $params = $this->params;

        // As Playwright, the trace does not keep the bytes of a file.
        if (is_array($params['payloads'] ?? null)) {
            $params['payloads'] = array_map(static fn (mixed $payload): array => [...Validator::object($payload, ''), 'buffer' => '<Buffer>'], $params['payloads']);
        }

        return in_array($this->method, self::SLOW, true)
            ? $this->page->action('Frame', $this->method, $params, $call)
            : $this->page->trace('Frame', $this->method, $params, $call);
    }

    /**
     * A `SerializedArgument`, whose value may name a handle.
     *
     * @return array<string, mixed> its value
     */
    private function argument(mixed $value, string $path): array
    {
        $argument = Validator::object($value, $path);
        $serialized = Validator::required($argument, 'value', $path, 'object', SerializedValue::check(...));
        Validator::required($argument, 'handles', $path, 'array', fn (mixed $handles, string $at): array => Validator::array($handles, $at, fn (mixed $handle, string $here): object => ($this->reference)($handle, $here, '*')));

        return $serialized;
    }
}
