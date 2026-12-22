<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;

/**
 * `Browser::newContext()` after the end of its browser, as in pest-plugin-browser.
 *
 * @internal
 */
final class BrowserAlreadyClosedException extends RuntimeException {}
