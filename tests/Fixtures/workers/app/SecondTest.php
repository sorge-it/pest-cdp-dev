<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase;

uses(TestCase::class);

// Run by tests/Resilience/WorkersTest.php under `--parallel`: four workers start their app server
// at once.
it('serves its app in the second worker', function (): void {
    Route::get('/worker', static fn (): string => '<p>Second worker</p>');

    visit('/worker')->assertSee('Second worker');
});
