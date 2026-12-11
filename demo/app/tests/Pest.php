<?php

declare(strict_types=1);

// The steps of the shop tests, for both stacks: run.php starts the shop on this address. Each
// product has its own test file, because `--parallel` hands each process whole files.

const SHOP = 'http://127.0.0.1:8123';

function opens(string $slug, string $name): void
{
    visit(SHOP.'/')
        ->assertSee('Products')
        ->click($name)
        ->assertPathIs('/product/'.$slug)
        ->assertSee($name);
}

function fills(string $slug, int $count): void
{
    $page = visit(SHOP.'/product/'.$slug)->assertSee('0 in cart');

    for ($added = 1; $added <= $count; $added++) {
        $page->click('Add to cart')->assertSee($added.' in cart');
    }

    $page->assertNoJavaScriptErrors();
}
