<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire as LivewireFacade;
use Pest\Browser\Api\Livewire;
use PHPUnit\Framework\Assert;
use SorgeIt\PestPluginBrowserCdp\Api\TestableLivewire;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Playwright\Tracing;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Tests\App\Counter;

// As in 5.3.0, a call of `Livewire::test(` marks no browser test outside `tests/Browser`: the
// test starts the app server itself, as the mark does.
beforeEach(function (): void {
    ServerManager::instance()->http()->bootstrap();
});

it('opens a Livewire component by its name, its class or an instance, and sends each call to its page, as 5.3.0', function (): void {
    $anonymous = new class extends Component
    {
        public int $count = 0;

        public function increment(): void
        {
            $this->count++;
        }

        public function render(): string
        {
            return <<<'BLADE'
                <div>
                    <h1>Hello, World!</h1>
                    <button wire:click="increment">Increment</button>
                    <span>{{ $count }}</span>
                </div>
                BLADE;
        }
    };

    LivewireFacade::component('counter', Counter::class);

    $named = Livewire::test('counter', ['count' => 4, 'label' => 'By name']);
    $page = $named->assertSee('By name')->click('Increment');

    // A call that gives the page gives the object of `test()`; any other call gives its value.
    expect($page)->toBe($named)
        ->and($named->on())->toBe($named)
        ->and($named->inDarkMode())->toBe($named)
        ->and($named->script('typeof window.Livewire'))->toBe('object')
        ->and($named->content())->toContain('<!-- Livewire Styles -->')
        ->and($named->url())->toMatch('#/pest/livewire-visit/[A-Za-z0-9]+$#');

    $named->assertSee('Count: 5');

    Livewire::test(Counter::class)->assertSee('Counter')->assertSee('Count: 0');
    Livewire::test(new Counter, ['label' => 'By instance'])->assertSee('By instance');

    foreach ([$anonymous, $anonymous::class] as $component) {
        Livewire::test($component, ['count' => 0])
            ->assertSee('Hello, World!')
            ->click('Increment')
            ->assertSee(1)
            ->assertSet('count', 1)
            ->click('Increment')
            ->assertSee(2)
            ->assertSet('count', 2);
    }
});

