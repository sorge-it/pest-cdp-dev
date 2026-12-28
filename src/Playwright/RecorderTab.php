<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use Closure;
use HeadlessChromium\Communication\Message;
use HeadlessChromium\Communication\Session;
use SorgeIt\PestPluginBrowserCdp\Cdp\Call;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Connection;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The tab where the recorder writes its code: a hidden one, or the window of `showRecorder`. It is
 * no page of the context, so a test does not find it.
 *
 * @internal
 */
final class RecorderTab
{
    private const array WINDOW = ['newWindow' => true, 'width' => 600, 'height' => 600, 'left' => 1_020, 'top' => 10];

    private readonly Session $session;

    private readonly string $target;

    private bool $isOpen = true;

    /** @var Closure(array<array-key, mixed>): void */
    private readonly Closure $detached;

    /**
     * @param  string  $source  what the tab runs, with the function `$binding`
     * @param  Closure(string, array<array-key, mixed>): void  $message  gets each message of the tab: its method and its parameters
     */
    public function __construct(private readonly Chrome $chrome, public readonly bool $isWindow, string $binding, string $source, Closure $message)
    {
        $connection = $chrome->connection();
        $this->target = Call::string($chrome->send('Target.createTarget', ['url' => 'about:blank', ...($isWindow ? self::WINDOW : ['hidden' => true])]), 'targetId');
        $this->session = $connection->createSession($this->target, Call::string($chrome->send('Target.attachToTarget', ['targetId' => $this->target, 'flatten' => true]), 'sessionId'));
        $this->detached = $this->detached(...);
        $connection->on('method:Target.detachedFromTarget', $this->detached);
        $this->session->on('method:Runtime.bindingCalled', static function (array $params) use ($message): void {
            $payload = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);
            assert(is_array($payload));
            $message(Call::string($payload, 'method'), is_array($payload['params'] ?? null) ? $payload['params'] : []);
        });
        [, , $answer] = Call::sendAll($this->session, [
            ['Runtime.enable', []],
            ['Runtime.addBinding', ['name' => $binding]],
            ['Runtime.evaluate', ['expression' => $source]],
        ]);

        if (is_array($answer['exceptionDetails'] ?? null)) {
            $this->close();

            throw new BrowserException(sprintf('The recorder could not start: %s', json_encode($answer['exceptionDetails'], JSON_INVALID_UTF8_SUBSTITUTE)));
        }
    }

    /** Whether the user has not closed the window. */
    public function isOpen(): bool
    {
        $this->chrome->connection()->readData();

        return $this->isOpen;
    }

    /**
     * Calls the function of `recorderApp.js` without a wait for its answer.
     *
     * @param  array<string, mixed>  $argument
     */
    public function tell(string $function, array $argument): void
    {
        if ($this->isOpen) {
            $this->connection()->sendWithoutAnswer($this->session, new Message('Runtime.evaluate', ['expression' => $this->call($function, $argument)]));
        }
    }

    /**
     * Calls the function and waits, so each message that it gives has come.
     *
     * @param  array<string, mixed>  $argument
     */
    public function ask(string $function, array $argument): void
    {
        if ($this->isOpen()) {
            Call::send($this->session, 'Runtime.evaluate', ['expression' => $this->call($function, $argument)]);
        }
    }

    /** Brings the window to the front, not the hidden tab. */
    public function show(): void
    {
        if ($this->isOpen && $this->isWindow) {
            $this->connection()->sendWithoutAnswer($this->session, new Message('Page.bringToFront'));
        }
    }

    public function close(): void
    {
        if ($this->isOpen()) {
            $this->end();
            $this->connection()->sendWithoutAnswer(null, new Message('Target.closeTarget', ['targetId' => $this->target]));
        }
    }

    /** @param  array<string, mixed>  $argument */
    private function call(string $function, array $argument): string
    {
        return sprintf('globalThis.recorder.%s(%s)', $function, Json::wellFormed(json_encode($argument, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)));
    }

    private function connection(): Connection
    {
        return $this->chrome->connection();
    }

    /** @param  array<array-key, mixed>  $params */
    private function detached(array $params): void
    {
        if (($params['sessionId'] ?? null) === $this->session->getSessionId()) {
            $this->end();
        }
    }

    private function end(): void
    {
        $this->isOpen = false;
        $this->chrome->connection()->removeListener('method:Target.detachedFromTarget', $this->detached);
        $this->session->destroy();
    }
}
