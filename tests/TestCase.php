<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Browsable;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;

/**
 * The test case of each test outside `App`: the properties that a `beforeEach` sets, with their
 * types. The extension in tests/PHPStan tells PHPStan that `$this` in a closure of Pest is this
 * class.
 */
abstract class TestCase extends BaseTestCase
{
    // Pest adds Browsable to each test case at run time too; here PHPStan sees `visit()`.
    use Browsable;

    /** The browser that the test started itself. */
    public Chrome $chrome;

    /** A page of `$chrome`. */
    public Page $page;

    /** The page of `visit()`. */
    public PendingAwaitablePage $webpage;
}
