<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use OutOfBoundsException;
use PHPUnit\Framework\ExpectationFailedException;
use Traversable;

/**
 * The pages of `visit()` with a list of URLs, as in pest-plugin-browser: under the keys of the
 * list, each in a context of its own. A call goes to each page in the order of the list; a
 * setting such as `withHost()` holds for each page.
 *
 * @mixin PendingAwaitablePage
 *
 * @implements ArrayAccess<array-key, PendingAwaitablePage|On>
 * @implements IteratorAggregate<array-key, PendingAwaitablePage|On>
 */
final class ArrayablePendingAwaitablePage implements ArrayAccess, Countable, IteratorAggregate
{
    /**
     * @param  array<array-key, PendingAwaitablePage|On>  $pages
     */
    public function __construct(private array $pages) {}

    /**
     * Calls the method on each page. A call that gives no page, such as `url()`, fails after the
     * first page, as in 5.3.0: take the pages apart to read one.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): self
    {
        foreach ($this->pages as $key => $page) {
            $result = $page->{$name}(...$arguments);

            if (! $result instanceof PendingAwaitablePage && ! $result instanceof AwaitableWebpage && ! $result instanceof Webpage && ! $result instanceof On) {
                throw new ExpectationFailedException('Attempted to fetch page information in multiple pages. Array destructuring is required to access the page information. Example: [$page1, $page2] = visit(...);');
            }

            // A setting gives a new pending page, which takes the place of the one before.
            if ($result instanceof PendingAwaitablePage || $result instanceof On) {
                $this->pages[$key] = $result;
            }
        }

        return $this;
    }

    /**
     * @return Traversable<array-key, PendingAwaitablePage|On>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->pages);
    }

    /**
     * @param  array-key  $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->pages[$offset]);
    }

    /**
     * @param  array-key  $offset
     */
    public function offsetGet(mixed $offset): PendingAwaitablePage|On
    {
        return $this->pages[$offset] ?? throw new OutOfBoundsException(sprintf('Offset %s does not exist.', $offset));
    }

    /**
     * @param  array-key|null  $offset
     * @param  PendingAwaitablePage|On  $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->pages[] = $value;
        } else {
            $this->pages[$offset] = $value;
        }
    }

    /**
     * @param  array-key  $offset
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->pages[$offset]);
    }

    public function count(): int
    {
        return count($this->pages);
    }
}
