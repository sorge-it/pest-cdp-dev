<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Drivers;

use Generator;
use Illuminate\Http\UploadedFile;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

/**
 * Ported from `Drivers\LaravelHttpServer` of pest-plugin-browser v5.1.2 (MIT, Pest and
 * contributors), which reads each method but GET with no limit but the `max_input_vars` of
 * `parse_str()`.
 *
 * @internal
 */
final class FormBody
{
    private static ?bool $parsesBody = null;

    /**
     * The fields and files of a form, as PHP and `Request::createFromGlobals()` of the installed
     * Symfony read them, with the limits of the PHP that runs Pest. Each file is a temporary upload
     * in test mode.
     *
     * @return array{array<array-key, mixed>, array<array-key, mixed>, list<UploadedFile>}
     */
    public function read(string $method, string $type, string $body): array
    {
        $urlencoded = str_starts_with(strtolower($type), 'application/x-www-form-urlencoded');
        $multipart = preg_match('/^multipart\/form-data;.*boundary="?([^";]+)"?/i', $type, $boundary) === 1;
        $parses = $this->parsesBody();
        $vars = (int) ini_get('max_input_vars');
        $post = ini_parse_quantity((string) ini_get('post_max_size'));
        $fields = [];

        // Symfony before 7.4 reads a URL-encoded PUT, PATCH or DELETE itself, with the method in
        // any case and the type as sent, through `parse_str()`, which knows no `post_max_size`.
        if (! $parses && str_starts_with($type, 'application/x-www-form-urlencoded') && in_array(strtoupper($method), ['PUT', 'PATCH', 'DELETE'], true)) {
            @parse_str($body, $fields);

            return [$fields, [], []];
        }

        // PHP reads a POST, `request_parse_body()` of Symfony 7.4 and later a PUT, PATCH, DELETE or
        // QUERY, each with the method as sent; both give nothing for a body over `post_max_size`.
        $reads = $method === 'POST' || ($parses && in_array($method, ['PUT', 'PATCH', 'DELETE', 'QUERY'], true));

        if (! $reads || (! $urlencoded && ! $multipart) || ($post > 0 && strlen($body) > $post)) {
            return [[], [], []];
        }

        // As PHP and `request_parse_body()` do, a URL-encoded body keeps one field past
        // `max_input_vars`, and an empty pair counts.
        if ($urlencoded) {
            $most = $vars + 1;
            $pairs = explode('&', $body);
            $pairs = array_slice($pairs, 0, end($pairs) === '' ? count($pairs) - 1 : count($pairs));

            return [$this->fields(array_values(array_filter(array_slice($pairs, 0, $most), static fn (string $pair): bool => $pair !== '')), $most), [], []];
        }

        // `request_parse_body()` gives nothing for a multipart body past a limit.
        $strict = $method !== 'POST';
        $left = (int) ini_get('max_file_uploads');
        $parts = (int) ini_get('max_multipart_body_parts');
        $parts = $parts < 0 ? $vars + $left : $parts;

        $size = 0;
        $values = [];
        $names = [];
        $files = [];
        $anonymous = 0;

        foreach ($this->parts($body, $boundary[1]) as [$headers, $content, $closed]) {
            $disposition = $this->header($headers, 'Content-Disposition');
            $name = $this->parameter($disposition, 'name');
            $filename = $this->parameter($disposition, 'filename');

            if (preg_match('/^\r?\n/', $headers) !== 1) {
                continue;
            }

            // As PHP does, a file without a name gets the next number as its name.
            $name ??= $filename === null ? null : (string) $anonymous++;

            // As PHP does, past `max_multipart_body_parts`, or at a part with neither a name nor a
            // file name, the rest of the body is left out.
            if (--$parts < 0 || $name === null) {
                if ($strict) {
                    return [[], [], []];
                }

                break;
            }

            if ($filename === null) {
                $values[] = rawurlencode($name).'='.rawurlencode($content);
                $size = strcasecmp($name, 'MAX_FILE_SIZE') === 0 ? (int) $content : $size;

                continue;
            }

            // As PHP does, after `max_file_uploads` files each file part is left out, an empty one too;
            // with `file_uploads` off, each one is.
            if ($left <= 0 || ! (bool) ini_get('file_uploads')) {
                if ($strict && $left <= 0) {
                    return [[], [], []];
                }

                continue;
            }

            // As PHP does, a file of a name with brackets that do not close, or text after a `]`, is
            // left out.
            if (preg_match('/^[^\[\]]*(\[[^\[\]]*\])*$/', $name) !== 1) {
                continue;
            }

            $key = 'upload'.count($files);
            $names[] = rawurlencode($name).'='.$key;
            $files[$key] = [$filename, explode(';', $this->header($headers, 'Content-Type'), 2)[0], $content, $size, $closed];
            $left -= $filename === '' ? 0 : 1;
        }

        if ($strict && count($values) > $vars) {
            return [[], [], []];
        }

        $nested = $this->nest($names);
        $created = [];
        $limit = ini_parse_quantity((string) ini_get('upload_max_filesize'));

        // As in `$_FILES`: Symfony reads an input without a file as `null`, and a file over
        // `upload_max_filesize` or the `MAX_FILE_SIZE` field before it as an upload with an error.
        // A file in a last part without its closing delimiter gets `UPLOAD_ERR_PARTIAL`. As in PHP,
        // the type of a part ends at its first `;`.
        array_walk_recursive($nested, function (string &$key) use ($files, $limit, &$created): void {
            [$filename, $type, $content, $size, $closed] = $files[$key];
            $error = match (true) {
                $filename === '' => UPLOAD_ERR_NO_FILE,
                $limit > 0 && strlen($content) > $limit => UPLOAD_ERR_INI_SIZE,
                $size !== 0 && strlen($content) > $size => UPLOAD_ERR_FORM_SIZE,
                ! $closed => UPLOAD_ERR_PARTIAL,
                default => UPLOAD_ERR_OK,
            };

            $key = $error === UPLOAD_ERR_OK
                ? $created[] = $this->upload($filename, $type, $content)
                : ['name' => $error === UPLOAD_ERR_NO_FILE ? '' : $filename, 'type' => '', 'tmp_name' => '', 'error' => $error, 'size' => 0];
        });

        return [$this->fields($values, $vars), $nested, $created];
    }

