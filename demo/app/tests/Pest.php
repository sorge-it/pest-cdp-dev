<?php

declare(strict_types=1);

// The steps of the shop tests, for both stacks: run.php starts the shop on this address. Each
// product has its own test file, because `--parallel` hands each process whole files.

const SHOP = 'http://127.0.0.1:8123';

// The shipping and the payment of each order that `checksOut()` places.
const ORDERS = [['standard', 'card'], ['standard', 'invoice'], ['express', 'card'], ['express', 'invoice']];

function opens(string $slug, string $name): void
{
    visit(SHOP.'/')
        ->assertSee('Products')
        ->click($name)
        ->assertPathIs('/product/'.$slug)
        ->assertSee($name)
        ->back()
        ->assertUrlIs(SHOP)
        ->assertTitle('Products')
        ->forward()
        ->assertUrlIs(SHOP.'/product/'.$slug)
        ->assertTitle($name);
}

function fills(string $slug, int $count): void
{
    $page = visit(SHOP.'/product/'.$slug)->assertSee('0 in cart');

    for ($added = 1; $added <= $count; $added++) {
        $page->click('Add to cart')->assertSee($added.' in cart')->assertValue('count', $added);
    }

    $page->assertNoJavaScriptErrors();
}

function checksOut(string $slug, string $name, string $shipping, string $payment): void
{
    visit(SHOP.'/checkout')
        ->withCookie('cart', $slug)
        ->assertSee('Your cart: '.$name)
        ->type('name', 'Ada')
        ->append('name', ' Lovelace')
        ->assertValue('name', 'Ada Lovelace')
        ->keys('quantity', ['ArrowUp', 'ArrowUp'])
        ->assertValue('quantity', 3)
        ->select('shipping', $shipping)
        ->assertSelected('shipping', $shipping)
        ->radio('payment', $payment)
        ->assertRadioSelected('payment', $payment)
        ->clear('notes')
        ->assertValue('notes', '')
        ->append('notes', 'Leave at the door')
        ->check('terms')
        ->assertChecked('terms')
        ->hover('#pay')
        ->assertSee('No fees for any payment')
        ->submit()
        ->assertPathIs('/order')
        ->assertSee('Thank you, Ada Lovelace')
        ->assertSee('3 × '.$name.', '.$shipping.' shipping, paid by '.$payment)
        ->assertSee('Notes: Leave at the door')
        ->assertNoJavaScriptErrors();
}
