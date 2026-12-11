<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard', static function (): string {
    $user = Auth::user();
    assert($user instanceof User);

    return '<h1>Hello, '.e($user->name).'</h1>';
})->middleware('auth');
