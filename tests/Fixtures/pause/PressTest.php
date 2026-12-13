<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase;

uses(TestCase::class);

// Run by tests/Page/PointerTest.php: the app of this process answers the page only while a call
// of the package waits.
it('presses a button and waits while the app answers', function (): void {
    $answered = null;
    Route::get('/press', static fn (): string => '<button onclick="fetch(\'/answer\').then((response) => response.text()).then((text) => { document.body.dataset.answer = text; })">Ask</button>');
    Route::get('/answer', static function () use (&$answered): string {
        $answered = hrtime(true);

        return 'answered';
    });

    $page = visit('/press')->assertSee('Ask');
    $start = hrtime(true);
    $page->pressAndWaitFor('Ask', 1);
    $end = hrtime(true);

    expect($answered)->toBeGreaterThan($start)->toBeLessThan($end)
        ->and(($end - $start) / 1e6)->toBeGreaterThanOrEqual(1_000)
        ->and($page->script('document.body.dataset.answer'))->toBe('answered');
});
