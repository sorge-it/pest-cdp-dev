<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Support\JavaScriptSerializer;

/**
 * The functions of the page that the test answers, of a context and of its pages, as `PageBinding`
 * of Playwright 1.65.1.
 *
 * @internal
 */
final class Bindings
{
    public const string BINDING_NAME = '__playwright__binding__';

    /** The function of `bindings.js` with what it needs, read once for the process. */
    private static ?string $source = null;

    /**
     * Those that are exposed, by the guid of the context or of the page, then by their name.
     *
     * @var array<string, array<string, Binding>>
     */
    private array $bindings = [];

    public function __construct(private readonly Context $context) {}

    /** The expression of the page that gives the functions of `bindings.js`. */
    public static function controller(): string
    {
        return self::$source ??= sprintf('(%s)(%s, %s)', rtrim((string) file_get_contents(__DIR__.'/bindings.js')), JavaScriptSerializer::SERIALIZE, JavaScriptSerializer::REVIVE);
    }

    public function has(Page|Context $owner, string $name): bool
    {
        return isset($this->bindings[$owner->guid()][$name]);
    }

    /** @param  bool  $noGlobal  for a function that only an argument of a script names */
    public function expose(Page|Context $owner, string $name, bool $noGlobal): Binding
    {
        $where = match (true) {
            $this->has($owner, $name) || ($owner instanceof Context && $owner->hasBinding($name)) => '',
            $owner instanceof Page && ($this->has($this->context, $name) || $this->context->hasBinding($name)) => ' in the browser context',
            $owner instanceof Context && array_any($this->bindings, static fn (array $bindings): bool => isset($bindings[$name])) => ' in one of the pages',
            default => null,
        };

        if ($where !== null) {
            throw new BrowserException(sprintf('Function "%s" has been already registered%s', $name, $where));
        }

        $this->context->addBinding(self::BINDING_NAME);
        $page = $owner instanceof Page ? $owner : null;
        $code = json_encode($name, JSON_THROW_ON_ERROR);
        $source = sprintf('%s.addBinding(%s, %s);', self::controller(), $code, $noGlobal ? 'true' : 'false');
        $script = $owner instanceof Page ? $owner->addInitScript($source) : $owner->addPageScript($source);
        $binding = new Binding(function () use ($owner, $name, $script, $page, $code): void {
            unset($this->bindings[$owner->guid()][$name]);
            $script->dispose();
            $this->context->evaluateInFrames(sprintf('%s.removeBinding(%s)', self::controller(), $code), false, $page);
        });
        // First, so a call of the page during the next one finds it.
        $this->bindings[$owner->guid()][$name] = $binding;
        $this->context->evaluateInFrames($source, false, $page);

        return $binding;
    }

    /** The page has closed: its names are free for the context. */
    public function forget(Page $page): void
    {
        unset($this->bindings[$page->guid()]);
    }

    /**
     * A page has called one of them: the test gets it, as `PageBinding.dispatch()`.
     *
     * @param  array<array-key, mixed>  $params  of `Runtime.bindingCalled`, with the `frameId` of `FrameManager`
     */
    public function answer(Page $page, array $params): void
    {
        $call = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);
        $frame = Call::string($params, 'frameId');
        $session = $page->frames()->session($frame);

        // Page code can call the binding of CDP too.
        if (! is_array($call) || ! $session instanceof Session) {
            return;
        }

        $name = Call::string($call, 'name');
        $deliver = static function (array $value, bool $isError, array $handles) use ($session, $params, $call, $name): void {
            $connection = $session->getConnection();
            assert($connection instanceof Connection);
            $connection->sendWithoutAnswer($session, new Message('Runtime.callFunctionOn', [
                'functionDeclaration' => sprintf('(...values) => %s.deliver(...values)', self::controller()),
                'arguments' => [['value' => ['name' => $name, 'seq' => $call['seq'] ?? null, 'value' => $value, 'isError' => $isError]], ...$handles],
                'executionContextId' => $params['executionContextId'] ?? null,
            ]));
        };
        $owner = array_find([$page, $this->context], fn (Page|Context $owner): bool => $this->has($owner, $name));

        if ($owner === null) {
            $deliver(['e' => ['n' => 'Error', 'm' => sprintf('Function "%s" is not exposed', $name), 's' => '']], true, []);

            return;
        }

        $arguments = is_array($call['args'] ?? null) ? array_values($call['args']) : [];
        $binding = new BindingCall($page, $frame, $deliver, $this->context->events()->drop(...));
        $this->context->events()->add($binding, $page->guid(), [
            'frame' => ['guid' => 'frame@'.$frame],
            'name' => $name,
            'args' => array_map(static fn (mixed $argument): array => SerializedValue::fromPage(Script::decode($argument, $page->url())), $arguments),
        ]);
        Events::emit($owner->guid(), 'bindingCall', ['binding' => ['guid' => $binding->guid()]]);
    }
}
