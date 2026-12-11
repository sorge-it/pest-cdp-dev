<?php

declare(strict_types=1);

it('opens juice from the list', fn () => opens('juice', 'Juice'));

it('adds juice to the cart', fn (int $count) => fills('juice', $count))->with(range(1, 9));
