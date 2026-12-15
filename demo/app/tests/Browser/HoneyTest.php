<?php

declare(strict_types=1);

it('opens honey from the list', fn () => opens('honey', 'Honey'));

it('adds honey to the cart', fn (int $count) => fills('honey', $count))->with(range(1, 5));

it('checks out honey', fn (string $shipping, string $payment) => checksOut('honey', 'Honey', $shipping, $payment))->with(ORDERS);
