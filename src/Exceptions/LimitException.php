<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;

/**
 * An answer of the browser over `Limits::message()`, dropped as it arrived. Another attempt gives
 * the same answer and runs the call again, with its side effects, so a call fails at once.
 *
 * @internal
 */
final class LimitException extends RuntimeException {}
