// The pairs of tests/Fixtures/screenshots and what Playwright 1.65.1 says about each. Run once:
// docker run --rm -v "$PWD:/src" -w /src node:24-alpine sh -c 'npm i --prefix /tmp/pw
// playwright-core@1.65.1 && node tests/Tools/screenshot-pairs.mjs /tmp/pw'

import { Buffer } from 'node:buffer';
import console from 'node:console';
import { createHash } from 'node:crypto';
import { mkdirSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import process from 'node:process';
import { crc32, deflateSync } from 'node:zlib';

const require = createRequire(join(process.argv[2] ?? '.', 'package.json'));
const { utils } = require('playwright-core/lib/coreBundle');
const { PNG } = require('playwright-core/lib/utilsBundle');
const { version } = require('playwright-core/package.json');

if (version !== '1.65.1') {
    throw new Error(`playwright-core ${version} is installed, not 1.65.1`);
}

const directory = 'tests/Fixtures/screenshots';
const compare = utils.getComparator('image/png');

// The options of 5.3.0 that the validator of 1.65.1 keeps, and the same with no pixel allowed.
const OPTIONS = { threshold: 0.3, maxDiffPixels: 300, maxDiffPixelRatio: 0.01 };
const STRICT = { threshold: 0.3, maxDiffPixels: 0, maxDiffPixelRatio: 0 };

const SIGNATURE = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const CHANNELS = { 0: 1, 2: 3, 3: 1, 4: 2, 6: 4 };

// The passes of Adam7: the first column and row of each, and the steps between them.
const PASSES = [
    [0, 0, 8, 8],
    [4, 0, 8, 8],
    [0, 4, 4, 8],
    [2, 0, 4, 4],
    [0, 2, 2, 4],
    [1, 0, 2, 2],
    [0, 1, 1, 2],
];

const chunk = (type, data = Buffer.alloc(0)) => {
    const head = Buffer.alloc(8);
    head.writeUInt32BE(data.length, 0);
    head.write(type, 4, 'latin1');
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(Buffer.concat([head.subarray(4), data])), 0);

    return Buffer.concat([head, data, crc]);
};

const ihdr = (width, height, depth, colorType, interlace = 0, compression = 0, filter = 0) => {
    const data = Buffer.alloc(13);
    data.writeUInt32BE(width, 0);
    data.writeUInt32BE(height, 4);
    data.set([depth, colorType, compression, filter, interlace], 8);

    return chunk('IHDR', data);
};

// The bytes of one row: 16-bit samples big-endian, smaller ones packed from the high bit.
const packRow = (samples, depth) => {
    if (depth === 16) {
        const row = Buffer.alloc(samples.length * 2);
        samples.forEach((sample, index) => row.writeUInt16BE(sample, index * 2));

        return row;
    }

    const row = Buffer.alloc(Math.ceil((samples.length * depth) / 8));
    samples.forEach((sample, index) => {
        const bit = index * depth;
        row[bit >> 3] |= sample << (8 - depth - (bit & 7));
    });

    return row;
};

const paeth = (left, up, upLeft) => {
    const estimate = left + up - upLeft;
    const toLeft = Math.abs(estimate - left);
    const toUp = Math.abs(estimate - up);
    const toUpLeft = Math.abs(estimate - upLeft);

    return toLeft <= toUp && toLeft <= toUpLeft ? left : toUp <= toUpLeft ? up : upLeft;
};

const filterRow = (type, row, previous, step) => {
    const out = Buffer.alloc(row.length + 1);
    out[0] = type;

    for (let index = 0; index < row.length; index++) {
        const left = index >= step ? row[index - step] : 0;
        const up = previous ? previous[index] : 0;
        const upLeft = previous && index >= step ? previous[index - step] : 0;
        const predictor = [0, left, up, (left + up) >> 1, paeth(left, up, upLeft)][type];
        out[index + 1] = (row[index] - predictor) & 0xff;
    }

    return out;
};

