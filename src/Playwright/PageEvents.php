<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;

/**
 * Tells the events of a page to `Events`, with the objects in them, as `PageDispatcher`,
 * `FrameDispatcher` and `BrowserContextDispatcher` of Playwright 1.65.1 do.
 *
 * @internal
 *
 * @phpstan-import-type Message from PageLog as LogMessage
 */
final class PageEvents
{
    /** The load states by the names of `Page.lifecycleEvent`. */
    private const array LOAD_STATES = ['load' => 'load', 'DOMContentLoaded' => 'domcontentloaded', 'networkIdle' => 'networkidle'];

    /** @var list<Dialog> */
    private array $dialogs = [];

    /**
     * The load states of each frame by its id, as `_firedLifecycleEvents`.
     *
     * @var array<string, array<string, true>>
     */
    private array $loadStates = [];

    private readonly Requests $requests;

    private readonly LocatorHandlers $handlers;

    private readonly Overlay $overlay;

    private readonly Screencast $screencast;

    private readonly WebSockets $webSockets;

    /** @var array<string, WorkerThread> the dedicated workers, by the id of their session */
    private array $workers = [];

    public function __construct(private readonly Page $page, private readonly ContextEvents $events)
    {
        $this->requests = new Requests($events, $page->context(), $page);
        $this->handlers = new LocatorHandlers($page);
        $this->overlay = new Overlay($page);
        $this->screencast = new Screencast($page);
        $this->webSockets = new WebSockets($page, $events);
        $page->listen('Page.javascriptDialogOpening', $this->dialog(...));
        $page->listen('Page.javascriptDialogClosed', function (): void {
            foreach ($this->dialogs as $dialog) {
                $dialog->close();
            }
        });
        $page->listen('Inspector.targetCrashed', function (): void {
            $this->end('crash');
        });
        $page->onClose(function (): void {
            // As Playwright: the workers end before the page. Their sessions tell no end.
            array_map($this->endWorker(...), array_keys($this->workers));
            $this->page->context()->videos()->end($this->page);
            $this->end('close');
            $this->events->forget($this->page);
            $this->page->context()->functions()->forget($this->page);
        });

        $page->pageLog()->listen(function (array $message): void {
            $this->events->log($message, $this->page);
        }, function (array $error): void {
            $this->events->emit('pageError', ['error' => ['error' => $error['error']], 'page' => $this->reference(), 'location' => $error['location']]);
        });

        foreach ([
            'Page.frameAttached' => $this->attached(...),
            'Page.frameDetached' => $this->detached(...),
            'Page.frameNavigated' => $this->navigated(...),
            'Page.navigatedWithinDocument' => $this->navigatedWithin(...),
            'Page.lifecycleEvent' => $this->lifecycle(...),
            'Page.fileChooserOpened' => $this->fileChooser(...),
            FrameManager::WORKER_STARTED => $this->startWorker(...),
            FrameManager::WORKER_ENDED => function (array $params): void {
                $this->endWorker(Call::string($params, 'sessionId'));
            },
        ] as $method => $listener) {
            $page->frames()->on($method, $listener);
        }
    }

    public function requests(): Requests
    {
        return $this->requests;
    }

    public function handlers(): LocatorHandlers
    {
        return $this->handlers;
    }

    public function overlay(): Overlay
    {
        return $this->overlay;
    }

    public function screencast(): Screencast
    {
        return $this->screencast;
    }

    public function webSockets(): WebSockets
    {
        return $this->webSockets;
    }

    /** The dedicated worker of the session. */
    public function worker(string $session): ?WorkerThread
    {
        return $this->workers[$session] ?? null;
    }

    /** The page has opened: it is told with its main frame, then its event. */
    public function opened(): void
    {
        $main = $this->page->frames()->main();
        // Its empty document came before the listeners.
        $this->loadStates[$main->id()] ??= ['commit' => true, 'domcontentloaded' => true, 'load' => true];
        $viewport = $this->page->emulatedViewport();
        $video = $this->page->context()->videos()->automatic($this->page);
        $this->createFrame($this->page->context()->guid(), $main->id());
        Events::create($this->page->context()->guid(), 'Page', $this->page->guid(), [
            'mainFrame' => ['guid' => 'frame@'.$main->id()],
            ...($viewport === null ? [] : ['viewportSize' => $viewport]),
            'isClosed' => false,
            ...($video instanceof FileArtifact ? ['video' => ['guid' => $video->guid()]] : []),
        ]);
        $this->events->emit('page', ['page' => $this->reference()]);
    }

    /** @return array{guid: string} */
    private function reference(): array
    {
        return ['guid' => $this->page->guid()];
    }

    /** @param  array<string, mixed>  $params */
    private function emit(string $event, array $params = []): void
    {
        Events::emit($this->page->guid(), $event, $params);
    }

    /** @param  string  $event  why no frame goes on */
    private function end(string $event): void
    {
        foreach ($this->page->frames()->all() as $frame) {
            $this->page->context()->webSocketRoutes()->forget($frame->id());
        }

        $this->emit($event);
    }

    /** @param  array<array-key, mixed>  $params  of `FrameManager::WORKER_STARTED` */
    private function startWorker(array $params): void
    {
        $session = $params['session'] ?? null;
        assert($session instanceof Session);
        $worker = new WorkerThread($session, Call::string($params, 'url'), $this->page->context(), $this->page);
        $this->workers[$session->getSessionId()] = $worker;
        $this->events->add($worker, $this->page->guid(), $worker->initializer());
        $this->emit('worker', ['worker' => ['guid' => $worker->guid()]]);
    }

