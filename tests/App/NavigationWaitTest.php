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

it('finds the row of a form post that asks for httpCredentials with assertDatabaseHas() right after click()', function (): void {
    notesForm();
    // The post asks for credentials, which Chrome sends only after the answer 401.
    Route::post('/secret', static function (Request $request): mixed {
        if ($request->header('Authorization') !== 'Basic '.base64_encode('ada:secret')) {
            return response('', 401, ['WWW-Authenticate' => 'Basic realm="notes"']);
        }

        DB::table('notes')->insert(['name' => $request->string('name')->value()]);

        return '<!DOCTYPE html><title>Saved</title><p>Saved</p>';
    });
    Route::get('/secret', static fn (): string => '<!DOCTYPE html><title>Notes</title><form method="post" action="/secret"><input name="name" value="Ada"><button type="submit">Save</button></form>');

    visit('/secret', ['httpCredentials' => [['username' => 'ada', 'password' => 'secret']]])->click('Save');

    $this->assertDatabaseHas('notes', ['name' => 'Ada']);
});

it('finds the row of a form that Enter submits with assertDatabaseHas() right after keys()', function (): void {
    notesForm();

    visit('/notes')->keys('[name="name"]', 'Enter');

    $this->assertDatabaseHas('notes', ['name' => 'Ada']);
});

it('ends the interceptor of a trial click with noWaitAfter, so Enter after it submits the form', function (): void {
    notesForm();
    // Without `contentScript`, the engine and so the interceptor run where the page runs.
    $engines = ['selectorEngines' => [['name' => 'tag', 'source' => '({ queryAll: (root, name) => [...root.querySelectorAll(name)] })']]];

    visit('/notes')->click('Save', ['trial' => true, 'noWaitAfter' => true])->keys('[name="name"]', 'Enter');
    visit('/notes', $engines)->click('tag=button', ['trial' => true, 'noWaitAfter' => true])->keys('[name="name"]', 'Enter');

    expect(DB::table('notes')->count())->toBe(2);
});
