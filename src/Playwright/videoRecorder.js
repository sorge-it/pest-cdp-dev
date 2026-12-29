// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: the encoder of the browser and a writer of WebM in place of ffmpeg; see THIRD-PARTY-NOTICES.md.

// The video of a page, as `VideoRecorder` of Playwright, for `VideoRecorder` of PHP: takes the
// pictures of the screencast in a tab of its own, and gives the file at the end.
(function startVideoRecorder({ width, height, framesPerSecond }) {
    // VP9 with 8 bits, at a level that takes a picture of 4K.
    const CODEC = 'vp09.00.51.08';
    // The most frames between two whole ones, as `kf_max_dist` of libvpx.
    const KEY_FRAMES = 128;
    // The bytes of the file that one message brings to PHP.
    const PART = 3 * 1_024 * 1_024;

    const canvas = new OffscreenCanvas(width, height);
    const context = canvas.getContext('2d', { alpha: false, willReadFrequently: true });
    const chunks = [];
    const encoder = new VideoEncoder({
        output: (chunk) => {
            const data = new Uint8Array(chunk.byteLength);
            chunk.copyTo(data);
            chunks.push({ data, isKey: chunk.type === 'key', time: Math.round(chunk.timestamp / 1_000) });
        },
        error: (error) => {
            failure ??= error;
        },
    });
    let failure = null;
    let start = null;
    let count = 0;
    let file = null;
    let steps = Promise.resolve();

    // As Playwright: the bitrate grows with the pixels of a second, from that of 800 by 450 at 25 frames.
    const scale = Math.max(1, (width * height * framesPerSecond) / (800 * 450 * 25));
    encoder.configure({ codec: CODEC, width, height, framerate: framesPerSecond, bitrate: Math.round(scale * 1_000) * 1_000, latencyMode: 'realtime' });

    const encode = async () => {
        const frame = new VideoFrame(canvas, { timestamp: Math.round((count * 1_000_000) / framesPerSecond) });
        encoder.encode(frame, { keyFrame: count % KEY_FRAMES === 0 });
        frame.close();
        count++;

        // A picture that stays for a long time gives many frames at once.
        if (encoder.encodeQueueSize > 30) {
            await new Promise((resolve) => encoder.addEventListener('dequeue', resolve, { once: true }));
        }
    };

    // The last picture stays until the time, at a constant rate as `-r` of ffmpeg.
    const fill = async (time) => {
        while (failure === null && count < Math.round(((time - start) * framesPerSecond) / 1_000)) {
            await encode();
        }
    };

    // As `pad` and `crop` of ffmpeg: from the left and the top, on gray.
    const draw = (picture, background) => {
        context.fillStyle = background;
        context.fillRect(0, 0, width, height);

        if (picture !== null) {
            context.drawImage(picture, 0, 0);
            picture.close();
        }
    };

    const write = async (data, time) => {
        const picture = await createImageBitmap(new Blob([Uint8Array.from(atob(data), (byte) => byte.charCodeAt(0))], { type: 'image/jpeg' }));
        start ??= time;
        await fill(time);
        draw(picture, '#808080');
    };

    // The elements of EBML, as `ebml.ts`: the id, the size and the content.
    const integer = (value, length = Math.max(1, Math.ceil(Math.log2(value + 1) / 8))) => Uint8Array.from({ length }, (_, index) => Math.floor(value / 256 ** (length - 1 - index)) % 256);
    const text = (value) => new TextEncoder().encode(value);
    const double = (value) => new Uint8Array(new Float64Array([value]).buffer).reverse();
    const element = (id, ...content) => {
        const parts = content.flat();
        const size = integer(parts.reduce((sum, part) => sum + part.length, 0), 8);
        size[0] = 1;

        return [integer(id), size, ...parts];
    };
    const lengthOf = (parts) => parts.reduce((sum, part) => sum + part.length, 0);

    const clusters = () => {
        const groups = [];

        for (const chunk of chunks) {
            // The time of a block in its cluster has 16 bits.
            if (chunk.isKey || groups.length === 0 || chunk.time - groups.at(-1)[0].time > 30_000) {
                groups.push([]);
            }

            groups.at(-1).push(chunk);
        }

        return groups.map((group) => ({
            isKey: group[0].isKey,
            time: group[0].time,
            parts: element(0x1f43b675, element(0xe7, integer(group[0].time)), group.map(({ data, isKey, time }) => element(0xa3, Uint8Array.of(0x81, ...integer(time - group[0].time, 2), isKey ? 0x80 : 0), data)).flat()),
        }));
    };

    const webm = () => {
        const media = clusters();
        const info = element(0x1549a966, element(0x2ad7b1, integer(1_000_000)), element(0x4d80, text('pest-plugin-browser-cdp')), element(0x5741, text('pest-plugin-browser-cdp')), element(0x4489, double((count * 1_000) / framesPerSecond)));
        const tracks = element(0x1654ae6b, element(0xae, element(0xd7, integer(1)), element(0x73c5, integer(1)), element(0x83, integer(1)), element(0x9c, integer(0)), element(0x86, text('V_VP9')), element(0x23e383, integer(Math.round(1_000_000_000 / framesPerSecond))), element(0xe0, element(0xb0, integer(width)), element(0xba, integer(height)))));
        // Each position has 8 bytes, so the size of the cues does not depend on them.
        const cues = (first) => {
            let position = first;

            return element(0x1c53bb6b, media.flatMap(({ isKey, time, parts }) => {
                const point = element(0xbb, element(0xb3, integer(time)), element(0xb7, element(0xf7, integer(1)), element(0xf1, integer(position, 8))));
                position += lengthOf(parts);

                return isKey ? point : [];
            }));
        };
        const head = [...info, ...tracks];

        return new Blob([
            ...element(0x1a45dfa3, element(0x4286, integer(1)), element(0x42f7, integer(1)), element(0x42f2, integer(4)), element(0x42f3, integer(8)), element(0x4282, text('webm')), element(0x4287, integer(4)), element(0x4285, integer(2))),
            ...element(0x18538067, head, cues(lengthOf(head) + lengthOf(cues(0))), media.flatMap(({ parts }) => parts)),
        ]);
    };

    const next = (step) => {
        steps = steps.then(step).catch((error) => {
            failure ??= error;
        });
    };

    globalThis.helper = {
        write: ({ data, time }) => next(() => write(data, time)),
        // Gives the bytes of the file. As Playwright, a page without a picture gives a white video.
        finish: async ({ time }) => {
            next(async () => {
                if (start === null) {
                    start = time - 1_000;
                    draw(null, '#ffffff');
                }

                await fill(time);
                await encode();
                await encoder.flush();
                file = webm();
            });
            await steps;

            if (failure !== null) {
                throw failure;
            }

            return file.size;
        },
        read: async ({ offset }) => {
            const bytes = new Uint8Array(await file.slice(offset, offset + PART).arrayBuffer());
            let binary = '';

            for (let index = 0; index < bytes.length; index += 0x8000) {
                binary += String.fromCharCode(...bytes.subarray(index, index + 0x8000));
            }

            return btoa(binary);
        },
    };
})
