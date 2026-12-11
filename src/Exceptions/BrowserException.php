<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;

/**
 * The browser did not start, or answered a call with an error.
 *
 * @internal
 */
final class BrowserException extends RuntimeException {}
