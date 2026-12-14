<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

/**
 * Whether PHP can read a JSON text, or decode a picture, in the memory it has left. Read, JSON
 * costs about twice its bytes and 600 bytes for each object: the value of a script with 20 000
 * rows, 1.2 MB, took 56 MB.
 *
 * @internal
 */
final class Memory
{
    /**
     * Why the JSON would not fit, or null when it fits or PHP has no `memory_limit`. Only `{"`
     * counts as an object: in a string a quote is `\"`, so data inside a string costs its bytes.
     */
    public static function unfit(string $json): ?string
    {
        if (strlen($json) < 1 << 16) {
            return null;
        }

        return self::over(2 * strlen($json) + 600 * substr_count($json, '{"'), 'to read');
    }

    /**
     * Why a task that needs the bytes would not fit, or null when it fits or PHP has no
     * `memory_limit`.
     *
     * @param  string  $task  such as `to read`
     */
    public static function over(int $need, string $task): ?string
    {
        $limit = self::bytes(ini_get('memory_limit'));

        return $limit > 0 && $need > $limit - memory_get_usage()
            ? sprintf('would take about %d MB of memory %s, more than the memory_limit of %d MB leaves.', $need >> 20, $task, $limit >> 20)
            : null;
    }

    /**
     * The bytes of a value of `memory_limit`, such as `128M`; 0 for no limit.
     */
    private static function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtoupper(substr(trim($value), -1))) {
            'G' => $number << 30,
            'M' => $number << 20,
            'K' => $number << 10,
            default => max($number, 0),
        };
    }
}
