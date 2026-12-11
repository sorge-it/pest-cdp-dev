<?php

declare(strict_types=1);

it('opens water from the list', fn () => opens('water', 'Water'));

it('adds water to the cart', fn (int $count) => fills('water', $count))->with(range(1, 9));