// A PNG of the samples of each pixel, or of its index in the palette. The rows take the five
// filters in turn, so each file holds each filter.
const encode = ({ width, height, colorType, depth, sample, interlace = 0, palette, trns, gama, text, split, filters }) => {
    const channels = CHANNELS[colorType];
    const step = depth === 16 ? channels * 2 : depth === 8 ? channels : 1;
    const raw = [];
    let rows = 0;
    const passes = interlace ? PASSES : [[0, 0, 1, 1]];

    for (const [x0, y0, dx, dy] of passes) {
        let previous = null;

        for (let y = y0; y < height; y += dy) {
            const samples = [];

            for (let x = x0; x < width; x += dx) {
                samples.push(...sample(x, y));
            }

            if (samples.length === 0) {
                continue;
            }

            const row = packRow(samples, depth);
            raw.push(filterRow(filters ? filters(rows) : rows % 5, row, previous, step));
            previous = row;
            rows++;
        }
    }

    const data = deflateSync(Buffer.concat(raw));
    const idat = [];

    for (let start = 0; start < data.length; start += split ?? data.length) {
        idat.push(chunk('IDAT', data.subarray(start, start + (split ?? data.length))));
    }

    return Buffer.concat([
        SIGNATURE,
        ihdr(width, height, depth, colorType, interlace),
        ...(gama ? [chunk('gAMA', Buffer.from([0, 0, 0xb1, 0x8f]))] : []),
        ...(palette ? [chunk('PLTE', Buffer.from(palette.flat()))] : []),
        ...(trns ? [chunk('tRNS', Buffer.from(trns))] : []),
        ...idat,
        ...(text ? [chunk('tEXt', Buffer.from(`Comment\0${text}`, 'latin1'))] : []),
        chunk('IEND'),
    ]);
};

const rgba = (width, height, pixel, extra = {}) => encode({ width, height, colorType: 6, depth: 8, sample: pixel, ...extra });

const decode = (buffer) => PNG.sync.read(buffer);

const fromDecoded = (image, change) => rgba(image.width, image.height, (x, y) => {
    const at = (y * image.width + x) * 4;
    const pixel = [...image.data.subarray(at, at + 4)];

    return change(x, y, pixel) ?? pixel;
});

const sha256 = (buffer) => createHash('sha256').update(buffer).digest('hex');

const result = (actual, expected, options) => {
    try {
        const outcome = compare(actual, expected, options);

        return outcome === null ? { message: null, diff: null } : { message: outcome.errorMessage, diff: sha256(decode(outcome.diff).data) };
    } catch (error) {
        return { error: error.message };
    }
};

const files = {};
const pairs = [];

const file = (name, buffer) => {
    files[`${name}.png`] = buffer;

    return `${name}.png`;
};

const pair = (name, expected, actual, why) => {
    pairs.push({ name, why, expected, actual });
};

const pattern = (x, y) => [(x * 37 + y * 11) & 0xff, (x * 5 + y * 23 + 60) & 0xff, x < y ? 200 : 40, 255];

// Same pixels, other bytes, as the test of 5.3.0 adds a text chunk.
const plain = file('plain', rgba(60, 40, pattern));
pair('same bytes', plain, plain, 'the same file');
pair('same pixels, other bytes', plain, file('plain-text', rgba(60, 40, pattern, { text: 'other bytes', filters: () => 0 })), 'a tEXt chunk and other filters');

// 200 × 200: the 1 % would be 400, so 300 is the limit.
const grey = (x, y) => [180 + ((x + y) % 3), 180, 180, 255];
const dots = (count, size, colour) => (x, y) => (y % 4 === 0 && x % 4 === 0 && (y / 4) * Math.ceil(size / 4) + x / 4 < count ? colour : grey(x, y));
const wide = file('grey-200', rgba(200, 200, grey));
pair('300 pixels', wide, file('dots-300', rgba(200, 200, dots(300, 200, [20, 20, 200, 255]))), 'as many pixels as maxDiffPixels');
pair('301 pixels', wide, file('dots-301', rgba(200, 200, dots(301, 200, [20, 20, 200, 255]))), 'one pixel over maxDiffPixels');

// 50 × 50: 1 % of 2500 is 25, under 300.
const small = file('grey-50', rgba(50, 50, grey));
pair('1 percent', small, file('dots-25', rgba(50, 50, dots(25, 50, [200, 20, 20, 255]))), 'as many pixels as maxDiffPixelRatio');
pair('1 percent and 1 pixel', small, file('dots-26', rgba(50, 50, dots(26, 50, [200, 20, 20, 255]))), 'one pixel over maxDiffPixelRatio');

