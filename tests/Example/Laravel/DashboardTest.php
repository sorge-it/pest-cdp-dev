<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('greets the user of the test on the dashboard', function (): void {
    $user = User::factory()->createOne(['name' => 'Ada Lovelace']);

    $this->actingAs($user);

    visit('/dashboard')
        ->assertSee('Hello, Ada Lovelace')
        ->assertNoJavaScriptErrors();
});
