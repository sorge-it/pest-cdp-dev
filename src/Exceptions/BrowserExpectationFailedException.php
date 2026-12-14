<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use Closure;
use Exception;
use PHPUnit\Framework\ExpectationFailedException;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use Throwable;

/**
 * The message of a failed expectation on a page, as pest-plugin-browser writes it: the failure, a
 * picture of the page, its console logs, its JavaScript errors and the last error of the app.
 *
 * @internal
 */
final class BrowserExpectationFailedException
{
    public static function from(Page $page, ExpectationFailedException $e): ExpectationFailedException
    {
        $message = $e->getMessage();

        // A page that is gone or busy gives nothing, and each call would wait the timeout again.
        // With `--debug`, the page stays open for a look, so no picture is saved, as in 5.3.0.
        if (! self::caused($e, GoneException::class) && ! TimeoutException::isUnanswered($e)) {
            $message .= self::read([
                static fn (): string => Playwright::shouldDebugAssertions() ? '' : sprintf(' A screenshot of the page has been saved to [Tests/Browser/Screenshots/%s].', $page->screenshot()),
                static fn (): string => self::list('The following console logs were found:', $page->consoleLogs()),
                static fn (): string => self::list('The following JavaScript errors were found:', $page->javaScriptErrors()),
            ]);
        }

        $throwable = ServerManager::instance()->http()->lastThrowable();

        if ($throwable instanceof Throwable) {
            $message .= "\n\nThe following exception was thrown by the HTTP server:\n"
                .$throwable::class.': '.$throwable->getMessage()
                ."\n\nStack trace:\n"
                .$throwable->getTraceAsString();
        }

        // The constructor of the exception takes only an `Exception` as its cause.
        $previous = $e->getPrevious();

        return new ExpectationFailedException($message, $e->getComparisonFailure(), $previous instanceof Exception ? $previous : null);
    }

    /**
     * The parts the page gives. A part that fails is left out; after a part the page did not
     * answer in time, or one that found the page gone, the page is not asked again.
     *
     * @param  list<Closure(): string>  $parts
     */
    private static function read(array $parts): string
    {
        $text = '';

        foreach ($parts as $part) {
            try {
                $text .= $part();
            } catch (GoneException|TimeoutException) {
                break;
            } catch (BrowserException|LimitException) {
                // The next part.
            }
        }

        return $text;
    }

    /**
     * @param  list<array{message: string}>  $entries
     */
    private static function list(string $title, array $entries): string
    {
        if ($entries === []) {
            return '';
        }

        return "\n\n".$title."\n".implode("\n", array_map(static fn (array $entry): string => '- '.$entry['message'], $entries));
    }

    /**
     * @param  class-string<Throwable>  $class
     */
    private static function caused(Throwable $exception, string $class): bool
    {
        for ($cause = $exception->getPrevious(); $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof $class) {
                return true;
            }
        }

        return false;
    }
}