// On a grey of 128, a step of 79 in each channel stays under the threshold 0.3; 80 does not.
const level = () => [128, 128, 128, 255];
const steps = (x, y) => {
    const index = y % 5 === 0 && x % 5 === 0 ? (y / 5) * 10 + x / 5 : -1;

    return index >= 0 && index < 30 ? [207, 207, 207, 255] : index >= 30 && index < 60 ? [208, 208, 208, 255] : level();
};
pair('threshold', file('level-50', rgba(50, 50, level)), file('steps-50', rgba(50, 50, steps)), 'a colour distance just under and just over 0.3');

// A circle with soft edges: moved by part of a pixel, its edges are anti-aliasing.
const circle = (cx, cy, radius) => (x, y) => {
    let inside = 0;

    for (let sy = 0; sy < 4; sy++) {
        for (let sx = 0; sx < 4; sx++) {
            inside += Math.hypot(x + (sx + 0.5) / 4 - cx, y + (sy + 0.5) / 4 - cy) <= radius ? 1 : 0;
        }
    }

    const value = Math.round(255 - (inside * 255) / 16);

    return [value, value, value, 255];
};
pair('anti-aliasing', file('circle', rgba(60, 60, circle(30, 30, 20))), file('circle-moved', rgba(60, 60, circle(30.5, 30.25, 20))), 'soft edges that move');
pair('a real change', file('circle-small', rgba(60, 60, circle(30, 30, 18))), file('circle-large', rgba(60, 60, circle(30, 30, 24))), 'a larger circle');

// The padding of another size is transparent black, which the comparator takes as white.
pair('other height', file('white-40x30', rgba(40, 30, () => [255, 255, 255, 255])), file('white-40x31', rgba(40, 31, () => [255, 255, 255, 255])), 'one more white row');
pair('other size', file('pattern-40x30', rgba(40, 30, pattern)), file('pattern-44x33', rgba(44, 33, pattern)), 'more columns and rows of colour');
pair('other size, swapped', 'pattern-44x33.png', 'pattern-40x30.png', 'fewer columns and rows of colour');

const glass = (shift) => (x, y) => [200, (x * 9) & 0xff, 40, ((x + y) * 6 + shift) & 0xff];
pair('alpha', file('glass', rgba(40, 40, glass(0))), file('glass-shifted', rgba(40, 40, glass(90))), 'other opacity');

const kinds = {
    'grey-1': { colorType: 0, depth: 1, sample: (x, y) => [(x ^ y) & 1] },
    'grey-2': { colorType: 0, depth: 2, sample: (x, y) => [(x + y) & 3] },
    'grey-4': { colorType: 0, depth: 4, sample: (x, y) => [(x * 3 + y) & 15] },
    'grey-8': { colorType: 0, depth: 8, sample: (x, y) => [(x * 13 + y * 7) & 0xff] },
    'grey-16': { colorType: 0, depth: 16, sample: (x, y) => [(x * 4099 + y * 257 + 128) & 0xffff] },
    'grey-2-trns': { colorType: 0, depth: 2, sample: (x, y) => [(x + y) & 3], trns: [0, 2] },
    'grey-8-trns': { colorType: 0, depth: 8, sample: (x, y) => [(x * 13 + y * 7) & 0xff], trns: [0, 13] },
    'grey-16-trns': { colorType: 0, depth: 16, sample: (x, y) => [x === y ? 0x1234 : (x * 4099 + y * 257 + 128) & 0xffff], trns: [0x12, 0x34] },
    'grey-alpha-8': { colorType: 4, depth: 8, sample: (x, y) => [(x * 13) & 0xff, (y * 21) & 0xff] },
    'grey-alpha-16': { colorType: 4, depth: 16, sample: (x, y) => [(x * 3001) & 0xffff, (y * 5003 + 127) & 0xffff] },
    'rgb-8': { colorType: 2, depth: 8, sample: (x, y) => pattern(x, y).slice(0, 3) },
    'rgb-8-trns': { colorType: 2, depth: 8, sample: (x, y) => pattern(x, y).slice(0, 3), trns: [0, 37, 0, 65, 0, 40] },
    'rgb-16': { colorType: 2, depth: 16, sample: (x, y) => [(x * 4099) & 0xffff, (y * 3001 + 255) & 0xffff, ((x + y) * 999) & 0xffff] },
    'rgb-16-trns': { colorType: 2, depth: 16, sample: (x, y) => (x === 2 ? [1, 2, 3] : [(x * 4099) & 0xffff, (y * 3001 + 255) & 0xffff, ((x + y) * 999) & 0xffff]), trns: [0, 1, 0, 2, 0, 3] },
    'rgba-16': { colorType: 6, depth: 16, sample: (x, y) => [(x * 4099) & 0xffff, (y * 3001) & 0xffff, 40000, ((x + y) * 2999 + 300) & 0xffff] },
    'palette-1': { colorType: 3, depth: 1, sample: (x, y) => [((x >> 2) ^ y) & 1], palette: [[10, 20, 30], [240, 200, 100]] },
    'palette-2': { colorType: 3, depth: 2, sample: (x, y) => [(x + y * 2) & 3], palette: [[255, 0, 0], [0, 255, 0], [0, 0, 255], [250, 250, 250]] },
    'palette-4': { colorType: 3, depth: 4, sample: (x, y) => [(x * y) % 11], palette: Array.from({ length: 11 }, (_, index) => [index * 23, 255 - index * 20, (index * 71) & 0xff]) },
    'palette-8': { colorType: 3, depth: 8, sample: (x, y) => [(x * 7 + y * 3) % 200], palette: Array.from({ length: 200 }, (_, index) => [index, (index * 3) & 0xff, (index * 7) & 0xff]) },
    'palette-8-trns': { colorType: 3, depth: 8, sample: (x, y) => [(x + y) % 6], palette: Array.from({ length: 6 }, (_, index) => [index * 40, 100, 200]), trns: [0, 128, 255] },
};

