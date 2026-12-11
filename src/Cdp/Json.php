<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Cdp;

/**
 * Chrome writes half of a surrogate pair as `\ud83d`, which `json_decode()` refuses. Each one
 * becomes U+FFFD, as a browser shows it; a whole pair and every other escape stay.
 *
 * @internal
 */
final class Json
{
    private const string ESCAPE = '/\\\\(u[dD][89abAB][0-9a-fA-F]{2}\\\\u[dD][c-fC-F][0-9a-fA-F]{2}|u[dD][89a-fA-F][0-9a-fA-F]{2}|.)/s';

    public static function wellFormed(string $json): string
    {
        if (stripos($json, '\\ud') === false) {
            return $json;
        }

        return (string) preg_replace_callback(self::ESCAPE, static fn (array $match): string => strlen($match[1]) === 5 ? '\\ufffd' : $match[0], $json);
    }
}
