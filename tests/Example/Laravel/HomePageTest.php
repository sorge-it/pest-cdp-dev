<?php

declare(strict_types=1);

it('shows the home page', function (): void {
    visit('/')->assertSee('Documentation')->assertNoJavaScriptErrors();
});
