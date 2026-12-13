<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

it('asserts the path of a named route with its parameters', function (): void {
    Route::name('users.show')->get('/users/{user}', static fn (string $user): string => '<!DOCTYPE html><title>User '.e($user).'</title>');
    Route::name('home')->get('/home', static fn (): string => '<!DOCTYPE html><title>Home</title>');

    $page = visit('/users/7');

    // The path of the route, without the host and the scheme that the app forces.
    $page->assertRoute('users.show', ['user' => 7])
        ->assertTitle('User 7');

    Playwright::setTimeout(500);

    expect(withoutPicture(failure(fn (): mixed => $page->assertRoute('home'))))
        ->toBe(failure(fn (): mixed => expect('/users/7')->toMatch('/^\/home$/u', 'Actual path [/users/7] does not equal expected path [/home].')))
        ->and(withoutPicture(failure(fn (): mixed => $page->assertRoute('users.show', ['user' => 8]))))
        ->toBe(failure(fn (): mixed => expect('/users/7')->toMatch('/^\/users\/8$/u', 'Actual path [/users/7] does not equal expected path [/users/8].')));

    // A route that the app does not have ends the call at once with the error of Laravel, as in
    // 5.3.0: well before the timeout that a repetition would take.
    Playwright::setTimeout(2_000);
    $start = hrtime(true);

    expect(fn (): mixed => $page->assertRoute('missing'))->toThrow(RouteNotFoundException::class, 'Route [missing] not defined.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(1_000);
});
