<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The browser did not start, or answered a call with an error.
 *
 * @internal
 */
final class BrowserException extends RuntimeException
{
    /** @param  string|null  $answer  the text of the error as the browser gave it */
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, public readonly ?string $answer = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
