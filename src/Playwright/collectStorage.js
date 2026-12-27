// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript; see THIRD-PARTY-NOTICES.md.

// The storage of the origin of the page, as `collect()` of `storageScript.ts`: `localStorage`, and
// when asked IndexedDB and OPFS. Gives the message of a failure instead.
async (withDatabases, withFiles) => {
    const typedArrays = {
        i8: Int8Array, ui8: Uint8Array, ui8c: Uint8ClampedArray, i16: Int16Array, ui16: Uint16Array,
        i32: Int32Array, ui32: Uint32Array, f32: Float32Array, f64: Float64Array,
        bi64: BigInt64Array, bui64: BigUint64Array,
    };
    const toBase64 = (bytes) => btoa(Array.from(bytes, (byte) => String.fromCharCode(byte)).join(''));

    const request = (idbRequest) => new Promise((resolve, reject) => {
        idbRequest.addEventListener('success', () => resolve(idbRequest.result));
        idbRequest.addEventListener('error', () => reject(idbRequest.error));
    });

    // Whether JSON carries the value as it is: as `_trySerialize()`, by the values inside it. An
    // object without names, or with those of a list, does not count: PHP reads it as an array.
    const isTrivial = (value) => value === null
        || Array.isArray(value)
        || (value.constructor === Object && (Object.keys(value)[0] ?? '0') !== '0')
        || ['string', 'boolean'].includes(typeof value)
        || (typeof value === 'number' && Number.isFinite(value));

    // As `serializeAsCallArgument()`, for the values that a database can hold.
    const serialize = (root) => {
        const visited = new Map();
        let trivial = true;

        const encode = (value) => {
            trivial &&= value !== undefined && isTrivial(value);

            if (value === undefined) return { v: 'undefined' };
            if (value === null) return { v: 'null' };
            if (typeof value === 'number' && (!Number.isFinite(value) || Object.is(value, -0))) {
                return { v: Object.is(value, -0) ? '-0' : String(value) };
            }
            if (typeof value === 'bigint') return { bi: value.toString() };
            if (typeof value !== 'object') return value;
            if (value instanceof Error) return { e: { n: value.name, m: value.message, s: value.stack } };
            if (value instanceof Date) return { d: value.toJSON() };
            if (value instanceof RegExp) return { r: { p: value.source, f: value.flags } };
            if (value instanceof ArrayBuffer) return { ab: { b: toBase64(new Uint8Array(value)) } };

            const typed = Object.entries(typedArrays).find(([, Type]) => value instanceof Type);
            if (typed) return { ta: { b: toBase64(new Uint8Array(value.buffer, value.byteOffset, value.byteLength)), k: typed[0] } };

            if (visited.has(value)) {
                // JSON has no object that is in itself.
                trivial = false;

                return { ref: visited.get(value) };
            }
            const id = visited.size + 1;
            visited.set(value, id);

            if (value instanceof Map) return { m: Array.from(value, ([k, v]) => ({ k: encode(k), v: encode(v) })), id };
            if (value instanceof Set) return { s: Array.from(value, encode), id };
            if (Array.isArray(value)) return { a: Array.from(value, encode), id };

            const names = Object.keys(value);
            // An object of the browser, such as a `DOMRect`, has no names of its own.
            if (names.length === 0 && typeof value.toJSON === 'function') return encode(value.toJSON());

            return { o: names.map((k) => ({ k, v: encode(value[k]) })), id };
        };

        const encoded = encode(root);

        return trivial ? { value: root } : { encoded };
    };

    const keyPaths = ({ keyPath }) => (Array.isArray(keyPath) ? { keyPathArray: keyPath } : typeof keyPath === 'string' ? { keyPath } : {});

    const collectStore = async (objectStore) => {
        const records = (await request(objectStore.getAllKeys())).map(async (idbKey) => {
            const record = {};
            if (objectStore.keyPath === null) {
                const { value, encoded } = serialize(idbKey);
                Object.assign(record, encoded === undefined ? { key: value } : { keyEncoded: encoded });
            }
            const { value, encoded } = serialize(await request(objectStore.get(idbKey)));

            return Object.assign(record, encoded === undefined ? { value } : { valueEncoded: encoded });
        });

        return {
            name: objectStore.name,
            records: await Promise.all(records),
            indexes: [...objectStore.indexNames].map((name) => objectStore.index(name)).map((index) => ({
                name: index.name, ...keyPaths(index), multiEntry: index.multiEntry, unique: index.unique,
            })),
            autoIncrement: objectStore.autoIncrement,
            ...keyPaths(objectStore),
        };
    };

    const collectDatabase = async ({ name, version }) => {
        if (!name) throw new Error('Database name is empty');

        const db = await request(indexedDB.open(name));
        try {
            if (db.objectStoreNames.length === 0) return { name, version, stores: [] };
            const transaction = db.transaction(db.objectStoreNames, 'readonly');

            return { name, version, stores: await Promise.all([...db.objectStoreNames].map((store) => collectStore(transaction.objectStore(store)))) };
        } finally {
            db.close();
        }
    };

    const collectFiles = async (directory, parent) => {
        const entries = [];
        for await (const entry of directory.entries()) entries.push(entry);
        entries.sort(([a], [b]) => (a < b ? -1 : 1));

        return (await Promise.all(entries.map(async ([name, handle]) => {
            const path = parent + name;
            if (handle.kind === 'directory') return [{ path, type: 'directory' }, ...await collectFiles(handle, `${path}/`)];

            return [{ path, type: 'file', base64: toBase64(new Uint8Array(await (await handle.getFile()).arrayBuffer())) }];
        }))).flat();
    };

    const storage = { localStorage: Object.keys(localStorage).map((name) => ({ name, value: localStorage.getItem(name) })) };

    if (withDatabases) {
        try {
            storage.indexedDB = await Promise.all((await indexedDB.databases()).map(collectDatabase));
        } catch (error) {
            return 'Unable to serialize IndexedDB: ' + error.message;
        }
    }

    if (withFiles) {
        try {
            storage.opfs = await collectFiles(await navigator.storage.getDirectory(), '');
        } catch (error) {
            return 'Unable to serialize OPFS: ' + error.message;
        }
    }

    return storage;
}
