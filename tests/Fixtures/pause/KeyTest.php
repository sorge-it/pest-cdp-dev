<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase;

uses(TestCase::class);

// Run by tests/Page/PauseTest.php, which writes a key to STDIN a second after the first prompt,
// another one at the second prompt, and then closes STDIN.
it('waits for a key while the app answers the page', function (): void {
    $answered = null;
    Route::get('/pause', static fn (): string => '<p id="state">waiting</p><script>addEventListener("load", () => setTimeout(() => fetch("/answer").then((response) => response.text()).then((text) => { document.getElementById("state").textContent = text; }), 200));</script>');
    Route::get('/answer', static function () use (&$answered): string {
        $answered = hrtime(true);

        return 'answered';
    });

    $page = visit('/pause');
    $start = hrtime(true);
    $page->waitForKey();
    $key = hrtime(true);
    $page->wait();
    $page->assertSee('answered');

    $closed = hrtime(true);
    // STDIN is at its end: the wait goes on at once.
    $page->wait();
    $end = hrtime(true);

    expect($answered)->toBeGreaterThan($start)->toBeLessThan($key)
        ->and(($key - $start) / 1e6)->toBeGreaterThanOrEqual(900)
        ->and(($end - $closed) / 1e6)->toBeLessThan(900);
});
