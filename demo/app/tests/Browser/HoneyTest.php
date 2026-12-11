<?php

declare(strict_types=1);

it('opens honey from the list', fn () => opens('honey', 'Honey'));

it('adds honey to the cart', fn (int $count) => fills('honey', $count))->with(range(1, 9));
