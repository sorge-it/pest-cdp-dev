<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;

/**
 * An object that a message of `Client::execute()` gives to the test, such as a dialog.
 *
 * @internal
 */
interface ProtocolObject
{
    /** The id in the protocol, by which `Client::execute()` finds the object. */
    public function guid(): string;

    /** The name of the class in the protocol. */
    public function type(): string;

    /**
     * Runs the method of the class.
     *
     * @param  array<string, mixed>  $params
     * @param  Closure(mixed, string, string): object  $reference  the object that a value names, by the path of the value and the type
     * @return array<string, mixed>|null the result of the protocol; null for a method that the package does not have
     */
    public function call(string $method, array $params, Closure $reference): ?array;
}
