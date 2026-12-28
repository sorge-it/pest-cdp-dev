<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * A `URLPattern` of JavaScript by its components, as https://urlpattern.spec.whatwg.org describes it,
 * which PHP does not have. As the server of Playwright 1.65.1, it ignores the case.
 * It refuses the set operations that the flag `v` allows in a group, such as `([[a-z]--[b]])`.
 *
 * @internal
 */
final class UrlPattern
{
    /** The components in the order that the validator of Playwright reads them. */
    public const array COMPONENTS = ['hash', 'hostname', 'password', 'pathname', 'port', 'protocol', 'search', 'username'];

    /** The special schemes with their default port. */
    private const array SCHEMES = ['http' => '80', 'https' => '443', 'ws' => '80', 'wss' => '443', 'ftp' => '21', 'file' => ''];

    /** A token of a component; a group of a regular expression holds no other group that captures. */
    private const string TOKENS = '~(?<name>:[\p{L}\p{Nl}$_][\p{L}\p{Nl}\p{Mn}\p{Mc}\p{Nd}\p{Pc}$\x{200C}\x{200D}]*)|(?<regex>\((?<body>(?:\\\\.|\[(?:\\\\.|[^\]\\\\])*\]|\((?<inner>\?(?:\\\\.|[^()\\\\]|\((?&inner)\))*)\)|[^()\\\\\[])+)\))|\\\\(?<escaped>.)|(?<sign>[*+?{}:(\\\\])|(?<char>.)~us';

    /** A class of a regular expression that holds another one or a set operation of the flag `v`. */
    private const string SETS = '~^(?:\\\\.|\[(?:\\\\.|(?!--|&&)[^\[\]\\\\])*]|[^\[\\\\])*+\[~s';

    /** @var array<string, string> the regular expression of each component */
    private readonly array $regexes;

    /** The regular expression that is built now. */
    private string $regex = '';

    /** The text that no part has taken yet. */
    private string $text = '';

    /** @var list<array{string, string}> the kind and the value of each token */
    private array $tokens = [];

    private int $position = 0;

    /** @param  array<string, string>  $components  as the attributes of a `URLPattern` give them */
    public function __construct(array $components)
    {
        $protocol = $this->compile('protocol', $components['protocol']);
        $isSpecial = array_any(array_keys(self::SCHEMES), static fn (string $scheme): bool => preg_match($protocol, $scheme) === 1);

        if ($components['port'] === (self::SCHEMES[$components['protocol']] ?? null)) {
            $components['port'] = '';
        }

        $regexes = [];

        foreach ($components as $name => $pattern) {
            $regexes[$name] = $name === 'protocol' ? $protocol : $this->compile($name, $pattern, match (true) {
                $name === 'hostname' => '.',
                $name === 'pathname' && $isSpecial => '/',
                default => '',
            });
        }

        $this->regexes = $regexes;
    }

