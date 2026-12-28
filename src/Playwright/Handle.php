<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * A value that stays in a page: a `JSHandle` or an `ElementHandle` of the protocol of Playwright.
 *
 * @internal
 */
interface Handle
{
    /** The id in the protocol, by which `Client::execute()` finds the handle from now on. */
    public function guid(): string;

    /** The text of the value, as `JSHandle.toString()` of Playwright. */
    public function preview(): string;

    /** The page with the frame of the value. */
    public function page(): Page;

    /**
     * The value for a call in a world of the frame.
     *
     * @param  bool  $isolated  false for the world where the page runs
     * @return array<string, mixed> a `CallArgument` of CDP
     */
    public function argument(Frame $frame, bool $isolated): array;

    /** Fails as Playwright once the document of the value is gone. */
    public function assertAlive(): void;

    /** Lets the browser drop the value. The guid names nothing any more. */
    public function dispose(): void;
}
