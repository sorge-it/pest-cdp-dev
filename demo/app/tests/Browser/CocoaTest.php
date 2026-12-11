<?php

declare(strict_types=1);

it('opens cocoa from the list', fn () => opens('cocoa', 'Cocoa'));

it('adds cocoa to the cart', fn (int $count) => fills('cocoa', $count))->with(range(1, 9));
