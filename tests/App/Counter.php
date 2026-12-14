<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Tests\App;

use Livewire\Component;
use RuntimeException;

/**
 * A Livewire component of the tests of `Livewire::test()`. `slow()` answers after 300 ms, and
 * `break()` fails.
 */
final class Counter extends Component
{
    public int $count = 0;

    public string $label = 'Counter';

    public function increment(): void
    {
        $this->count++;
    }

    public function slow(): void
    {
        usleep(300_000);
        $this->count++;
    }

    public function break(): never
    {
        throw new RuntimeException('The component broke.');
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <h1>{{ $label }}</h1>
                <button wire:click="increment">Increment</button>
                <button wire:click="slow">Slowly</button>
                <button wire:click="break">Break</button>
                <span>Count: {{ $count }}</span>
            </div>
            BLADE;
    }
}
