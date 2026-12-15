<?php

declare(strict_types=1);

it('opens juice from the list', fn () => opens('juice', 'Juice'));

it('adds juice to the cart', fn (int $count) => fills('juice', $count))->with(range(1, 5));

it('checks out juice', fn (string $shipping, string $payment) => checksOut('juice', 'Juice', $shipping, $payment))->with(ORDERS);
