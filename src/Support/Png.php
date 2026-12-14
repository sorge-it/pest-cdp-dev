<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2015 Luke Page & Original Contributors
// SPDX-FileCopyrightText: 2012 Kuba Niegowski
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT
// Changed: ported from JavaScript to PHP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Support;

use DeflateContext;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use UnexpectedValueException;

/**
 * Reads each kind of PNG into RGBA of 8 bits as `PNG.sync.read()` of pngjs 7.0.0, which Playwright
 * uses, with its messages, and writes RGBA as its `PNG.sync.write()`.
 *
 * @phpstan-type Image array{width: int, height: int, data: string}
 * @phpstan-type Header array{width: int, height: int, depth: int, colorType: int, interlace: bool}
 *
 * @internal
 */
final class Png
{
    public const string SIGNATURE = "\x89PNG\r\n\x1a\n";

    /**
     * The samples of a pixel of each colour type.
     */
    private const array CHANNELS = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];

    /**
     * The chunks that pngjs reads and checks the CRC of; it skips each other ancillary chunk.
     */
    private const array KNOWN = ['IHDR', 'IEND', 'IDAT', 'PLTE', 'tRNS', 'gAMA'];

    /**
     * The passes of Adam7: the first column and row of each, and the steps between them.
     */
    private const array PASSES = [[0, 0, 8, 8], [4, 0, 8, 8], [0, 4, 4, 8], [2, 0, 4, 4], [0, 2, 2, 4], [1, 0, 2, 2], [0, 1, 1, 2]];

    private int $offset = 0;

    private function __construct(private string $bytes) {}

    /**
     * @return Image
     *
     * @throws UnexpectedValueException with the message of pngjs
     */
    public static function read(string $png): array
    {
        return new self($png)->decode();
    }

    /**
     * RGBA of 8 bits as a PNG, as `PNG.sync.write()` of pngjs writes it with its defaults: one IDAT,
     * deflated at level 9 with the strategy RLE. Each row has the filter None, where pngjs tries
     * each filter.
     *
     * @param  Image  $image
     */
    public static function write(array $image): string
    {
        $row = $image['width'] * 4;
        $rows = [];

        for ($y = 0; $y < $image['height']; $y++) {
            $rows[] = "\0".substr($image['data'], $y * $row, $row);
        }

        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9, 'strategy' => ZLIB_RLE]);
        assert($deflate instanceof DeflateContext);
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return self::SIGNATURE
            .$chunk('IHDR', pack('NNC5', $image['width'], $image['height'], 8, 6, 0, 0, 0))
            .$chunk('IDAT', (string) deflate_add($deflate, implode('', $rows), ZLIB_FINISH))
            .$chunk('IEND', '');
    }

    /**
     * The width, the height and the inflated bytes of a pixel that IHDR names, before any check;
     * zeros without IHDR first.
     *
     * @return array{int, int, float}
     */
    public static function size(string $png): array
    {
        if (substr($png, 12, 4) !== 'IHDR') {
            return [0, 0, 0.0];
        }

        /** @var array{width: int, height: int, depth: int, colorType: int} $header */
        $header = unpack('Nwidth/Nheight/Cdepth/CcolorType', str_pad(substr($png, 16, 10), 10, "\0"));

        return [$header['width'], $header['height'], (self::CHANNELS[$header['colorType']] ?? 4) * min($header['depth'], 16) / 8];
    }

    /**
     * A CRC as the signed number that pngjs names.
     */
    private function signed(int $crc): int
    {
        return $crc > 0x7FFFFFFF ? $crc - 0x100000000 : $crc;
    }

    /**
     * @return array<array-key, int>
     */
    private function unpack(string $format, string $bytes): array
    {
        /** @var array<array-key, int> $values each format reads integers */
        $values = (array) unpack($format, $bytes);

        return $values;
    }

    /**
     * @return Image
     */
    private function decode(): array
    {
        if ($this->take(8) !== self::SIGNATURE) {
            $this->fail('Invalid file signature');
        }

        $header = null;
        // As pngjs: the colour type is 0 until IHDR.
        $colorType = 0;
        $palette = [];
        $transparent = null;
        $data = '';

        do {
            $length = $this->unpack('N', $this->take(4))[1];
            $type = $this->take(4);

            if ($header === null && $type !== 'IHDR') {
                $this->fail('Expected IHDR on beggining');
            }

            if (! in_array($type, self::KNOWN, true)) {
                // An ancillary chunk has bit 5 in its first letter, a lower case letter.
                if ((ord($type[0]) & 0x20) === 0) {
                    $this->fail('Unsupported critical chunk type '.$type);
                }

                $this->take($length + 4);

                continue;
            }

            $content = $type === 'IDAT' ? $this->takeUpTo($length) : $this->take($length);

            if ($type === 'IHDR') {
                $header = $this->header($content);
                $colorType = $header['colorType'];
            } elseif ($type === 'PLTE') {
                foreach (str_split(substr($content, 0, intdiv(strlen($content), 3) * 3), 3) as $colour) {
                    $palette[] = [...array_values($this->unpack('C3', $colour)), 0xFF];
                }
            } elseif ($type === 'tRNS') {
                [$palette, $transparent] = $this->transparency($content, $colorType, $palette);
            } elseif ($type === 'IDAT') {
                if ($colorType === 3 && $palette === []) {
                    throw new UnexpectedValueException('Expected palette not found');
                }

                $data .= $content;
            }

            $crc = $this->unpack('N', $this->take(4))[1];

            if ($crc !== crc32($type.$content)) {
                $this->fail(sprintf('Crc error - %d - %d', $this->signed($crc), $this->signed(crc32($type.$content))));
            }
        } while ($type !== 'IEND');

        if ($this->left() > 0) {
            throw new UnexpectedValueException('unrecognised content at end of stream');
        }

        /** @var Header $header the first chunk is IHDR */
        return $this->pixels($header, $data, $palette, $transparent);
    }

    /**
     * @return Header
     */
    private function header(string $content): array
    {
        ['width' => $width, 'height' => $height, 'depth' => $depth, 'colorType' => $colorType, 'compression' => $compression, 'filter' => $filter, 'interlace' => $interlace]
            = $this->unpack('Nwidth/Nheight/Cdepth/CcolorType/Ccompression/Cfilter/Cinterlace', str_pad($content, 13, "\0"));

        match (true) {
            ! in_array($depth, [1, 2, 4, 8, 16], true) => $this->fail('Unsupported bit depth '.$depth),
            ! isset(self::CHANNELS[$colorType]) => $this->fail('Unsupported color type'),
            $compression !== 0 => $this->fail('Unsupported compression method'),
            $filter !== 0 => $this->fail('Unsupported filter method'),
            $interlace > 1 => $this->fail('Unsupported interlace method'),
            default => null,
        };

        return ['width' => $width, 'height' => $height, 'depth' => $depth, 'colorType' => $colorType, 'interlace' => $interlace === 1];
    }

    /**
     * The alpha of each colour of the palette, or the one colour of a grey or RGB picture that is
     * transparent, as its samples.
     *
     * @param  array<int, array<int, int>>  $palette
     * @return array{array<int, array<int, int>>, list<int>|null}
     */
    private function transparency(string $content, int $colorType, array $palette): array
    {
        if ($colorType === 3) {
            if ($palette === []) {
                $this->fail('Transparency chunk must be after palette');
            }

            if (strlen($content) > count($palette)) {
                $this->fail('More transparent colors than palette size');
            }

            foreach ($this->unpack('C*', $content) as $index => $alpha) {
                $palette[$index - 1][3] = $alpha;
            }
        }

        $samples = array_values($this->unpack('n3', str_pad($content, 6, "\0")));

        return [$palette, match ($colorType) {
            0 => [$samples[0]],
            2 => $samples,
            default => null,
        }];
    }

    /**
     * The RGBA of the picture: inflated, unfiltered, each pixel from its samples, the palette or
     * the transparent colour, and scaled to 8 bits.
     *
     * @param  Header  $header
     * @param  array<int, array<int, int>>  $palette
     * @param  list<int>|null  $transparent
     * @return Image
     */
    private function pixels(array $header, string $data, array $palette, ?array $transparent): array
    {
        ['width' => $width, 'height' => $height, 'depth' => $depth, 'colorType' => $colorType, 'interlace' => $interlace] = $header;
        $inflated = Quietly::run(static fn (): string|false => gzuncompress($data));

        if ($inflated === false) {
            throw new UnexpectedValueException('The image data of the PNG is not a whole zlib stream.');
        }

        $channels = self::CHANNELS[$colorType];
        $rowBytes = static fn (int $columns): int => intdiv($columns * $channels * $depth + 7, 8);

        if (! $interlace) {
            // As pngjs on Node 24: a stream short of the picture reads as zero bytes; one longer
            // ends at the size of the picture.
            $size = ($rowBytes($width) + 1) * $height;
            $inflated = substr(str_pad($inflated, $size, "\0"), 0, $size);
        }

        if ($inflated === '') {
            throw new UnexpectedValueException('bad png - invalid inflate data response');
        }

        $this->bytes = $inflated;
        $this->offset = 0;
        $step = match ($depth) {
            8 => $channels,
            16 => $channels * 2,
            default => 1,
        };
        $images = [];

        foreach ($interlace ? self::PASSES : [[0, 0, 1, 1]] as [$x0, $y0, $dx, $dy]) {
            $columns = intdiv($width - $x0 + $dx - 1, $dx);
            $rows = intdiv($height - $y0 + $dy - 1, $dy);

            if ($columns > 0 && $rows > 0) {
                $images[] = [$x0, $y0, $dx, $dy, $columns, $this->unfilter($rows, $rowBytes($columns), $step)];
            }
        }

        if ($this->left() > 0) {
            throw new UnexpectedValueException('unrecognised content at end of stream');
        }

        // RGBA and RGB of 8 bits without a transparent colour, as a whole: what Chrome writes.
        if (! $interlace && $depth === 8 && $transparent === null && in_array($colorType, [2, 6], true)) {
            $rows = $images[0][5];

            return ['width' => $width, 'height' => $height, 'data' => $colorType === 6
                ? implode('', $rows)
                : implode('', array_map(static fn (string $row): string => implode("\xFF", str_split($row, 3))."\xFF", $rows))];
        }

        $rgba = str_repeat("\0", $width * $height * 4);

        foreach ($images as [$x0, $y0, $dx, $dy, $columns, $rows]) {
            foreach ($rows as $y => $row) {
                $this->place($rgba, $this->samples($row, $depth), $columns, $colorType, $depth, $palette, $transparent, ($width * ($y0 + $y * $dy) + $x0) * 4, $dx * 4);
            }
        }

        return ['width' => $width, 'height' => $height, 'data' => $rgba];
    }

    /**
     * The rows of one pass without their filters, each reversed as pngjs does.
     *
     * @param  int  $step  the bytes from a byte to the same byte of the pixel before, or 1 below 8 bits
     * @return list<string>
     */
    private function unfilter(int $rows, int $bytes, int $step): array
    {
        $previous = array_fill(0, $bytes, 0);
        $unfiltered = [];

        for ($y = 0; $y < $rows; $y++) {
            $line = $this->take($bytes + 1);
            $filter = ord($line[0]);
            $raw = array_values($this->unpack('C*', substr($line, 1)));
            $out = [];

            if ($filter === 0) {
                $out = $raw;
            } elseif ($filter === 1) {
                for ($x = 0; $x < $bytes; $x++) {
                    $out[] = ($raw[$x] + ($x >= $step ? $out[$x - $step] : 0)) & 0xFF;
                }
            } elseif ($filter === 2) {
                for ($x = 0; $x < $bytes; $x++) {
                    $out[] = ($raw[$x] + $previous[$x]) & 0xFF;
                }
            } elseif ($filter === 3) {
                for ($x = 0; $x < $bytes; $x++) {
                    $out[] = ($raw[$x] + ((($x >= $step ? $out[$x - $step] : 0) + $previous[$x]) >> 1)) & 0xFF;
                }
            } elseif ($filter === 4) {
                for ($x = 0; $x < $bytes; $x++) {
                    $left = $x >= $step ? $out[$x - $step] : 0;
                    $up = $previous[$x];
                    $upLeft = $x >= $step ? $previous[$x - $step] : 0;
                    $toLeft = abs($up - $upLeft);
                    $toUp = abs($left - $upLeft);
                    $toUpLeft = abs($left + $up - 2 * $upLeft);
                    $out[] = ($raw[$x] + ($toLeft <= $toUp && $toLeft <= $toUpLeft ? $left : ($toUp <= $toUpLeft ? $up : $upLeft))) & 0xFF;
                }
            } else {
                throw new UnexpectedValueException('Unrecognised filter type - '.$filter);
            }

            $unfiltered[] = $filter === 0 ? substr($line, 1) : pack('C*', ...$out);
            $previous = $out;
        }

        return $unfiltered;
    }

    /**
     * The samples of a row: 16 bits big-endian, 8 bits, or fewer packed from the high bit.
     *
     * @return list<int>
     */
    private function samples(string $row, int $depth): array
    {
        if ($depth >= 8) {
            return array_values($this->unpack($depth === 16 ? 'n*' : 'C*', $row));
        }

        $samples = [];
        $mask = (1 << $depth) - 1;

        foreach ($this->unpack('C*', $row) as $byte) {
            for ($shift = 8 - $depth; $shift >= 0; $shift -= $depth) {
                $samples[] = ($byte >> $shift) & $mask;
            }
        }

        return $samples;
    }

    /**
     * Writes the pixels of a row into the RGBA, as the bitmapper and the format normaliser of
     * pngjs: an index takes its colour; another pixel is transparent black if it has the
     * transparent colour, and is scaled to 8 bits.
     *
     * @param  list<int>  $samples
     * @param  array<int, array<int, int>>  $palette
     * @param  list<int>|null  $transparent
     * @param  int  $at  the first byte of the row in the RGBA
     * @param  int  $step  the bytes from one pixel of the row to the next in the RGBA
     */
    private function place(string &$rgba, array $samples, int $columns, int $colorType, int $depth, array $palette, ?array $transparent, int $at, int $step): void
    {
        $channels = self::CHANNELS[$colorType];
        $max = (1 << $depth) - 1;

        for ($x = 0; $x < $columns; $x++) {
            $pixel = array_slice($samples, $x * $channels, $channels);
            $pixel = match ($channels) {
                1 => [$pixel[0], $pixel[0], $pixel[0], $max],
                2 => [$pixel[0], $pixel[0], $pixel[0], $pixel[1]],
                3 => [...$pixel, $max],
                default => $pixel,
            };

            if ($colorType === 3) {
                $pixel = $palette[$pixel[0]] ?? throw new UnexpectedValueException(sprintf('index %d not in palette', $pixel[0]));
            } else {
                if ($transparent !== null && array_slice($pixel, 0, count($transparent)) === $transparent) {
                    $pixel = [0, 0, 0, 0];
                }

                if ($depth !== 8) {
                    $pixel = array_map(static fn (int $value): int => (int) floor($value * 255 / $max + 0.5), $pixel);
                }
            }

            // Each value is a byte already; the mask tells the type checker.
            $rgba[$at] = chr($pixel[0] & 0xFF);
            $rgba[$at + 1] = chr($pixel[1] & 0xFF);
            $rgba[$at + 2] = chr($pixel[2] & 0xFF);
            $rgba[$at + 3] = chr($pixel[3] & 0xFF);
            $at += $step;
        }
    }

    /**
     * The bytes after the last one read.
     */
    private function left(): int
    {
        return strlen($this->bytes) - $this->offset;
    }

    /**
     * The next bytes, as the reader of pngjs gives them: it waits for each read in full.
     */
    private function take(int $count): string
    {
        $left = strlen($this->bytes) - $this->offset;

        if ($left === 0 || $left < $count) {
            throw new UnexpectedValueException('There are some read requests waitng on finished stream');
        }

        $bytes = substr($this->bytes, $this->offset, $count);
        $this->offset += $count;

        return $bytes;
    }

    /**
     * The next bytes up to the count, as pngjs reads the data of IDAT, then the rest in full.
     */
    private function takeUpTo(int $count): string
    {
        $left = strlen($this->bytes) - $this->offset;
        $bytes = $this->take(min($count, max(1, $left)));

        if (strlen($bytes) < $count) {
            $this->take($count - strlen($bytes));
        }

        return $bytes;
    }

    /**
     * As the parser of pngjs: an error ends the reads, so bytes left after it are the error.
     */
    private function fail(string $message): never
    {
        throw new UnexpectedValueException($this->left() > 0 ? 'unrecognised content at end of stream' : $message);
    }
}
