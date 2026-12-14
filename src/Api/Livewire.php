<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire as LivewireFacade;

/**
 * A Livewire component in the browser, as in pest-plugin-browser: `Livewire::visit()` of
 * livewire/livewire 4.x calls `test()` when this class exists.
 */
final readonly class Livewire
{
    /**
     * Opens the component with these parameters on a page of its own, with the styles and the
     * scripts of Livewire. An instance stands for its class.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function test(Component|string $name, array $parameters = []): TestableLivewire
    {
        if ($name instanceof Component) {
            $name = $name::class;
        }

        // Livewire cannot find an anonymous class by its name, which has a NUL byte in it.
        if (str_contains($name, "\0") && is_subclass_of($name, Component::class)) {
            $alias = 'pest-browser-'.hash('sha256', $name);
            LivewireFacade::component($alias, $name);
            $name = $alias;
        }

        $testable = Testable::create($name, $parameters);

        /** @var Component $component */
        $component = $testable->instance();
        $componentId = $component->id();
        assert(is_string($componentId));

        $path = '/pest/livewire-visit/'.$componentId;

        // The HTML of the component goes into the page as it is. pest-plugin-browser puts it into
        // the template, and Blade runs a `{{ }}` or an `@` directive of its text a second time.
        Route::get($path, static fn (): string => Blade::render(<<<'BLADE'
            <html>
                <head>
                    @livewireStyles
                </head>
                <body>
                    @livewireScripts

                    {!! $html !!}
                </body>
                </html>
            BLADE, ['html' => $testable->html()]))->middleware('web');

        return new TestableLivewire(visit($path), $componentId);
    }
}