    private function endWorker(string $session): void
    {
        ($this->workers[$session] ?? null)?->close();
        unset($this->workers[$session]);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.javascriptDialogOpening` */
    private function dialog(array $params): void
    {
        $dialog = new Dialog($this->page, Call::string($params, 'type'), Call::string($params, 'message'), is_string($params['defaultPrompt'] ?? null) ? $params['defaultPrompt'] : '', function (Dialog $dialog): void {
            $this->dialogs = array_values(array_filter($this->dialogs, static fn (Dialog $other): bool => $other !== $dialog));

            if ($this->events->isSubscribed($this->page, 'dialogClosed')) {
                $this->tell($dialog, 'dialogClosed');
            }
        });
        $this->dialogs[] = $dialog;
        $this->events->isSubscribed($this->page, 'dialog') ? $this->tell($dialog, 'dialog') : $dialog->answerLater();
    }

    private function tell(Dialog $dialog, string $event): void
    {
        if (! $this->events->object($dialog->guid()) instanceof ProtocolObject) {
            $this->events->add($dialog, $this->page->guid(), $dialog->initializer());
        }

        $this->events->emit($event, ['dialog' => ['guid' => $dialog->guid()]]);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.frameAttached` */
    private function attached(array $params): void
    {
        $id = Call::string($params, 'frameId');
        $this->createFrame($this->page->guid(), $id, Call::string($params, 'parentFrameId'));
        $this->emit('frameAttached', ['frame' => ['guid' => 'frame@'.$id]]);
    }

    private function createFrame(string $owner, string $id, ?string $parent = null): void
    {
        Events::create($owner, 'Frame', 'frame@'.$id, [
            'url' => $this->page->frames()->url($id) ?? ($parent === null ? 'about:blank' : ''),
            'name' => $this->page->frames()->name($id),
            ...($parent === null ? [] : ['parentFrame' => ['guid' => 'frame@'.$parent]]),
            'loadStates' => array_keys($this->loadStates[$id] ?? []),
        ]);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.frameDetached` */
    private function detached(array $params): void
    {
        $id = Call::string($params, 'frameId');
        unset($this->loadStates[$id]);
        $this->requests->leave($id);
        $this->page->context()->webSocketRoutes()->forget($id);
        $this->emit('frameDetached', ['frame' => ['guid' => 'frame@'.$id]]);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.frameNavigated` */
    private function navigated(array $params): void
    {
        $frame = is_array($params['frame'] ?? null) ? $params['frame'] : [];
        $id = Call::string($frame, 'id');
        $this->clearLoadStates($id);
        $this->page->context()->webSocketRoutes()->forget($id);
        $loader = Call::string($frame, 'loaderId');
        $this->requests->leave($id, $loader);
        $request = $this->requests->navigation($loader);
        Events::emit('frame@'.$id, 'navigated', [
            'url' => (string) $this->page->frames()->url($id),
            'name' => $this->page->frames()->name($id),
            'newDocument' => $request instanceof Request ? ['request' => ['guid' => $request->guid()]] : [],
        ]);
        $this->reach($id, 'commit');

        if ($id === $this->page->frames()->main()->id()) {
            $this->webSockets->clear();
            $this->overlay->restore();
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Page.navigatedWithinDocument` */
    private function navigatedWithin(array $params): void
    {
        $id = Call::string($params, 'frameId');
        Events::emit('frame@'.$id, 'navigated', ['url' => Call::string($params, 'url'), 'name' => $this->page->frames()->name($id)]);
    }

    /** @param  array<array-key, mixed>  $params  of `Page.lifecycleEvent` */
    private function lifecycle(array $params): void
    {
        $id = Call::string($params, 'frameId');
        $name = Call::string($params, 'name');

        if ($name === 'init') {
            // The commit of the document can come before or after it.
            $this->clearLoadStates($id, ['commit' => true]);
        } elseif (isset(self::LOAD_STATES[$name])) {
            $this->reach($id, self::LOAD_STATES[$name]);
        }
    }

    /** @param  array<string, true>  $keep */
    private function clearLoadStates(string $id, array $keep = []): void
    {
        $states = $this->loadStates[$id] ?? [];

        foreach (array_keys(array_diff_key($states, $keep)) as $state) {
            Events::emit('frame@'.$id, 'loadstate', ['remove' => $state]);
        }

        $this->loadStates[$id] = array_intersect_key($states, $keep);
    }

    private function reach(string $id, string $state): void
    {
        if (! isset($this->loadStates[$id][$state])) {
            $this->loadStates[$id][$state] = true;
            Events::emit('frame@'.$id, 'loadstate', ['add' => $state]);
        }
    }

    /** @param  array<array-key, mixed>  $params  of `Page.fileChooserOpened` */
    private function fileChooser(array $params): void
    {
        $frames = $this->page->frames();
        $id = Call::string($params, 'frameId');
        [$frame, $session] = [$frames->frame($id), $frames->session($id)];

        if (! isset($params['backendNodeId']) || ! $frame instanceof Frame || ! $session instanceof Session) {
            return;
        }

        $connection = $session->getConnection();
        assert($connection instanceof Connection);
        $connection->sendWithCallback($session, new Message('DOM.resolveNode', ['backendNodeId' => $params['backendNodeId'], 'executionContextId' => $frames->world($id)]), function (?array $answer) use ($params, $frame): void {
            if (is_array($answer['object'] ?? null)) {
                $this->emit('fileChooser', ['element' => ['guid' => $this->page->inFrame($frame)->handle($answer['object'])->guid()], 'isMultiple' => ($params['mode'] ?? null) === 'selectMultiple']);
            }
        });
    }
}
