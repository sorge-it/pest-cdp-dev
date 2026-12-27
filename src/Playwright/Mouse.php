<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP, the drag in each frame; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;
use SorgeIt\PestPluginBrowserCdp\Exceptions\TimeoutException;

/**
 * The mouse of a page, as in Playwright: its point and its buttons stay between calls, and each
 * event carries the modifiers of the keyboard. A move with the left button down that starts a
 * drag of HTML hands it to Chrome as drag events, as Playwright does in Chromium. Each public call
 * that sends input is one action, which waits once for slowMo, as the methods `mouse*` in
 * `protocolMetainfo.ts`.
 *
 * @internal
 */
final class Mouse
{
    /** The bit of each button in the mask of an event of CDP. */
    private const array BUTTONS = ['left' => 1, 'right' => 2, 'middle' => 4];

    /**
     * As `setupDragListeners()` of Playwright: whether a move starts a drag that the page does not
     * cancel.
     */
    private const string LISTEN = <<<'JS'
        () => {
            let started = Promise.resolve(false);
            let drag = null;
            const onDrag = (event) => { drag = event; };
            const onMove = () => {
                started = new Promise((resolve) => {
                    window.addEventListener('dragstart', onDrag, { once: true, capture: true });
                    setTimeout(() => resolve(drag ? !drag.defaultPrevented : false), 0);
                });
            };
            window.addEventListener('mousemove', onMove, { once: true, capture: true });
            window.__cdpCleanupDrag = async () => {
                const value = await started;
                window.removeEventListener('mousemove', onMove, { capture: true });
                window.removeEventListener('dragstart', onDrag, { capture: true });
                delete window.__cdpCleanupDrag;
                return value;
            };
        }
        JS;

    private const string CLEANUP = 'async () => (await window.__cdpCleanupDrag?.()) ?? false';

    private float $x = 0.0;

    private float $y = 0.0;

    private string $lastButton = 'none';

    /**
     * The buttons that are down.
     *
     * @var array<string, true>
     */
    private array $buttons = [];

    /**
     * The data of the drag that Chrome took over, or null without a drag.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $drag = null;

    /**
     * The data of `Input.dragIntercepted` while a move may start a drag.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $intercepted = null;

    public function __construct(private readonly Page $page) {}

    /**
     * Moves the mouse to the point in steps, as `mouse.move()` of Playwright. A move for a click
     * starts no drag.
     */
    public function move(float $x, float $y, int $steps = 1, bool $forClick = false): void
    {
        $this->page->action('Page', 'mouseMove', ['x' => $x, 'y' => $y, 'steps' => $steps], function () use ($x, $y, $steps, $forClick): void {
            $this->page->input('Page', 'mouseMove', ['x' => $x, 'y' => $y]);
            [$fromX, $fromY] = [$this->x, $this->y];
            [$this->x, $this->y] = [$x, $y];

            for ($step = 1; $step <= $steps; $step++) {
                $middleX = $fromX + ($x - $fromX) * ($step / $steps);
                $middleY = $fromY + ($y - $fromY) * ($step / $steps);
                $move = fn (): array => $this->page->send(...$this->moved($middleX, $middleY));

                if ($forClick) {
                    $move();
                } else {
                    $this->dragOrMove($middleX, $middleY, $move);
                }
            }
        });
    }

    /** Presses the button at the point of the mouse; during a drag it does nothing. */
    public function down(string $button = 'left', int $clickCount = 1): void
    {
        $this->page->action('Page', 'mouseDown', ['button' => $button, 'clickCount' => $clickCount], function () use ($button, $clickCount): void {
            $this->page->input('Page', 'mouseDown', ['x' => $this->x, 'y' => $this->y]);
            $call = $this->pressed($button, $clickCount);

            if ($call !== null) {
                $this->page->send(...$call);
            }
        });
    }