    /**
     * The fields of the pairs as `parse_str()` reads them, up to `$most`. `parse_str()` itself keeps
     * one field fewer than PHP does for a URL-encoded body, so the last pair is read on its own.
     *
     * @param  list<string>  $pairs
     * @return array<array-key, mixed>
     */
    private function fields(array $pairs, int $most): array
    {
        parse_str(implode('&', array_slice($pairs, 0, min(count($pairs), $most - 1))), $fields);

        if (count($pairs) < $most) {
            return $fields;
        }

        parse_str($pairs[$most - 1], $last);

        return str_contains(urldecode(explode('=', $pairs[$most - 1], 2)[0]), '[]') ? array_merge_recursive($fields, $last) : array_replace_recursive($fields, $last);
    }

    /**
     * The files of the pairs, nested as PHP nests them. PHP counts no file against
     * `max_input_vars`, which limits `parse_str()`, so the pairs are read in parts of that size.
     * Of two names without `[]`, the later one counts, as in PHP.
     *
     * @param  list<string>  $pairs
     * @return array<array-key, mixed>
     */
    private function nest(array $pairs): array
    {
        $last = [];

        foreach ($pairs as $index => $pair) {
            $name = explode('=', $pair, 2)[0];
            $last[str_contains(urldecode($name), '[]') ? 'index '.$index : 'name '.$name] = $pair;
        }

        $nested = [];

        foreach (array_chunk(array_values($last), max(1, (int) ini_get('max_input_vars'))) as $chunk) {
            parse_str(implode('&', $chunk), $part);
            $nested = array_merge_recursive($nested, $part);
        }

        return $nested;
    }

