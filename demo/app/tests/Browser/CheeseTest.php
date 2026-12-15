<?php

declare(strict_types=1);

it('opens cheese from the list', fn () => opens('cheese', 'Cheese'));

it('adds cheese to the cart', fn (int $count) => fills('cheese', $count))->with(range(1, 5));

it('checks out cheese', fn (string $shipping, string $payment) => checksOut('cheese', 'Cheese', $shipping, $payment))->with(ORDERS);