// Interlace for a part of the kinds covers each pass and each depth.
const INTERLACED = ['grey-1', 'grey-4', 'grey-16-trns', 'grey-alpha-8', 'rgb-16', 'rgba-16', 'palette-2', 'palette-8-trns'];

// Each kind against the same picture, changed and saved as RGBA, both ways round.
for (const [kind, settings] of Object.entries(kinds)) {
    for (const [suffix, size] of [['', { width: 23, height: 17 }], ['-interlaced', { width: 13, height: 11, interlace: 1 }]]) {
        if (suffix !== '' && !INTERLACED.includes(kind)) {
            continue;
        }

        const name = kind + suffix;
        const buffer = encode({ ...settings, ...size, gama: kind === 'rgb-8', split: kind === 'grey-8' ? 37 : undefined });
        const changed = fromDecoded(decode(buffer), (x, y, [r, g, b, a]) => ((x * 7 + y * 3) % 9 === 0 ? [255 - r, g, (b + 90) & 0xff, a] : null));
        pair(name, file(name, buffer), file(`${name}-changed`, changed), `a PNG of the kind ${name}`);
        pair(`${name}, swapped`, `${name}-changed.png`, `${name}.png`, `a PNG of the kind ${name} as the actual picture`);
    }
}

pair('3 × 2, interlaced', file('tiny-interlaced', encode({ width: 3, height: 2, colorType: 6, depth: 8, interlace: 1, sample: (x, y) => [x * 80, y * 80, 7, 255] })), file('tiny', rgba(3, 2, (x, y) => [x * 80, y * 90, 7, 255])), 'an interlaced picture with empty passes');

// Snapshots that do not decode, against a picture that does.
const good = file('good', rgba(4, 4, pattern));
const valid = Buffer.from(files[good]);
const broken = (name, buffer, why) => pair(name, file(`broken-${name.replace(/[^a-z0-9]+/g, '-')}`, buffer), good, why);
const head = (width, height, depth, colorType, interlace, compression, filter) => Buffer.concat([SIGNATURE, ihdr(width, height, depth, colorType, interlace, compression, filter)]);
const idatOf = (rows) => chunk('IDAT', deflateSync(Buffer.from(rows)));
const iend = chunk('IEND');
const withoutCrc = (buffer) => buffer.subarray(0, buffer.length - 4);
const flipped = (at) => {
    const copy = Buffer.from(valid);
    copy[at < 0 ? copy.length + at : at] ^= 0xff;

    return copy;
};

