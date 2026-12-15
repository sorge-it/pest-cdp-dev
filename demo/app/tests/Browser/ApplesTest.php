<?php

declare(strict_types=1);

it('opens apples from the list', fn () => opens('apples', 'Apples'));

it('adds apples to the cart', fn (int $count) => fills('apples', $count))->with(range(1, 5));

it('checks out apples', fn (string $shipping, string $payment) => checksOut('apples', 'Apples', $shipping, $payment))->with(ORDERS);