    /** Lets the button go at the point of the mouse; during a drag it drops. */
    public function up(string $button = 'left', int $clickCount = 1): void
    {
        $this->page->action('Page', 'mouseUp', ['button' => $button, 'clickCount' => $clickCount], function () use ($button, $clickCount): void {
            $this->page->input('Page', 'mouseUp', ['x' => $this->x, 'y' => $this->y]);
            $this->page->send(...$this->released($button, $clickCount));
        });
    }

    /**
     * Clicks at the point, as `mouse.click()` of Playwright: the move, then the press and the
     * release for each click. Without a delay the events go out together, as a press makes Chrome
     * run the move at once.
     *
     * @param  int|null  $steps  the moves to the point; null for one
     */
    public function click(float $x, float $y, string $button = 'left', int $clickCount = 1, float $delay = 0.0, ?int $steps = null): void
    {
        $this->page->action('Page', 'mouseClick', ['x' => $x, 'y' => $y, 'button' => $button, 'clickCount' => $clickCount, ...($delay > 0 ? ['delay' => $delay] : [])], function () use ($x, $y, $button, $clickCount, $delay, $steps): void {
            $this->page->input('Page', 'mouseClick', ['x' => $x, 'y' => $y]);

            if ($delay !== 0.0) {
                $this->move($x, $y, $steps ?? 1, forClick: true);

                for ($count = 1; $count <= $clickCount; $count++) {
                    $this->down($button, $count);
                    $this->page->wait(max($delay, 0.0) / 1_000);
                    $this->up($button, $count);

                    if ($count < $clickCount) {
                        $this->page->wait(max($delay, 0.0) / 1_000);
                    }
                }

                return;
            }

            $calls = [];

            if ($steps !== null && $steps > 1) {
                $this->move($x, $y, $steps, forClick: true);
            } else {
                // With fewer than one step, the point changes and no move goes out, as in Playwright.
                $calls = ($steps ?? 1) === 1 ? [$this->moved($x, $y)] : [];
                [$this->x, $this->y] = [$x, $y];
            }

            for ($count = 1; $count <= $clickCount; $count++) {
                $calls[] = $this->pressed($button, $count);
                $calls[] = $this->released($button, $count);
            }

            $calls = array_values(array_filter($calls));

            if ($calls !== []) {
                $this->page->sendAll($calls);
            }
        });
    }

    /** Turns the wheel at the point of the mouse by the pixels, as `mouse.wheel()` of Playwright. */
    public function wheel(float $deltaX, float $deltaY): void
    {
        $this->page->action('Page', 'mouseWheel', ['deltaX' => $deltaX, 'deltaY' => $deltaY], function () use ($deltaX, $deltaY): void {
            $this->page->input('Page', 'mouseWheel');
            $this->page->send('Input.dispatchMouseEvent', [
                'type' => 'mouseWheel',
                'x' => $this->x,
                'y' => $this->y,
                'modifiers' => $this->page->keyboard()->mask(),
                'deltaX' => $deltaX,
                'deltaY' => $deltaY,
            ]);
        });
    }

    /**
     * Ends the drag of HTML, as `cancelDrag()` of Playwright.
     *
     * @return bool whether there was a drag
     */
    public function cancelDrag(): bool
    {
        if ($this->drag === null) {
            return false;
        }

        $this->page->send('Input.dispatchDragEvent', ['type' => 'dragCancel', 'x' => $this->x, 'y' => $this->y, 'data' => ['items' => [], 'dragOperationsMask' => 0xFFFF]]);
        $this->drag = null;

        return true;
    }

    /**
     * Takes the data of `Input.dragIntercepted`, while a move may start a drag.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function intercepted(array $data): void
    {
        $this->intercepted = $data;
    }

    /** @return array{string, array<string, mixed>} */
    private function moved(float $x, float $y): array
    {
        return ['Input.dispatchMouseEvent', [
            'type' => 'mouseMoved',
            'button' => $this->lastButton,
            'buttons' => $this->buttonMask(),
            'x' => $x,
            'y' => $y,
            'modifiers' => $this->page->keyboard()->mask(),
            'force' => $this->buttons === [] ? 0 : 0.5,
        ]];
    }

