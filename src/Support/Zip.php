<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use DeflateContext;
use RuntimeException;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SplFileInfo;
use SplFileObject;

/**
 * A ZIP archive, each entry compressed with deflate through zlib, so a trace needs no extension
 * `zip`. Each entry streams from its file into the archive, so neither stays in memory. From 65,535
 * entries or 4 GiB, the archive takes the fields of ZIP64, as yazl of Playwright does.
 *
 * @internal
 */
final class Zip
{
    private const int CHUNK = 1 << 20;

    /**
     * The value of a field of four bytes that stands for a field of ZIP64, and of a field of two.
     */
    private const int WIDE = 0xFFFFFFFF;

    private const int WIDE_COUNT = 0xFFFF;

    /**
     * From which size or offset a field of ZIP64 holds it. A test lowers it to write ZIP64 without
     * gigabytes.
     */
    private static int $limit = self::WIDE;

    /**
     * Writes the entries, in their order, into the empty file.
     *
     * @param  array<string, SplFileInfo>  $entries  the file of each entry by its name; a file that is open already, such as a `SplTempFileObject`, is read from its start
     *
     * @throws RuntimeException when a file cannot be read or the archive cannot be written
     */
    public static function write(SplFileObject $zip, array $entries): void
    {
        // The time of MS-DOS of each entry: the seconds in steps of two, the year from 1980.
        $now = getdate();
        $time = $now['hours'] << 11 | $now['minutes'] << 5 | intdiv($now['seconds'], 2);
        $date = max(0, $now['year'] - 1980) << 9 | $now['mon'] << 5 | $now['mday'];
        $central = '';

        foreach ($entries as $name => $entry) {
            $source = $entry instanceof SplFileObject ? $entry : $entry->openFile('rb');
            $offset = (int) $zip->ftell();
            // A file that deflate may grow past the limit gets the sizes of ZIP64 in its local
            // header; deflate adds at most 5 bytes in each block of 16 KB.
            $length = (int) $source->fstat()['size'];
            $large = $length + ($length >> 10) + 64 >= self::$limit;
            $extra = $large ? pack('vvPP', 1, 16, 0, 0) : '';
            self::put($zip, pack('VvvvvvVVVvv', 0x04034B50, $large ? 45 : 20, 0, 8, $time, $date, 0, $large ? self::WIDE : 0, $large ? self::WIDE : 0, strlen($name), strlen($extra)).$name.$extra);
            [$crc, $compressed, $size] = self::deflate($source, $zip);
            $end = (int) $zip->ftell();
            // The CRC-32 and the sizes, known once the entry is written.
            $zip->fseek($offset + 14);
            self::put($zip, $large ? pack('V', $crc) : pack('VVV', $crc, $compressed, $size));

            if ($large) {
                $zip->fseek($offset + 34 + strlen($name));
                self::put($zip, pack('PP', $size, $compressed));
            }

            $zip->fseek($end);
            // The central record says what the local header says: with ZIP64, both sizes.
            $wide = [...($large ? [$size, $compressed] : []), ...($offset >= self::$limit ? [$offset] : [])];
            $extra = $wide === [] ? '' : pack('vv', 1, 8 * count($wide)).pack('P*', ...$wide);
            $version = $wide === [] ? 20 : 45;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, $version, $version, 0, 8, $time, $date, $crc, $large ? self::WIDE : $compressed, $large ? self::WIDE : $size, strlen($name), strlen($extra), 0, 0, 0, 0, self::field($offset)).$name.$extra;
        }

        $count = count($entries);
        $start = (int) $zip->ftell();
        self::put($zip, $central);

        if ($count >= self::WIDE_COUNT || $start >= self::$limit || strlen($central) >= self::$limit) {
            // The end of the central directory of ZIP64, and where it is.
            $record = (int) $zip->ftell();
            self::put($zip, pack('VPvvVVPPPP', 0x06064B50, 44, 45, 45, 0, 0, $count, $count, strlen($central), $start).pack('VVPV', 0x07064B50, 0, $record, 1));
        }

        $entriesField = min($count, self::WIDE_COUNT);
        self::put($zip, pack('VvvvvVVv', 0x06054B50, 0, 0, $entriesField, $entriesField, self::field(strlen($central)), self::field($start), 0));
    }

    /**
     * The value in a field of four bytes, or the mark of its field of ZIP64.
     */
    private static function field(int $value): int
    {
        return $value >= self::$limit ? self::WIDE : $value;
    }

    /**
     * Writes all the bytes, or fails.
     */
    private static function put(SplFileObject $zip, string $bytes): int
    {
        if (Quietly::run(static fn (): int|false => $zip->fwrite($bytes)) !== strlen($bytes)) {
            throw new RuntimeException(sprintf('%d bytes could not be written to %s.', strlen($bytes), $zip->getPathname()));
        }

        return strlen($bytes);
    }

    /**
     * Deflates the file into the archive in chunks.
     *
     * @return array{int, int, int} the CRC-32, the compressed size and the size
     */
    private static function deflate(SplFileObject $source, SplFileObject $zip): array
    {
        $source->rewind();
        $deflate = deflate_init(ZLIB_ENCODING_RAW);
        assert($deflate instanceof DeflateContext);
        $crc = hash_init('crc32b');
        $compressed = 0;
        $size = 0;

        while (! $source->eof()) {
            $chunk = Quietly::run(static fn (): string|false => $source->fread(self::CHUNK));

            if ($chunk === false) {
                throw new RuntimeException(sprintf('%s could not be read.', $source->getPathname()));
            }

            hash_update($crc, $chunk);
            $size += strlen($chunk);
            $compressed += self::put($zip, (string) deflate_add($deflate, $chunk, ZLIB_NO_FLUSH));
        }

        $compressed += self::put($zip, (string) deflate_add($deflate, '', ZLIB_FINISH));

        return [(int) hexdec(hash_final($crc)), $compressed, $size];
    }
}