broken('not a png', Buffer.from('iVBORw0KGgo= is base64, not a PNG'), 'a text');
broken('short', SIGNATURE.subarray(0, 4), 'half the signature');
broken('signature only', SIGNATURE, 'nothing after the signature');
broken('truncated', valid.subarray(0, valid.length - 20), 'the end missing');
broken('trailing bytes', Buffer.concat([valid, Buffer.from('more')]), 'bytes after IEND');
broken('crc of ihdr', flipped(29), 'a wrong CRC of IHDR, with chunks after it');
broken('crc of iend', flipped(-1), 'a wrong CRC of IEND, the last bytes');
broken('crc of an ancillary chunk', Buffer.concat([head(4, 4, 8, 6), withoutCrc(chunk('teXt', Buffer.from('x'))), Buffer.from([1, 2, 3, 4]), valid.subarray(33)]), 'a wrong CRC of a chunk that the reader skips');
broken('no ihdr', Buffer.concat([SIGNATURE, withoutCrc(iend)]), 'IEND first, at the end');
broken('no ihdr, then more', Buffer.concat([SIGNATURE, iend]), 'IEND first, then its CRC');
broken('bit depth', withoutCrc(head(4, 4, 3, 0)), 'a bit depth of 3');
broken('colour type', withoutCrc(head(4, 4, 8, 5)), 'the colour type 5');
broken('compression', withoutCrc(head(4, 4, 8, 6, 0, 1)), 'the compression method 1');
broken('filter method', withoutCrc(head(4, 4, 8, 6, 0, 0, 1)), 'the filter method 1');
broken('interlace method', withoutCrc(head(4, 4, 8, 6, 2)), 'the interlace method 2');
broken('critical chunk', Buffer.concat([head(4, 4, 8, 6), chunk('ABCD').subarray(0, 8)]), 'an unknown critical chunk');
broken('no palette', Buffer.concat([head(1, 1, 8, 3), idatOf([0, 0]), iend]), 'a palette picture without PLTE');
broken('trns before plte', Buffer.concat([head(1, 1, 8, 3), withoutCrc(chunk('tRNS', Buffer.from([0])))]), 'tRNS before PLTE');
broken('trns too long', Buffer.concat([head(1, 1, 8, 3), chunk('PLTE', Buffer.from([1, 2, 3])), withoutCrc(chunk('tRNS', Buffer.from([0, 0])))]), 'more alpha values than colours');
broken('index outside the palette', Buffer.concat([head(2, 1, 8, 3), chunk('PLTE', Buffer.from([1, 2, 3])), idatOf([0, 0, 1]), iend]), 'the index 1 of a palette of one colour');
broken('filter type', Buffer.concat([head(1, 1, 8, 0), idatOf([7, 0]), iend]), 'the filter type 7');
// Only interlaced: pngjs on Node 24 reads a short stream of a plain picture beyond its end.
broken('rows missing', Buffer.concat([head(1, 2, 8, 0, 1), idatOf([0, 9]), iend]), 'one row of two');
broken('rows over', Buffer.concat([head(1, 1, 8, 0, 1), idatOf([0, 9, 0, 9]), iend]), 'a row more');
broken('no data', Buffer.concat([head(1, 1, 8, 0, 1), idatOf([]), iend]), 'an empty stream');

rmSync(directory, { recursive: true, force: true });
mkdirSync(directory, { recursive: true });

for (const [name, buffer] of Object.entries(files)) {
    writeFileSync(join(directory, name), buffer);
}

const read = (name) => Buffer.from(files[name]);
const entries = pairs.map(({ name, why, expected, actual }) => ({
    name,
    why,
    expected,
    actual,
    options: result(read(actual), read(expected), OPTIONS),
    strict: result(read(actual), read(expected), STRICT),
}));

// Each file as pngjs reads it: the size and the SHA-256 of its RGBA, or the error.
const decoded = Object.fromEntries(Object.keys(files).map((name) => {
    try {
        const image = decode(read(name));

        return [name, { width: image.width, height: image.height, data: sha256(image.data) }];
    } catch (error) {
        return [name, { error: error.message }];
    }
}));

writeFileSync(join(directory, 'pairs.json'), JSON.stringify({ playwright: version, options: OPTIONS, strict: STRICT, pairs: entries, decoded }, null, 4) + '\n');
console.log(`${entries.length} pairs, ${readdirSync(directory).length - 1} files`);
