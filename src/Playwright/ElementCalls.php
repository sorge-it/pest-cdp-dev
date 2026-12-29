<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The methods that act on an element of a frame, which `Frame` finds with a selector and an
 * `ElementHandle` is.
 *
 * @internal
 */
abstract readonly class ElementCalls extends Calls
{
    private const string TAP = 'The page does not support tap. Use hasTouch context option to enable touch support.';

    /** The locator of the element that the call acts on, by the parameters. */
    abstract protected function locator(): Locator;

    /**
     * The locator of the parameter `selector`, inside the object that gets the call.
     *
     * @param  bool  $all  for a call without the parameter `strict`, which takes each match
     */
    abstract protected function search(bool $all = false): Locator;

    /** The value that the code of the call gets before its argument. */
    abstract protected function subject(): Element|JSHandle|null;

    /** @return array{guid: string} the handle as the protocol names it */
    protected static function handle(Handle $handle): array
    {
        return ['guid' => $handle->guid()];
    }

    /** @return array<string, mixed>|null the result of a method that runs code */
    protected function evaluation(): ?array
    {
        return match ($this->method) {
            'evaluateExpression' => $this->evaluate(static fn (Evaluation $code, Page $page, Element|JSHandle|null $subject): array => ['value' => SerializedValue::fromPage($code->value($page, $subject))]),
            'evaluateExpressionHandle' => $this->evaluate(static fn (Evaluation $code, Page $page, Element|JSHandle|null $subject): array => ['handle' => self::handle($code->handle($page, $subject))]),
            default => null,
        };
    }

    /** @return array<string, mixed>|null the result of a method on an element, or on what a selector finds */
    protected function onElement(): ?array
    {
        return match ($this->method) {
            'check' => $this->act(static fn (Locator $locator, array $options) => $locator->check($options), 'force', 'scroll', 'position', 'trial'),
            'click' => $this->act(static fn (Locator $locator, array $options) => $locator->click($options), 'force', 'scroll', 'noWaitAfter', 'modifiers', 'position', 'delay', 'button', 'clickCount', 'trial', 'steps'),
            'dblclick' => $this->act(static fn (Locator $locator, array $options) => $locator->dblclick($options), 'force', 'scroll', 'modifiers', 'position', 'delay', 'button', 'trial', 'steps'),
            'dispatchEvent' => $this->dispatchEvent(),
            'evalOnSelector' => $this->evalOnSelector(),
            'evalOnSelectorAll' => $this->evalOnSelectorAll(),
            'fill' => $this->write('value', static fn (Locator $locator, string $value, array $options) => $locator->fill($value, $options), 'force'),
            'focus' => $this->done($this->locator()->focus(...)),
            'getAttribute' => $this->getAttribute(),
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
            'querySelector' => $this->querySelector(),
            'querySelectorAll' => $this->querySelectorAll(),
            'selectOption' => $this->selectOption(),
            'setInputFiles' => $this->setInputFiles(),
            'tap' => $this->act($this->tap(...), 'force', 'scroll', 'modifiers', 'position', 'trial'),
            'textContent' => $this->value($this->locator()->textContent(...)),
            'type' => $this->write('text', static fn (Locator $locator, string $text, array $options) => $locator->type($text, $options), 'delay'),
            'uncheck' => $this->act(static fn (Locator $locator, array $options) => $locator->uncheck($options), 'force', 'scroll', 'position', 'trial'),
            'waitForSelector' => $this->waitForSelector(),
            default => null,
        };
    }

    protected function strict(): bool
    {
        return Validator::optional($this->params, 'strict', '', Validator::boolean(...)) ?? $this->strictSelectors();
    }

    /** The option of the context, which holds without the parameter `strict`. */
    protected function strictSelectors(): bool
    {
        return ($this->page->context()->options()['strictSelectors'] ?? false) === true;
    }

    /**
     * The parameters of these keys, checked in their order as the options of a click.
     *
     * @return array<string, mixed>
     */
    protected function options(string ...$keys): array
    {
        $options = array_intersect_key($this->params, array_flip($keys));

        foreach ($keys as $key) {
            ClickOptions::from(array_intersect_key($options, [$key => true]));
        }

        return $options;
    }

    /**
     * As `SerializedValue::argument()`.
     *
     * @return array{array<string, mixed>, list<Handle>}
     */
    protected function argument(mixed $value, string $path): array
    {
        return SerializedValue::argument($value, $path, $this->reference);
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

    /**
     * Runs the code of the parameters with the page and the subject of the call.
     *
     * @param  Closure(Evaluation, Page, Element|JSHandle|null): array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function evaluate(Closure $run): array
    {
        $code = Evaluation::from($this->params, $this->reference);

        return $this->run(fn (): array => $run($code, $this->page, $this->subject()));
    }

    /** @return array<string, mixed> */
    private function dispatchEvent(): array
    {
        $locator = $this->locator();
        $type = $this->required('type');
        [$init, $handles] = Validator::required($this->params, 'eventInit', '', 'object', $this->argument(...));

        return $this->done(static fn () => $locator->withObjects($handles)->dispatchEvent($type, $init));
    }

    /** @return array<string, mixed> */
    private function evalOnSelector(): array
    {
        $locator = $this->search();
        $code = Evaluation::from($this->params, $this->reference);

        return $this->run(function () use ($locator, $code): array {
            $element = $locator->find() ?? throw new BrowserException(sprintf('Failed to find element matching selector "%s"', $locator->selector()));

            try {
                return ['value' => SerializedValue::fromPage($code->value($element->page(), $element))];
            } finally {
                $element->dispose();
            }
        });
    }

    /** @return array<string, mixed> */
    private function evalOnSelectorAll(): array
    {
        $locator = $this->search(all: true);
        $code = Evaluation::from($this->params, $this->reference);

        return $this->run(static fn (): array => ['value' => SerializedValue::fromPage($locator->withObjects($code->handles())->callOnAll($code->source(asJson: true)))]);
    }

    /** @return array<string, mixed> */
    private function querySelector(): array
    {
        $element = $this->run($this->search()->find(...));

        return $element instanceof Element ? ['element' => self::handle($element)] : [];
    }

    /** @return array<string, mixed> */
    private function querySelectorAll(): array
    {
        return ['elements' => array_map(self::handle(...), $this->run($this->search(all: true)->findAll(...)))];
    }

    /** @return array<string, mixed> */
    private function getAttribute(): array
    {
        $locator = $this->locator();
        $name = $this->required('name');

        return $this->value(static fn (): ?string => $locator->getAttribute($name));
    }

    /** @param  array<string, mixed>  $options */
    private function press(Locator $locator, string $key, array $options): void
    {
        if (! Keyboard::knows($key)) {
            throw new BrowserException(sprintf('Unknown key: "%s"', $key));
        }

        $locator->press($key, $options);
    }

    /** @return array<string, mixed> */
    private function selectOption(): array
    {
        $locator = $this->locator();
        $elements = Validator::optional($this->params, 'elements', '', fn (mixed $value, string $path): array => Validator::array($value, $path, function (mixed $element, string $at): Element {
            $element = ($this->reference)($element, $at, 'ElementHandle');
            assert($element instanceof Element);

            return $element;
        })) ?? [];
        $choices = Validator::optional($this->params, 'options', '', static fn (mixed $value, string $path): array => Validator::array($value, $path, self::choice(...))) ?? [];
        $force = $this->boolean('force');

        return ['values' => $this->run(static fn (): array => $locator->select($choices, $force, $elements))];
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
        // As Playwright, an element gets a touch also without the option.
        if ($this->type() === 'Frame' && ($this->page->context()->options()['hasTouch'] ?? false) !== true) {
            throw new BrowserException(self::TAP);
        }

        $locator->touch(ClickOptions::from($options));
    }

    /** @return array<string, mixed> */
    private function waitForSelector(): array
    {
        $locator = $this->search();
        $state = Validator::optional($this->params, 'state', '', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['attached', 'detached', 'visible', 'hidden'])) ?? 'visible';
        $omit = $this->type() === 'Frame' && $this->boolean('omitReturnValue');

        $element = $this->run(static fn (): ?Element => $locator->waitForElement($state));

        return $element instanceof Element && ! $omit ? ['element' => self::handle($element)] : [];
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
}
