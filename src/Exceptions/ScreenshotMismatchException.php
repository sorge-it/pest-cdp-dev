<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use RuntimeException;

/**
 * Two pictures differ, or do not although they should: both, and their difference, for the diff view.
 *
 * @internal
 */
final class ScreenshotMismatchException extends RuntimeException
{
    /**
     * @param  string  $expected  the PNG of the snapshot, or of the picture before
     * @param  string  $actual  the PNG of the last picture
     * @param  array{message: string, width: int, height: int, diff: string}|null  $difference  as `ImageComparator::compare()` gives it
     */
    public function __construct(
        string $message,
        public readonly string $expected,
        public readonly string $actual,
        public readonly ?array $difference,
    ) {
        parent::__construct($message);
    }
}
