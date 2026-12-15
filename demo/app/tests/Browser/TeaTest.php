<?php

declare(strict_types=1);

it('opens tea from the list', fn () => opens('tea', 'Tea'));

it('adds tea to the cart', fn (int $count) => fills('tea', $count))->with(range(1, 5));

it('checks out tea', fn (string $shipping, string $payment) => checksOut('tea', 'Tea', $shipping, $payment))->with(ORDERS);
