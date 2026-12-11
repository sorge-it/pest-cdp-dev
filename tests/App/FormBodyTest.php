<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use SorgeIt\PestPluginBrowserCdp\Drivers\FormBody;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Each file as the app gets it: its name, its type, its error and its content.
 *
 * @param  array<array-key, mixed>  $files
 * @return array<array-key, mixed>
 */
function receivedFiles(array $files): array
{
    return array_map(static fn (mixed $file): mixed => match (true) {
        $file instanceof SymfonyUploadedFile => [$file->getClientOriginalName(), $file->getClientMimeType(), $file->getError(), $file->getError() === UPLOAD_ERR_OK ? (string) file_get_contents($file->getPathname()) : null],
        is_array($file) => receivedFiles($file),
        default => $file,
    }, $files);
}

it('gives the app the fields and files of each body as PHP gives them under php -S', function (string $type, string $body): void {
    $context = stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: '.$type, 'content' => $body, 'ignore_errors' => true]]);
    // PHP prints the warning of a garbled body before the script runs.
    $php = unserialize((string) strstr((string) file_get_contents(site().'/form.php', false, $context), 'a:2:{s:6:"fields"'), ['allowed_classes' => false]);

    [$fields, $files, $uploads] = new FormBody()->read('POST', $type, $body);
    $request = Request::create('http://127.0.0.1/', 'POST', $fields, [], $files);
    $received = ['fields' => $request->request->all(), 'files' => receivedFiles($request->files->all())];
    array_map(static fn (UploadedFile $upload): bool => unlink($upload->getPathname()), $uploads);

    expect($received)->toBe($php);
})->with([
    'basic' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'boundary prefix in content' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nx\r\n--BX\r\ny\r\n--B--\r\n"],
    'dot space name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a.b c\"\r\n\r\n1\r\n--B--\r\n"],
    'empty value field' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n\r\n--B--\r\n"],
    'escaped quote name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\\\"b\"\r\n\r\n1\r\n--B--\r\n"],
    'file no name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; filename=\"a.txt\"\r\n\r\n1\r\n--B--\r\n"],
    'file path name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"C:\\\\dir\\\\a.txt\"\r\nContent-Type: text/plain\r\n\r\nxyz\r\n--B--\r\n"],
    'file then field mixed' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a[]\"; filename=\"a.txt\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"a[]\"\r\n\r\n2\r\n--B--\r\n"],
    'file unbalanced' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f[x\"; filename=\"a.txt\"\r\n\r\nxyz\r\n--B--\r\n"],
    'file unix path' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"/etc/passwd\"\r\n\r\nxyz\r\n--B--\r\n"],
    'filename star' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f\"; filename*=UTF-8''a%20b.txt\r\n\r\nxyz\r\n--B--\r\n"],
    'header folding' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data;\r\n name=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'invalid utf8 name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"\xff\"\r\n\r\n1\r\n--B--\r\n"],
    'lf only' => ['multipart/form-data; boundary=B', "--B\nContent-Disposition: form-data; name=\"a\"\n\n1\n--B--\n"],
    'lowercase header' => ['multipart/form-data; boundary=B', "--B\r\ncontent-disposition: form-data; name=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'name twice' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\"; name=\"b\"\r\n\r\n1\r\n--B--\r\n"],
    'nested brackets' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a[b][c]\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"a[b][]\"\r\n\r\n2\r\n--B--\r\n"],
    'no name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n2\r\n--B--\r\n"],
    'numeric key files' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f[0]\"; filename=\"a.txt\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"f[x]\"; filename=\"b.txt\"\r\n\r\n2\r\n--B--\r\n"],
    'preamble' => ['multipart/form-data; boundary=B', "junk\r\n--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'semicolon in quotes' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a;b\"\r\n\r\n1\r\n--B--\r\n"],
    'single quote name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name='x y'\r\n\r\n1\r\n--B--\r\n"],
    'space before colon' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition : form-data; name=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'trailing crlf content' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n\r\n--B--\r\n"],
    'two same file' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.txt\"\r\n\r\n1\r\n--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"b.txt\"\r\n\r\n2\r\n--B--\r\n"],
    'type params' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"a.csv\"\r\nContent-Type:  text/csv ; charset=utf-8\r\n\r\n1\r\n--B--\r\n"],
    'unbalanced field' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=\"a[b\"\r\n\r\n1\r\n--B--\r\n"],
    'unquoted name' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; name=a\r\n\r\n1\r\n--B--\r\n"],
    'uppercase name key' => ['multipart/form-data; boundary=B', "--B\r\nContent-Disposition: form-data; NAME=\"a\"\r\n\r\n1\r\n--B--\r\n"],
    'badpct' => ['application/x-www-form-urlencoded', 'a=%E2%82&b=%zz'],
    'brackets' => ['application/x-www-form-urlencoded', 'a[=1&b]=2&c[d=3'],
    'dots' => ['application/x-www-form-urlencoded', 'a.b=1&c d=2&e[f.g]=3'],
    'empties' => ['application/x-www-form-urlencoded', '&&a=1&&'],
    'mixed' => ['application/x-www-form-urlencoded', 'a=1&a[]=2'],
    'noname' => ['application/x-www-form-urlencoded', '=1&a'],
    'plus nul' => ['application/x-www-form-urlencoded', 'x+y=a+b&z=%00q'],
]);
