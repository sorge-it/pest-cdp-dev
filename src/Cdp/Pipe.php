<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

use HeadlessChromium\Communication\Socket\SocketInterface;
use HeadlessChromium\Communication\Socket\WaitForDataInterface;
use Override;
use SorgeIt\PestPluginBrowserCdp\Limits;
use SorgeIt\PestPluginBrowserCdp\Playwright\Defaults;

/**
 * CDP over `--remote-debugging-pipe`, as Playwright speaks it: messages end with a NUL byte, the
 * browser reads from its descriptor 3 and writes to 4. No port, so no other process can connect.
 *
 * @internal
 */
final class Pipe implements SocketInterface, WaitForDataInterface
{
    /**
     * The error code of the answer that stands for one too long; Chrome's own codes are -32000 and lower.
     */
    public const int TOO_LONG = -31999;

    /**
     * The bytes of a message kept from one that is larger than `Limits::message()`, while the
     * rest of it is dropped.
     */
    private const int KEPT = 256;

    /**
     * The bytes kept from its end: a request for credentials ends with its challenge, whose realm
     * the server names.
     */
    private const int KEPT_END = 4096;

    private string $buffer = '';

    /**
     * The start of a message that is too long, while its rest arrives; null otherwise.
     */
    private ?string $dropping = null;

    /**
     * The last bytes of that message, as far as it arrived: an event names its session there.
     */
    private string $droppedEnd = '';

    private bool $open = true;

    /**
     * @param  resource  $input  descriptor 3 of the browser
     * @param  resource  $output  descriptor 4 of the browser
     */
    public function __construct(
        private readonly mixed $input,
        private readonly mixed $output,
    ) {
        stream_set_blocking($this->input, false);
        stream_set_blocking($this->output, false);
        stream_set_read_buffer($this->output, 0);
    }

    /**
     * Writes as long as the browser reads: the call timeout counts from the last byte it took, so
     * a large message to a busy browser goes through. A message written in part leaves the pipe
     * out of step, so a browser that stops reading for that long closes the pipe.
     */
    #[Override]
    public function sendData(mixed $data): bool
    {
        $message = is_string($data) ? $data : '';
        $length = strlen($message) + 1;
        $offset = 0;
        $timeout = max(Defaults::callTimeout(), 1) * 1_000_000;
        $deadline = hrtime(true) + $timeout;

        while ($this->open && is_resource($this->input)) {
            // A pipe whose reader ended answers with an error, not with a signal: PHP ignores SIGPIPE.
            // A chunk of the pipe's size each time: the rest copied by `substr()` made it quadratic.
            // The NUL goes with the last chunk, so the message is not copied for it.
            $chunk = $length - $offset > 1 << 16 ? substr($message, $offset, 1 << 16) : substr($message, $offset)."\0";
            $written = Quietly::run(fn (): int|false => fwrite($this->input, $chunk));

            if ($written === false) {
                $this->disconnect();

                return false;
            }

            $offset += $written;

            if ($offset === $length) {
                break;
            }

            if ($written > 0) {
                $deadline = hrtime(true) + $timeout;
            }

            $left = $deadline - hrtime(true);
            $read = null;
            $write = [$this->input];
            $except = null;

            if ($left <= 0 || Quietly::run(static fn (): int|false => stream_select($read, $write, $except, 0, (int) min($left / 1_000, 50_000))) === false) {
                $this->disconnect();

                return false;
            }
        }

        return $this->open;
    }

    /**
     * @return list<string> every complete message that has arrived
     */
    #[Override]
    public function receiveData(): array
    {
        $messages = [];

        while ($this->open && is_resource($this->output) && ($chunk = fread($this->output, 1 << 20)) !== false && $chunk !== '') {
            $this->take($chunk, $messages);
        }

        if ($this->open && (! is_resource($this->output) || feof($this->output))) {
            $this->disconnect();
        }

        return array_map(Json::wellFormed(...), $messages);
    }

    /**
     * The end the browser writes to, for a caller that waits on it beside other streams; null
     * once closed.
     *
     * @return resource|null
     */
    public function stream(): mixed
    {
        return $this->open && is_resource($this->output) ? $this->output : null;
    }

    #[Override]
    public function waitForData(float $maxSeconds): bool
    {
        if (! $this->open || ! is_resource($this->output)) {
            return false;
        }

        $read = [$this->output];
        $write = null;
        $except = null;
        $seconds = (int) $maxSeconds;

        return (int) Quietly::run(static fn (): int|false => stream_select($read, $write, $except, $seconds, (int) (($maxSeconds - $seconds) * 1_000_000))) > 0;
    }

    #[Override]
    public function connect(): bool
    {
        return $this->open;
    }

