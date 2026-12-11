<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

require __DIR__.'/../../../vendor/autoload.php';

// What PHP itself reads from the body of the request, as the app gets it from Symfony: the oracle
// of the body parser of the app server.
$request = Request::createFromGlobals();

echo serialize(['fields' => $request->request->all(), 'files' => uploads($request->files->all())]);

/**
 * @param  array<array-key, mixed>  $files
 * @return array<array-key, mixed>
 */
function uploads(array $files): array
{
    return array_map(static fn (mixed $file): mixed => match (true) {
        $file instanceof UploadedFile => [$file->getClientOriginalName(), $file->getClientMimeType(), $file->getError(), $file->getError() === UPLOAD_ERR_OK ? (string) file_get_contents($file->getPathname()) : null],
        is_array($file) => uploads($file),
        default => $file,
    }, $files);
}
