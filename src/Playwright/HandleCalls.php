<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * The methods of `JSHandle` and of `ElementHandle`.
 *
 * @internal
 */
final readonly class HandleCalls extends Calls
{
    protected const array SLOW = [
        'check', 'click', 'dblclick', 'dispatchEvent', 'fill', 'focus', 'hover', 'press', 'scrollIntoViewIfNeeded', 'selectOption', 'selectText',
        'setInputFiles', 'tap', 'type', 'uncheck',
    ];

    /** As `getProperties()` of Playwright: the own properties that are enumerable and no accessors. */
    private const string PROPERTIES = <<<'JS'
        (object) => {
            const properties = { __proto__: null };

            for (const key of Reflect.ownKeys(object)) {
                const property = Reflect.getOwnPropertyDescriptor(object, key);

                if (property.enumerable && 'value' in property) {
                    properties[String(key)] = property.value;
                }
            }

            return properties;
        }
        JS;

    /**
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  the object that a value names, by the path of the value and the type
     */
    public function __construct(private Handle $handle, string $method, array $params, Closure $reference)
    {
        parent::__construct($handle->page(), $method, $params, $reference);
    }

    public function result(): ?array
    {
        return match ($this->method) {
            'dispose' => $this->dispose(),
            'getProperty' => $this->getProperty(),
            'getPropertyList' => $this->getPropertyList(),
            'jsonValue' => ['value' => $this->run(fn (): array => SerializedValue::fromPage(Evaluation::json($this->handle)))],
            default => $this->evaluation() ?? ($this->handle instanceof Element ? $this->ofElement($this->handle) ?? $this->onElement() : null),
        };
    }

    protected function type(): string
    {
        return $this->handle instanceof Element ? 'ElementHandle' : 'JSHandle';
    }

    protected function locator(): Locator
    {
        assert($this->handle instanceof Element);

        return $this->handle->locator();
    }

    protected function search(bool $all = false): Locator
    {
        assert($this->handle instanceof Element);

        return new Locator($this->page, $this->required('selector'), ! $all && $this->strict(), within: $this->handle);
    }

    protected function subject(): Handle
    {
        return $this->handle;
    }

    /** @return array<string, mixed>|null the result of a method that only an element has */
    private function ofElement(Element $element): ?array
    {
        return match ($this->method) {
            'boundingBox' => $this->value($element->boundingBox(...)),
            'contentFrame' => $this->frame($element->contentFrame(...)),
            'ownerFrame' => $this->frame($element->ownerFrame(...)),
            'screenshot' => $this->screenshot($element),
            'scrollIntoViewIfNeeded' => $this->done($element->scrollIntoViewIfNeeded(...)),
            'selectText' => $this->selectText($element),
            'waitForElementState' => $this->waitForElementState($element),
            default => null,
        };
    }

    /**
     * As Playwright, not an action of the trace.
     *
     * @return array<string, mixed>
     */
    private function dispose(): array
    {
        $this->handle->dispose();

        return [];
    }

    /**
     * @param  Closure(): ?object  $find
     * @return array<string, mixed>
     */
    private function frame(Closure $find): array
    {
        $frame = $this->run($find);

        return $frame === null ? [] : ['frame' => get_object_vars($frame)];
    }

    /** @return array<string, mixed> */
    private function getProperty(): array
    {
        $name = $this->required('name');

        return ['handle' => $this->run(function () use ($name): array {
            // In an object of its own, a promise stays one.
            $holder = Evaluation::callOn($this->handle, '(object, name) => ({ value: object[name] })', [['value' => $name]], false);

            return self::handle($this->page->handle($this->properties($holder)['value'] ?? []));
        })];
    }

    /** @return array<string, mixed> */
    private function getPropertyList(): array
    {
        return ['properties' => $this->run(function (): array {
            if ($this->handle instanceof JSHandle && $this->handle->primitive() !== null) {
                return [];
            }

            $properties = $this->properties(Evaluation::callOn($this->handle, self::PROPERTIES, [], false));

            return array_map(fn (int|string $name, array $value): array => ['name' => (string) $name, 'value' => self::handle($this->page->handle($value))], array_keys($properties), $properties);
        })];
    }

    /**
     * The properties of the object, which goes then.
     *
     * @param  array<array-key, mixed>  $holder  its `RemoteObject`
     * @return array<array-key, array<array-key, mixed>> the `RemoteObject` of each value by its name
     */
    private function properties(array $holder): array
    {
        $object = is_string($holder['objectId'] ?? null) ? $holder['objectId'] : '';
        $properties = $this->page->frame()->properties($object);
        $this->page->frame()->release($object);

        return $properties;
    }

    /** @return array<string, mixed> */
    private function screenshot(Element $element): array
    {
        $options = array_diff_key($this->params, ['timeout' => true]);
        ScreenshotOptions::from($options);

        return ['binary' => $this->run(static fn (): string => $element->screenshot($options))];
    }

    /** @return array<string, mixed> */
    private function selectText(Element $element): array
    {
        $options = ['force' => $this->boolean('force')];

        return $this->done(static fn () => $element->selectText($options));
    }

    /** @return array<string, mixed> */
    private function waitForElementState(Element $element): array
    {
        $state = Validator::required($this->params, 'state', '', 'one of (visible|hidden|stable|enabled|disabled|editable)', static fn (mixed $value, string $path): string => Validator::enum($value, $path, ['visible', 'hidden', 'stable', 'enabled', 'disabled', 'editable']));

        return $this->done(static fn () => $element->waitForElementState($state));
    }
}
