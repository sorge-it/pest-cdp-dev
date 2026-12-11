<?php

declare(strict_types=1);

it('shows more products after a click on Load more', function (): void {
    visit((getenv('APP_URL') ?: 'http://127.0.0.1:8000').'/products.html')
        ->assertSee('Product 3')
        ->assertDontSee('Product 4')
        ->click('Load more')
        ->assertSee('Product 6')
        ->assertNoJavaScriptErrors();
});
