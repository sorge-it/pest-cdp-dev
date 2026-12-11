<?php

declare(strict_types=1);

it('opens coffee from the list', fn () => opens('coffee', 'Coffee'));

it('adds coffee to the cart', fn (int $count) => fills('coffee', $count))->with(range(1, 9));