it('asserts a property of the component with assertSet(), assertNotSet() and their strict forms, and names the value it found', function (): void {
    // With a trace, an assertion is one step at the line of the test, with its reads inside.
    Playwright::setShouldTrace();

    try {
        Livewire::test(Counter::class)->click('Slowly')->assertSet('count', 1);
        $paths = Tracing::stopAll(true);
    } finally {
        new ReflectionProperty(Playwright::class, 'shouldTrace')->setValue(null, false);
    }

    $events = array_map(static fn (string $line): mixed => json_decode($line, true, 512, JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", zipEntries($paths[0])['trace.trace']))));
    $before = array_values(array_filter($events, static fn (mixed $event): bool => data_get($event, 'type') === 'before'));
    $steps = array_column(array_filter($before, static fn (mixed $event): bool => data_get($event, 'method') === 'tracingGroup'), 'callId', 'title');
    $reads = array_filter($before, static fn (mixed $event): bool => str_contains(json_encode(data_get($event, 'params.expression'), JSON_THROW_ON_ERROR), 'window.Livewire.find('));

    expect(array_keys($steps))->toBe(["click('Slowly')", "assertSet('count', 1)"])
        ->and($reads)->not->toBeEmpty()
        ->and(array_values(array_unique(array_map(static fn (mixed $read): string => json_encode(data_get($read, 'parentId'), JSON_THROW_ON_ERROR), $reads))))
        ->toBe([json_encode($steps["assertSet('count', 1)"], JSON_THROW_ON_ERROR)]);

    $page = Livewire::test(Counter::class, ['count' => 1]);

    // A value that the next answer of the app brings: each assertion waits for it.
    $page->click('Slowly')->assertSet('count', 2);
    $page->click('Slowly')->assertSetStrict('count', 3);
    $page->click('Slowly')->assertNotSet('count', 3);
    $page->click('Slowly')->assertNotSetStrict('count', 4);

    // Also at a timeout of 1000 ms or less, where the calls of the page are not repeated.
    Playwright::setTimeout(1_000);
    $page->click('Slowly')->assertSet('count', 6);

    $page->assertSet('count', '6')
        ->assertSetStrict('count', 6)
        ->assertNotSet('count', 7)
        ->assertNotSetStrict('count', '6')
        ->assertSet('label', 'Counter', strict: true)
        ->assertNotSet('label', 'counter', strict: true);

    Playwright::setTimeout(500);
    $start = hrtime(true);

    expect(failure(fn (): TestableLivewire => $page->assertSet('count', 7)))
        ->toBe(failure(fn (): mixed => expect(6)->toEqual(7)))
        ->and((hrtime(true) - $start) / 1e6)->toBeGreaterThanOrEqual(500)
        ->and(failure(fn (): TestableLivewire => $page->assertSetStrict('count', '6')))
        ->toBe(failure(fn (): mixed => expect(6)->toBe('6')))
        ->and(failure(fn (): TestableLivewire => $page->assertNotSet('count', '6')))
        ->toBe(failure(fn (): mixed => expect(6)->not->toEqual('6')))
        ->and(failure(fn (): TestableLivewire => $page->assertNotSetStrict('count', 6)))
        ->toBe(failure(fn (): mixed => expect(6)->not->toBe(6)));

    // A failure counts one assertion, as in 5.3.0, and a value that differs saves no screenshot.
    $assertions = Assert::getCount();
    failure(fn (): TestableLivewire => $page->assertSet('count', 7));
    $counted = Assert::getCount() - $assertions;
    $mismatch = failureScreenshot();

    // On a page without the component, the read fails with the error of the browser once the
    // timeout has passed, with one screenshot, as each call of the page.
    Route::get('/plain', static fn (): string => '<!DOCTYPE html><title>plain</title>');
    $page->navigate('/plain');
    Playwright::setTimeout(2_000);
    $start = hrtime(true);
    $message = failure(fn (): TestableLivewire => $page->assertSet('count', 6));
    $elapsed = (hrtime(true) - $start) / 1e6;

    expect($counted)->toBe(1)
        ->and($mismatch)->toBeNull()
        ->and($message)->toContain("Cannot read properties of undefined (reading 'find')")
        ->toContain('A screenshot of the page has been saved to [Tests/Browser/Screenshots/'.Screenshot::name().'].')
        ->and($elapsed)->toBeGreaterThanOrEqual(2_000)->toBeLessThan(4_500)
        ->and(failureScreenshot())->toBe(Screenshot::name());

    // Under withoutExceptionHandling(), an error of the app during the wait ends it at once, as in
    // 5.3.0: after a read and after a read that ran out. The error itself comes, not a failure of
    // PHPUnit, which is a RuntimeException that names it.
    $this->withoutExceptionHandling();
    $thrown = static function (Closure $call): string {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable::class.': '.$throwable->getMessage();
        }

        return 'nothing';
    };
    Route::get('/broken', static fn (): never => throw new RuntimeException('The component broke.'));
    Playwright::setTimeout(5_000);
    $broken = Livewire::test(Counter::class);
    $broken->script("setTimeout(() => [...document.querySelectorAll('button')].find((button) => button.textContent === 'Break').click(), 300)");

    $start = hrtime(true);

    expect($thrown(fn (): TestableLivewire => $broken->assertSet('count', 1)))->toBe('RuntimeException: The component broke.')
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(4_000);

    // A worker makes the app fail while its page is busy, so the read runs out.
    $busy = Livewire::test(Counter::class);
    $busy->script(<<<'JS'
        window.breaker = new Worker(URL.createObjectURL(new Blob([`onmessage = () => setTimeout(() => fetch('${location.origin}/broken'), 200);`])));
        setTimeout(() => { window.breaker.postMessage(true); const end = Date.now() + 1500; while (Date.now() < end); }, 300);
        JS);
    Playwright::setTimeout(1_000);

    expect($thrown(fn (): TestableLivewire => $busy->assertSet('count', 1)))->toBe('RuntimeException: The component broke.');
});

it('ends the wait at once with the error of the app when every read of the property fails', function (): void {
    // Under withoutExceptionHandling(), the error itself comes; the page has lost the component, so
    // each read fails in the browser, and the app fails 300 ms later.
    $this->withoutExceptionHandling();
    Route::get('/broken', static fn (): never => throw new RuntimeException('The component broke.'));
    Playwright::setTimeout(5_000);
    $page = Livewire::test(Counter::class);
    $page->script("window.Livewire.find = () => undefined; setTimeout(() => fetch('/broken'), 300)");

    $start = hrtime(true);

    $previous = null;

    try {
        $page->assertSet('count', 1);
        $thrown = 'nothing';
    } catch (Throwable $throwable) {
        $thrown = $throwable::class.': '.$throwable->getMessage();
        $previous = $throwable->getPrevious();
    }

    // The error of the app comes as the app threw it, without the error of the read as its cause.
    expect($thrown)->toBe('RuntimeException: The component broke.')
        ->and($previous)->toBeNull()
        ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(4_000);
});

it('runs Livewire::visit() of livewire/livewire 4.x through Livewire::test()', function (): void {
    /** @var TestableLivewire $page the facade of Livewire does not name `visit()` */
    $page = LivewireFacade::visit(Counter::class, ['count' => 2]);

    expect($page)->toBeInstanceOf(TestableLivewire::class);

    $page->assertSee('Count: 2')
        ->click('Increment')
        ->assertSee('Count: 3')
        ->assertSet('count', 3);
});

it('puts the HTML of the component into its page as it is, where 5.3.0 runs Blade on it a second time', function (): void {
    Livewire::test(Counter::class, ['label' => '{{ 1 + 1 }} @php echo 3; @endphp'])
        ->assertSee('{{ 1 + 1 }} @php echo 3; @endphp');
});
