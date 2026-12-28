<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A call of an exposed function that waits for its value, as `BindingCallDispatcher` of Playwright
 * 1.65.1.
 *
 * @internal
 */
final class BindingCall implements ProtocolObject
{
    private static int $last = 0;

    private readonly string $guid;

    /**
     * @param  string  $frame  the id of the frame that called
     * @param  Closure(array<string, mixed>, bool, list<array<string, mixed>>): void  $deliver  the `SerializedValue`, whether it is an error, and the handles in it
     * @param  Closure(self): void  $drop
     */
    public function __construct(private readonly Page $page, private readonly string $frame, private readonly Closure $deliver, private readonly Closure $drop)
    {
        $this->guid = 'binding-call@'.++self::$last;
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'BindingCall';
    }

    /** As Playwright, neither is an action of the trace. */
    public function call(string $method, array $params, Closure $reference): ?array
    {
        [$value, $handles] = match ($method) {
            'resolve' => Validator::required($params, 'result', '', 'object', static fn (mixed $result, string $path): array => SerializedValue::argument($result, $path, $reference)),
            'reject' => [Validator::required($params, 'error', '', 'object', $this->error(...)), []],
            default => [null, []],
        };

        if ($value === null) {
            return null;
        }

        $frame = $this->page->frames()->frame($this->frame);

        // The frame has gone, and its promise with it.
        if ($frame instanceof Frame) {
            ($this->deliver)($value, $method === 'reject', array_map(static fn (Handle $handle): array => $handle->argument($frame, false), $handles));
        }

        ($this->drop)($this);

        return [];
    }

    /**
     * The `SerializedError` as a `SerializedValue`, as `parseError()`.
     *
     * @return array<string, mixed>
     */
    private function error(mixed $value, string $path): array
    {
        $object = Validator::object($value, $path);
        $error = Validator::optional($object, 'error', $path, static function (mixed $error, string $at): array {
            $error = Validator::object($error, $at);

            return ['e' => [
                'm' => Validator::required($error, 'message', $at, 'string', Validator::string(...)),
                'n' => Validator::required($error, 'name', $at, 'string', Validator::string(...)),
                's' => Validator::optional($error, 'stack', $at, Validator::string(...)) ?? '',
            ]];
        });

        return $error ?? Validator::optional($object, 'value', $path, SerializedValue::check(...)) ?? throw new BrowserException('Serialized error must have either an error or a value');
    }
}
