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
use SorgeIt\PestPluginBrowserCdp\Exceptions\GoneException;

/**
 * A tab for the scripts of the package: the recorder writes its code there and a video its file. It is
 * hidden, or the window of `showRecorder`, and no page of the context, so a test does not find it.
 *
 * @internal
 */
final class HelperTab
{
    private const array WINDOW = ['newWindow' => true, 'width' => 600, 'height' => 600, 'left' => 1_020, 'top' => 10];

    /** The name of the tab in the messages of a failed script. */
    private const string NAME = 'the tab of the package';

    private readonly Session $session;

    private readonly string $target;

    private bool $isOpen = true;

    /** @var Closure(array<array-key, mixed>): void */
    private readonly Closure $detached;

    /**
     * @param  string  $source  the script that gives the tab the object `helper`
     * @param  string  $binding  the function in the tab that takes a message
     * @param  (Closure(string, array<array-key, mixed>): void)|null  $message  gets each message of the tab: its method and its parameters
     */
    public function __construct(private readonly Chrome $chrome, string $source, public readonly bool $isWindow = false, string $url = 'about:blank', string $binding = '__pestHelper', ?Closure $message = null)
    {
        $connection = $chrome->connection();
        $this->target = Call::string($chrome->send('Target.createTarget', ['url' => 'about:blank', ...($isWindow ? self::WINDOW : ['hidden' => true])]), 'targetId');
        $this->session = $connection->createSession($this->target, Call::string($chrome->send('Target.attachToTarget', ['targetId' => $this->target, 'flatten' => true]), 'sessionId'));
        $this->detached = $this->detached(...);
        $connection->on('method:Target.detachedFromTarget', $this->detached);
        $this->session->on('method:Runtime.bindingCalled', static function (array $params) use ($message): void {
            $payload = json_decode(Json::wellFormed(Call::string($params, 'payload')), true);
            assert(is_array($payload));
            $message?->__invoke(Call::string($payload, 'method'), is_array($payload['params'] ?? null) ? $payload['params'] : []);
        });

        if ($url !== 'about:blank') {
            // Its answer comes with the new document, so the script does not run in the one before it.
            Call::send($this->session, 'Page.navigate', ['url' => $url]);
        }

        [, , $answer] = Call::sendAll($this->session, [
            ['Runtime.enable', []],
            ['Runtime.addBinding', ['name' => $binding]],
            ['Runtime.evaluate', ['expression' => $source]],
        ]);

        try {
            Script::remote($answer, self::NAME);
        } catch (BrowserException $browserException) {
            $this->close();

            throw $browserException;
        }
    }

    /** Whether the user has not closed the window. */
    public function isOpen(): bool
    {
        $this->chrome->connection()->readData();

        return $this->isOpen;
    }

    /**
     * Calls the function of `helper` without a wait for its answer.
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
     * Calls the function and waits for its value, so each message that it gives has come.
     *
     * @param  array<string, mixed>  $argument
     * @param  int|null  $timeout  milliseconds; the call timeout of `Playwright` if null
     * @return mixed null once the tab has closed
     */
    public function ask(string $function, array $argument, ?int $timeout = null): mixed
    {
        try {
            return $this->isOpen()
                ? Script::remote(Call::send($this->session, 'Runtime.evaluate', ['expression' => $this->call($function, $argument), 'awaitPromise' => true, 'returnByValue' => true], $timeout), self::NAME)['value'] ?? null
                : null;
        } catch (BrowserException|GoneException $exception) {
            // The tab can close before its answer.
            return $this->isOpen ? throw $exception : null;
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
        return sprintf('globalThis.helper.%s(%s)', $function, Json::wellFormed(json_encode($argument, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)));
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
