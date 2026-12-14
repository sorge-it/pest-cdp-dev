<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

/**
 * The title of a call of a page in a trace, as pest-plugin-browser writes it.
 *
 * @internal
 */
final class Step
{
    /**
     * The longest text of an argument in a title; a longer one ends with `…`.
     */
    private const int MAX_ARGUMENT_LENGTH = 60;

    /**
     * The call as it reads in a test, such as `assertSee('Welcome')`.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function title(string $method, array $arguments): string
    {
        return $method.'('.implode(', ', array_map(self::argument(...), $arguments)).')';
    }

    private static function argument(mixed $argument): string
    {
        $value = match (true) {
            is_string($argument) => "'".$argument."'",
            is_bool($argument) => $argument ? 'true' : 'false',
            $argument === null => 'null',
            is_int($argument), is_float($argument) => (string) $argument,
            is_array($argument) => (string) json_encode($argument),
            is_object($argument) => $argument::class,
            default => get_debug_type($argument),
        };

        return mb_strlen($value) > self::MAX_ARGUMENT_LENGTH ? mb_substr($value, 0, self::MAX_ARGUMENT_LENGTH - 1).'…' : $value;
    }
}
