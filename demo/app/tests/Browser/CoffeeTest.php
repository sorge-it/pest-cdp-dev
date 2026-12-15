<?php

declare(strict_types=1);

it('opens coffee from the list', fn () => opens('coffee', 'Coffee'));

it('adds coffee to the cart', fn (int $count) => fills('coffee', $count))->with(range(1, 5));

it('checks out coffee', fn (string $shipping, string $payment) => checksOut('coffee', 'Coffee', $shipping, $payment))->with(ORDERS);
