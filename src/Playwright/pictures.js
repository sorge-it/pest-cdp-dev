// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the canvas of the browser decodes the pictures; see THIRD-PARTY-NOTICES.md.

// For `PictureTab` of PHP: reads WebP, and counts the different pixels of two pictures as the
// comparator `ssim-cie94` of Playwright.
(function startPictures() {
    const VARIANCE_RADIUS = 1;
    const SSIM_RADIUS = 15;
    const DYNAMIC_RANGE = 255;
    // The checkerboard around a picture, as wide as the largest radius.
    const EVEN = [255, 0, 255];
    const ODD = [0, 255, 0];

    const bitmapOf = async (data) => createImageBitmap(new Blob([Uint8Array.from(atob(data), (byte) => byte.charCodeAt(0))]), { premultiplyAlpha: 'none', colorSpaceConversion: 'none' });

    // The picture in the top left of a larger size, as `padImageToSize()`.
    const canvasOf = (bitmap, width, height) => {
        const canvas = new OffscreenCanvas(width, height);
        canvas.getContext('2d', { willReadFrequently: true }).drawImage(bitmap, 0, 0);

        return canvas;
    };

    const blendWithWhite = (value, alpha) => 255 + (value - 255) * alpha;

    // The red, the green and the blue of the picture, as `ImageChannel.intoRGB()`.
    const channelsOf = (bitmap, width, height) => {
        const { data } = canvasOf(bitmap, width, height).getContext('2d').getImageData(0, 0, width, height);
        const outerWidth = width + 2 * SSIM_RADIUS;
        const outerHeight = height + 2 * SSIM_RADIUS;

        return [0, 1, 2].map((channel) => {
            const values = new Uint8Array(outerWidth * outerHeight);

            for (let y = 0; y < outerHeight; ++y) {
                for (let x = 0; x < outerWidth; ++x) {
                    const isInside = y >= SSIM_RADIUS && y < outerHeight - SSIM_RADIUS && x >= SSIM_RADIUS && x < outerWidth - SSIM_RADIUS;
                    const at = ((y - SSIM_RADIUS) * width + (x - SSIM_RADIUS)) * 4;
                    values[y * outerWidth + x] = isInside ? blendWithWhite(data[at + channel], data[at + 3] / 255) : ((y + x) % 2 === 0 ? EVEN : ODD)[channel];
                }
            }

            return values;
        });
    };

    const toLab = (rgb) => {
        const [red, green, blue] = rgb.map((value) => (value / 255 > 0.04045 ? ((value / 255 + 0.055) / 1.055) ** 2.4 : value / 255 / 12.92));
        const [x, y, z] = [
            (red * 0.4124 + green * 0.3576 + blue * 0.1805) / 0.950489,
            red * 0.2126 + green * 0.7152 + blue * 0.0722,
            (red * 0.0193 + green * 0.1192 + blue * 0.9505) / 1.08884,
        ].map((value) => (value > (6 / 29) ** 3 ? value ** (1 / 3) : value / 3 / (6 / 29) ** 2 + 4 / 29));

        return [116 * y - 16, 500 * (x - y), 200 * (y - z)];
    };

    // The difference that a person sees, after CIE94: below 1 there is none.
    const deltaE94 = (first, second) => {
        const [l1, a1, b1] = toLab(first);
        const [l2, a2, b2] = toLab(second);
        const c1 = Math.hypot(a1, b1);
        const deltaC = c1 - Math.hypot(a2, b2);
        const deltaH = Math.sqrt(Math.max(0, (a1 - a2) ** 2 + (b1 - b2) ** 2 - deltaC ** 2));

        return Math.hypot(l1 - l2, deltaC / (1 + 0.045 * c1), deltaH / (1 + 0.015 * c1));
    };

    // The means and the variances of any rectangle of two channels, as `FastStats`: each sum holds
    // the values above and to the left.
    const statsOf = (first, second, width, height) => {
        const sums = (value) => {
            const sum = new Float64Array(width * height);

            for (let y = 0; y < height; ++y) {
                for (let x = 0; x < width; ++x) {
                    const at = y * width + x;
                    sum[at] = value(at) + (y > 0 ? sum[at - width] : 0) + (x > 0 ? sum[at - 1] : 0) - (x > 0 && y > 0 ? sum[at - width - 1] : 0);
                }
            }

            return ({ x1, y1, x2, y2 }) => sum[y2 * width + x2] - (y1 > 0 ? sum[(y1 - 1) * width + x2] : 0) - (x1 > 0 ? sum[y2 * width + x1 - 1] : 0) + (x1 > 0 && y1 > 0 ? sum[(y1 - 1) * width + x1 - 1] : 0);
        };
        const [sum1, sum2] = [sums((at) => first[at]), sums((at) => second[at])];
        const [square1, square2] = [sums((at) => first[at] ** 2), sums((at) => second[at] ** 2)];
        const product = sums((at) => first[at] * second[at]);
        const variance = (square, sum) => (box) => (square(box) - sum(box) ** 2 / box.count) / box.count;
        const [variance1, variance2] = [variance(square1, sum1), variance(square2, sum2)];

        return {
            variance1,
            variance2,
            ssim: (box) => {
                const [mean1, mean2] = [sum1(box) / box.count, sum2(box) / box.count];
                const covariance = (product(box) - (sum1(box) * sum2(box)) / box.count) / box.count;
                const [c1, c2] = [(0.01 * DYNAMIC_RANGE) ** 2, (0.03 * DYNAMIC_RANGE) ** 2];

                return ((2 * mean1 * mean2 + c1) * (2 * covariance + c2)) / (mean1 ** 2 + mean2 ** 2 + c1) / (variance1(box) + variance2(box) + c2);
            },
        };
    };

    // As `compare()` of Playwright, without its picture of the differences.
    const count = async (actual, expected) => {
        const bitmaps = await Promise.all([actual, expected].map(bitmapOf));
        const [width, height] = ['width', 'height'].map((side) => Math.max(...bitmaps.map((bitmap) => bitmap[side])));
        const [first, second] = bitmaps.map((bitmap) => channelsOf(bitmap, width, height));
        const [outerWidth, outerHeight] = [width + 2 * SSIM_RADIUS, height + 2 * SSIM_RADIUS];
        const sum = (values) => values.reduce((total, value) => total + value, 0);
        const box = (x, y, radius) => ({ x1: x - radius, y1: y - radius, x2: x + radius, y2: y + radius, count: (2 * radius + 1) ** 2 });
        let stats = null;
        let different = 0;

        for (let y = SSIM_RADIUS; y < outerHeight - SSIM_RADIUS; ++y) {
            for (let x = SSIM_RADIUS; x < outerWidth - SSIM_RADIUS; ++x) {
                const at = y * outerWidth + x;

                if (first.every((values, channel) => values[at] === second[channel][at]) || deltaE94(first.map((values) => values[at]), second.map((values) => values[at])) <= 1) {
                    continue;
                }

                stats ??= first.map((values, channel) => statsOf(values, second[channel], outerWidth, outerHeight));
                const near = box(x, y, VARIANCE_RADIUS);
                // A pixel in a square of one colour is no anti-aliasing.
                const isFlat = sum(stats.map(({ variance1 }) => variance1(near))) === 0 || sum(stats.map(({ variance2 }) => variance2(near))) === 0;

                if (isFlat || sum(stats.map(({ ssim }) => ssim(box(x, y, SSIM_RADIUS)))) / 3 < 0.99) {
                    ++different;
                }
            }
        }

        return different;
    };

    globalThis.helper = {
        count: ({ actual, expected }) => count(actual, expected),
        png: async ({ data }) => {
            const bitmap = await bitmapOf(data);
            const bytes = new Uint8Array(await (await canvasOf(bitmap, bitmap.width, bitmap.height).convertToBlob({ type: 'image/png' })).arrayBuffer());
            let binary = '';

            for (let index = 0; index < bytes.length; index += 0x8000) {
                binary += String.fromCharCode(...bytes.subarray(index, index + 0x8000));
            }

            return btoa(binary);
        },
    };
})