    /**
     * The headers and the content of each part of a multipart body, each cut once from the body,
     * and whether its closing delimiter came. As PHP reads it, a line ends at an LF, with or
     * without a CR before it, and a delimiter, `--` and the boundary, starts a line after the
     * headers.
     *
     * @return Generator<int, array{string, string, bool}>
     */
    private function parts(string $body, string $boundary): Generator
    {
        $delimiter = "\n--".$boundary;
        $offset = strpos($body, '--'.$boundary);

        if ($offset === false) {
            return;
        }

        for ($offset += strlen($boundary) + 2; $offset < strlen($body) && substr_compare($body, '--', $offset, 2) !== 0; $offset = $next + strlen($delimiter)) {
            // As PHP does, the headers of a part without a blank line after them take the rest of
            // the body, and the part is empty.
            if (preg_match('/\r?\n\r?\n/', $body, $blank, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                yield [substr($body, $offset), '', false];

                return;
            }

            $split = $blank[0][1];
            $start = $split + strlen($blank[0][0]);
            $next = strpos($body, $delimiter, $start);

            if ($next === false) {
                // As PHP does, a last part without its closing delimiter counts, without its last
                // line break.
                yield [substr($body, $offset, $split - $offset), (string) preg_replace('/\r?\n$/D', '', substr($body, $start)), false];

                return;
            }

            $content = substr($body, $start, $next - $start);

            yield [substr($body, $offset, $split - $offset), str_ends_with($content, "\r") ? substr($content, 0, -1) : $content, true];
        }
    }

    /**
     * The value of the first header of a name in the headers of a part, as PHP reads it: a line
     * that starts with a space or has no `:` continues the value before it, and the space at the
     * start of a value goes.
     */
    private function header(string $headers, string $name): string
    {
        $entries = [];

        foreach (preg_split('/\r?\n/', $headers) ?: [] as $line) {
            $colon = ctype_space($line[0] ?? '') ? false : strpos($line, ':');

            if ($colon !== false) {
                $entries[] = [substr($line, 0, $colon), ltrim(substr($line, $colon + 1), " \t\n\r\v\f")];
            } elseif ($entries !== []) {
                $entries[array_key_last($entries)][1] .= $line;
            }
        }

        foreach ($entries as [$key, $value]) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    /**
     * The value of a parameter of a `Content-Disposition` header as PHP reads it: a pair ends at a
     * `;` outside quotes, the last pair of a key counts, and a quoted value takes `\\` and `\"`.
     */
    private function parameter(string $disposition, string $key): ?string
    {
        $value = null;
        $length = strlen($disposition);
        $start = 0;

        for ($i = 0; $i <= $length; $i++) {
            $char = $disposition[$i] ?? ';';

            if ($char === '"' || $char === "'") {
                for ($i++; $i < $length && $disposition[$i] !== $char; $i++) {
                    $i += $disposition[$i] === '\\' && ($disposition[$i + 1] ?? '') === $char ? 1 : 0;
                }

                $i = min($i, $length - 1);
            } elseif ($char === ';') {
                $pair = explode('=', ltrim(substr($disposition, $start, $i - $start)), 2);
                $value = count($pair) === 2 && strcasecmp($pair[0], $key) === 0 ? $this->word(ltrim($pair[1])) : $value;
                $start = $i + 1;
            }
        }

        return $value;
    }

    /**
     * A value as `php_ap_getword_conf()` reads it: in quotes up to the first quote without a `\`
     * before it, otherwise up to a space.
     */
    private function word(string $value): string
    {
        $quote = in_array($value[0] ?? '', ['"', "'"], true) ? $value[0] : '';
        $end = 1;

        while ($quote !== '' && ($end = strpos($value, $quote, $end)) !== false && $value[$end - 1] === '\\') {
            $end++;
        }

        $value = $quote === '' ? substr($value, 0, strcspn($value, " \t\n\r\v\f")) : substr($value, 1, $end === false ? null : $end - 1);
        $word = '';

        for ($i = 0; $i < strlen($value) && ($quote === '' || $value[$i] !== $quote); $i++) {
            $i += $value[$i] === '\\' && in_array($value[$i + 1] ?? '', ['\\', $quote === '' ? '\\' : $quote], true) ? 1 : 0;
            $word .= $value[$i];
        }

        return $word;
    }

    private function upload(string $filename, string $type, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cdp-upload-');
        file_put_contents($path, $content);

        return new UploadedFile($path, $filename, $type === '' ? null : $type, null, true);
    }

    /**
     * Whether `Request::createFromGlobals()` of the installed Symfony reads the body of PUT, PATCH,
     * DELETE and QUERY with `request_parse_body()`, as 7.4 and later do.
     */
    private function parsesBody(): bool
    {
        if (self::$parsesBody === null) {
            $method = new ReflectionMethod(SymfonyRequest::class, 'createFromGlobals');
            $lines = array_slice((array) file((string) $method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
            self::$parsesBody = str_contains(implode('', $lines), 'request_parse_body(');
        }

        return self::$parsesBody;
    }
}
