<?php

declare(strict_types=1);

it('opens bread from the list', fn () => opens('bread', 'Bread'));

it('adds bread to the cart', fn (int $count) => fills('bread', $count))->with(range(1, 5));

it('checks out bread', fn (string $shipping, string $payment) => checksOut('bread', 'Bread', $shipping, $payment))->with(ORDERS);
