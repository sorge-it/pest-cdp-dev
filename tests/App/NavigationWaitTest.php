<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * A form whose post writes its name as a row of `notes`, and the page after the post.
 */
function notesForm(): void
{
    Schema::create('notes', static function (Blueprint $table): void {
        $table->string('name');
    });
    Route::get('/notes', static fn (): string => '<!DOCTYPE html><title>Notes</title><form method="post" action="/notes"><input name="name" value="Ada"><button type="submit">Save</button></form>');
    Route::post('/notes', static function (Request $request): string {
        DB::table('notes')->insert(['name' => $request->string('name')->value()]);

        return '<!DOCTYPE html><title>Saved</title><p>Saved</p>';
    });
}

it('finds the row of a form post with assertDatabaseHas() right after click() on its submit button', function (): void {
    notesForm();

    visit('/notes')->click('Save');

    $this->assertDatabaseHas('notes', ['name' => 'Ada']);
});

it('returns from click() with noWaitAfter before the post reaches the app, which gets it at the next call', function (): void {
    notesForm();

    $page = visit('/notes')->click('Save', ['noWaitAfter' => true]);
    $before = DB::table('notes')->count();
    $page->assertSee('Saved');

    expect($before)->toBe(0);
    $this->assertDatabaseHas('notes', ['name' => 'Ada']);
});

it('finds the row of a form that Enter submits with assertDatabaseHas() right after keys()', function (): void {
    notesForm();

    visit('/notes')->keys('[name="name"]', 'Enter');

    $this->assertDatabaseHas('notes', ['name' => 'Ada']);
});
