<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp;

use InvalidArgumentException;

/**
 * The bounds that keep the memory of a test process small, whatever a page sends. Not part of
 * `pest()->browser()`, which has no setting that pest-plugin-browser lacks; set them in
 * `tests/Pest.php`.
 */
final class Limits
{
    private const int MIN_MESSAGE = 1 << 20;

    private static int $message = 16 << 20;

    private static int $requestBody = 8 << 20;

    /**
     * Bytes of one message of the browser, at least 1 MB. A larger one is dropped as it arrives:
     * an event is lost, a call fails and names this limit. A screenshot of a long page is the
     * largest answer.
     */
    public static function setMessage(int $bytes): void
    {
        if ($bytes < self::MIN_MESSAGE) {
            throw new InvalidArgumentException(sprintf('The message limit %d is below the minimum of %d bytes.', $bytes, self::MIN_MESSAGE));
        }

        self::$message = $bytes;
    }

    public static function message(): int
    {
        return self::$message;
    }

    /**
     * Bytes of the body of a request of the page to the app; a larger one gets 413, and 0 sets no
     * limit, as `maxBody` of sorge-it/http-server. Laravel holds a body about four times while it
     * reads it.
     */
    public static function setRequestBody(int $bytes): void
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException(sprintf('The request body limit %d is negative.', $bytes));
        }

        self::$requestBody = $bytes;
    }

    public static function requestBody(): int
    {
        return self::$requestBody;
    }
}
