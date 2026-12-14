<?php

declare(strict_types=1);

// Run by tests/Page/TraceTest.php and tests/DropIn/OptionsTest.php with a trace: the first test
// passes, the second fails after an action, a message of the console and an error of the page.
it('passes with a trace', function (): void {
    visit(site().'/index.html')->assertSee('Hello');
});

it('fails with a trace', function (): void {
    pest()->browser()->timeout(2_000);
    $page = visit(site().'/form.html')->fill('#name', 'Ada');
    $page->script("console.log('traced', 42, {a: 1}, undefined); setTimeout(() => { throw new Error('Thrown in the page'); })");
    $page->click('#missing');
});
