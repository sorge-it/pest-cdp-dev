<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * What a call of the test set up in the pages, until `dispose()`, as `Disposable` of the protocol.
 *
 * @internal
 */
final class Binding implements ProtocolObject
{
    private static int $last = 0;

    private readonly string $guid;

    private bool $disposed = false;

    /** @param  Closure(): void  $remove */
    public function __construct(private readonly Closure $remove)
    {
        $this->guid = 'disposable@binding-'.++self::$last;
    }

    public function guid(): string
    {
        return $this->guid;
    }

    public function type(): string
    {
        return 'Disposable';
    }

    public function call(string $method, array $params, Closure $reference): ?array
    {
        if ($method !== 'dispose') {
            return null;
        }

        if (! $this->disposed) {
            $this->disposed = true;
            ($this->remove)();
        }

        return [];
    }
}
