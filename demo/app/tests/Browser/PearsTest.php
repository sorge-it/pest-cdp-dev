<?php

declare(strict_types=1);

it('opens pears from the list', fn () => opens('pears', 'Pears'));

it('adds pears to the cart', fn (int $count) => fills('pears', $count))->with(range(1, 9));
