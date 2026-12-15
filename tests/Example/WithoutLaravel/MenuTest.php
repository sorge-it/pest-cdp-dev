<?php

declare(strict_types=1);

it('shows the menu once it has faded in', function (): void {
    visit((getenv('APP_URL') ?: 'http://127.0.0.1:8000').'/menu.html')
        ->click('Menu')
        ->assertScript("getComputedStyle(document.querySelector('#menu')).opacity", '1');
});
