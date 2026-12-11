<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Profiles;

/**
 * The flags the browser starts with. The package sets the DevTools pipe, the user data directory
 * and the first page itself; `Chromium` refuses them in a profile.
 */
interface Profile
{
    /**
     * @return list<Flag>
     */
    public function flags(): array;
}
