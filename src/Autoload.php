<?php

declare(strict_types=1);

use Pest\Plugin;
use SorgeIt\PestPluginBrowserCdp\Browsable;
use SorgeIt\PestPluginBrowserCdp\Support\Aliases;

// Setting the names loads each class they name. Pest Mutate puts a mutated file in place only in
// the boot of its own plugin, so for a file of this package the names wait for the boot of the
// plugin of this package.
$mutated = getenv('PEST_MUTATION_TESTING');

if ($mutated === false || ! str_starts_with($mutated, __DIR__.DIRECTORY_SEPARATOR)) {
    Aliases::register();
}

Plugin::uses(Browsable::class);