    /** @return array{string, array<string, mixed>}|null */
    private function pressed(string $button, int $clickCount): ?array
    {
        $this->lastButton = $button;
        $this->buttons[$button] = true;

        if ($this->drag !== null) {
            return null;
        }

        return ['Input.dispatchMouseEvent', [
            'type' => 'mousePressed',
            'button' => $button,
            'buttons' => $this->buttonMask(),
            'x' => $this->x,
            'y' => $this->y,
            'modifiers' => $this->page->keyboard()->mask(),
            'clickCount' => $clickCount,
            'force' => 0.5,
        ]];
    }

    /** @return array{string, array<string, mixed>} */
    private function released(string $button, int $clickCount): array
    {
        $this->lastButton = 'none';
        unset($this->buttons[$button]);

        if ($this->drag !== null) {
            $data = $this->drag;
            $this->drag = null;

            return ['Input.dispatchDragEvent', ['type' => 'drop', 'x' => $this->x, 'y' => $this->y, 'data' => $data, 'modifiers' => $this->page->keyboard()->mask()]];
        }

        return ['Input.dispatchMouseEvent', [
            'type' => 'mouseReleased',
            'button' => $button,
            'buttons' => $this->buttonMask(),
            'x' => $this->x,
            'y' => $this->y,
            'modifiers' => $this->page->keyboard()->mask(),
            'clickCount' => $clickCount,
        ]];
    }

    /**
     * As `interceptDragCausedByMove()` of Playwright: during a drag, a move is a `dragOver`. A move
     * with the left button down that starts a drag of HTML gives the drag to Chrome, and then
     * `dragEnter` follows; any other move is a move.
     *
     * @param  callable(): mixed  $move
     */
    private function dragOrMove(float $x, float $y, callable $move): void
    {
        if ($this->drag !== null) {
            $this->page->send('Input.dispatchDragEvent', ['type' => 'dragOver', 'x' => $x, 'y' => $y, 'data' => $this->drag, 'modifiers' => $this->page->keyboard()->mask()]);

            return;
        }

        if ($this->lastButton !== 'left') {
            $move();

            return;
        }

        // As Playwright, the listeners go to each frame, as a drag may start in any of them. A
        // failed move leaves them: the next one replaces them, and they start no drag. A frame
        // that fails, such as one the page removes, starts no drag.
        $frames = $this->page->frames()->all();
        $call = static function (Frame $frame, string $function): mixed {
            try {
                return $frame->call($function);
            } catch (BrowserException|GoneException|TimeoutException) {
                return false;
            }
        };

        foreach ($frames as $frame) {
            $call($frame, self::LISTEN);
        }

        $this->page->send('Input.setInterceptDrags', ['enabled' => true]);

        try {
            $move();
            $started = array_map(static fn (Frame $frame): mixed => $call($frame, self::CLEANUP), $frames);

            if (in_array(true, $started, true)) {
                $this->page->waitFor('The start of the drag', fn (): bool => $this->intercepted !== null);
                $this->drag = $this->intercepted;
            }
        } finally {
            $this->page->send('Input.setInterceptDrags', ['enabled' => false]);
            $this->intercepted = null;
        }

        if ($this->drag !== null) {
            $this->page->send('Input.dispatchDragEvent', ['type' => 'dragEnter', 'x' => $x, 'y' => $y, 'data' => $this->drag, 'modifiers' => $this->page->keyboard()->mask()]);
        }
    }

    private function buttonMask(): int
    {
        return array_sum(array_map(static fn (string $button): int => self::BUTTONS[$button], array_keys($this->buttons)));
    }
}
