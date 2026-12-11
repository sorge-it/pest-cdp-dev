<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;

/**
 * The page is closed or crashed, or the browser ended: no later attempt can succeed, so a call
 * fails at once instead of at the timeout.
 *
 * @internal
 */
final class GoneException extends RuntimeException {}