    #[Override]
    public function isConnected(): bool
    {
        return $this->open;
    }

    #[Override]
    public function disconnect(mixed $reason = 1000): bool
    {
        $this->open = false;

        // Chrome closes the pipes too when the browser ends.
        foreach ([$this->input, $this->output] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        return true;
    }

    /**
     * What stands for a message that was too long: for an answer an error the call throws; for a
     * paused request, or one that asks for credentials, the event with what its answer needs, so
     * the request goes on; for any other event nothing. An answer begins with its id; an event ends
     * with the challenge of the credentials and the session.
     */
    private function tooLong(string $start, string $end, string $why): ?string
    {
        if (preg_match('/^\{"id":(\d+)/', $start, $match) === 1) {
            return (string) json_encode(['id' => (int) $match[1], 'error' => [
                'code' => self::TOO_LONG,
                'message' => 'The response of the browser '.$why,
            ]]);
        }

        if (preg_match('/^\{"method":"(Fetch\.requestPaused|Fetch\.authRequired)","params":\{"requestId":"([^"\\\\]+)"/', $start, $match) !== 1) {
            return null;
        }

        $session = preg_match('/"sessionId":"([^"\\\\]+)"\}$/', $end, $id) === 1 ? ['sessionId' => $id[1]] : [];
        $params = ['requestId' => $match[2]];

        if ($match[1] === 'Fetch.authRequired') {
            // The challenge names the origin that asks, which picks the credentials as the URL would.
            // Without it, as for a realm longer than the end kept, the event names no source.
            $challenge = preg_match('/"authChallenge":(\{(?:[^{}"]|"(?:[^"\\\\]|\\\\.)*")*\})\}(?:,"sessionId":"[^"]+")?\}$/', $end, $found) === 1 ? json_decode($found[1], true) : null;
            $challenge = is_array($challenge) ? $challenge : [];
            $params += ['request' => ['url' => is_string($challenge['origin'] ?? null) ? $challenge['origin'] : ''], 'authChallenge' => (object) $challenge];
        }

        return (string) json_encode(['method' => $match[1], 'params' => $params, ...$session]);
    }

    private function overLimit(): string
    {
        return sprintf('is larger than %d bytes, the limit of '.Limits::class.'::setMessage().', Limits::message());
    }

    /**
     * Cuts the messages out of a chunk. A message larger than `Limits::message()` is not kept: a
     * `console.log()` or a form post of 20 MB would else end the test process out of memory.
     *
     * @param  list<string>  $messages
     */
    private function take(string $chunk, array &$messages): void
    {
        $offset = 0;
        $length = strlen($chunk);

        while ($offset < $length) {
            $end = strpos($chunk, "\0", $offset);

            if ($this->dropping !== null) {
                $this->droppedEnd = substr($this->droppedEnd.substr($chunk, $offset, $end === false ? null : $end - $offset), -self::KEPT_END);

                if ($end === false) {
                    return;
                }

                $answer = $this->tooLong($this->dropping, $this->droppedEnd, $this->overLimit());

                if ($answer !== null) {
                    $messages[] = $answer;
                }

                $this->dropping = null;
                $this->droppedEnd = '';
                $offset = $end + 1;

                continue;
            }

            if ($end === false) {
                $this->buffer .= substr($chunk, $offset);

                if (strlen($this->buffer) > Limits::message()) {
                    $this->dropping = substr($this->buffer, 0, self::KEPT);
                    $this->droppedEnd = substr($this->buffer, -self::KEPT_END);
                    $this->buffer = '';
                }

                return;
            }

            // A message that ends in this chunk can still pass the limit by up to the size of a read.
            if (strlen($this->buffer) + $end - $offset > Limits::message()) {
                $start = substr(substr($this->buffer, 0, self::KEPT).substr($chunk, $offset, self::KEPT), 0, self::KEPT);
                $tail = max($offset, $end - self::KEPT_END);
                $last = substr(substr($this->buffer, -self::KEPT_END).substr($chunk, $tail, $end - $tail), -self::KEPT_END);
                $this->buffer = '';
                $offset = $end + 1;

                if (($answer = $this->tooLong($start, $last, $this->overLimit())) !== null) {
                    $messages[] = $answer;
                }

                continue;
            }

            $message = $this->buffer.substr($chunk, $offset, $end - $offset);
            $this->buffer = '';
            $offset = $end + 1;
            $why = Memory::unfit($message);

            if ($why === null) {
                $messages[] = $message;
            } elseif (($answer = $this->tooLong(substr($message, 0, self::KEPT), substr($message, -self::KEPT_END), $why)) !== null) {
                $messages[] = $answer;
            }
        }
    }
}