    public function matches(string $url): bool
    {
        // A URL of the browser is in the form of `new URL()`.
        if (preg_match('~^([a-z][a-z0-9+.-]*):(?://(?:([^/?#@:]*)(?::([^/?#@]*))?@)?(\[[^]]*]|[^/?#:]*)(?::(\d*))?)?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~is', $url, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }

        $values = array_combine(['protocol', 'username', 'password', 'hostname', 'port', 'pathname', 'search', 'hash'], array_slice($parts, 1));

        return array_all($this->regexes, static fn (string $regex, string $name): bool => preg_match($regex, $values[$name] ?? '') === 1);
    }

    /** @param  string  $delimiter  what a name does not cross */
    private function compile(string $component, string $pattern, string $delimiter = ''): string
    {
        $this->tokens = $this->tokenize($component, $pattern);
        [$this->position, $this->text, $this->regex] = [0, '', ''];

        while ($this->position < count($this->tokens)) {
            $this->part($component, $pattern, $delimiter);
        }

        $this->flush($component);
        $regex = '~^'.$this->regex.'$~Du'.(in_array($component, ['pathname', 'search', 'hash'], true) ? 'i' : '');

        return JavaScriptRegex::isValid($regex) ? $regex : throw $this->invalid($component, $pattern);
    }

    /** One step of "parse a pattern string". */
    private function part(string $component, string $pattern, string $delimiter): void
    {
        $prefix = $this->take('char');
        $name = $this->take('name');
        $matcher = $this->matcher($name, $delimiter);

        if ($matcher !== null) {
            // Only the path has a prefix, its delimiter.
            if ($prefix !== null && ($component !== 'pathname' || $prefix !== $delimiter)) {
                $this->text .= $prefix;
                $prefix = null;
            }

            $this->add($component, $prefix ?? '', $matcher, '', $this->modifier());

            return;
        }

        $text = $prefix ?? $this->take('escaped');

        if ($text !== null) {
            $this->text .= $text;

            return;
        }

        if (! $this->takeSign('{')) {
            throw $this->invalid($component, $pattern);
        }

        $prefix = $this->literal();
        $matcher = $this->matcher($this->take('name'), $delimiter);
        $suffix = $this->literal();

        if (! $this->takeSign('}')) {
            throw $this->invalid($component, $pattern);
        }

        $this->add($component, $prefix, $matcher, $suffix, $this->modifier());
    }

    /** @return list<array{string, string}> */
    private function tokenize(string $component, string $pattern): array
    {
        $tokens = [];

        foreach (preg_match_all(self::TOKENS, $pattern, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false ? throw $this->invalid($component, $pattern) : $matches as $match) {
            $tokens[] = match (true) {
                $match['name'] !== null => ['name', $match['name']],
                $match['regex'] !== null => ['regex', preg_match(self::SETS, (string) $match['body']) === 1 ? throw $this->invalid($component, $pattern) : (string) $match['body']],
                $match['escaped'] !== null => ['escaped', $match['escaped']],
                $match['sign'] !== null => ['sign', $match['sign']],
                default => ['char', (string) $match['char']],
            };
        }

        return $tokens;
    }

    /** The regular expression of a name, of a group or of `*`; null for none of them. */
    private function matcher(?string $name, string $delimiter): ?string
    {
        $regex = $this->take('regex');

        return match (true) {
            $regex !== null => JavaScriptRegex::pattern($regex),
            $name !== null => $delimiter === '' ? '[\s\S]+?' : '[^'.preg_quote($delimiter, '~').']+?',
            $this->takeSign('*') => '.*',
            default => null,
        };
    }

    private function modifier(): string
    {
        return array_find(['?', '+', '*'], $this->takeSign(...)) ?? '';
    }

    /** The text up to the next token that is none. */
    private function literal(): string
    {
        $text = '';

        while (($next = $this->take('char') ?? $this->take('escaped')) !== null) {
            $text .= $next;
        }

        return $text;
    }

    private function take(string $kind): ?string
    {
        [$found, $value] = $this->tokens[$this->position] ?? ['', ''];

        if ($found !== $kind) {
            return null;
        }

        $this->position++;

        return $value;
    }

    private function takeSign(string $sign): bool
    {
        $isNext = ($this->tokens[$this->position] ?? null) === ['sign', $sign];
        $this->position += (int) $isNext;

        return $isNext;
    }

    /** As "add a part" and "generate a regular expression", without the groups for the names. */
    private function add(string $component, string $prefix, ?string $matcher, string $suffix, string $modifier): void
    {
        if ($matcher === null && $modifier === '') {
            $this->text .= $prefix;

            return;
        }

        $this->flush($component);
        [$before, $after] = [$this->escape($component, $prefix), $this->escape($component, $suffix)];

        $this->regex .= match (true) {
            $matcher === null => sprintf('(?:%s)%s', $before, $modifier),
            in_array($modifier, ['', '?'], true) => sprintf('(?:%s(?:%s)%s)%s', $before, $matcher, $after, $modifier),
            default => sprintf('(?:%1$s(?:%2$s)(?:%3$s%1$s(?:%2$s))*%3$s)%4$s', $before, $matcher, $after, $modifier === '*' ? '?' : ''),
        };
    }

    private function flush(string $component): void
    {
        $this->regex .= $this->escape($component, $this->text);
        $this->text = '';
    }

    /** The text in the form of `new URL()`, for the regular expression. */
    private function escape(string $component, string $text): string
    {
        return preg_quote(match ($component) {
            'protocol', 'hostname' => strtolower($text),
            'pathname', 'search', 'hash' => UrlGlob::encode($text),
            default => $text,
        }, '~');
    }

    private function invalid(string $component, string $pattern): BrowserException
    {
        return new BrowserException(sprintf("Failed to construct 'URLPattern': Invalid %s pattern '%s'.", $component, $pattern));
    }
}
