// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript; see THIRD-PARTY-NOTICES.md.

// The storage of one origin of the storage state, as `restore()` of `storageScript.ts`: the
// service workers go, then IndexedDB, `localStorage` and OPFS take the state, or lose what they have
// when it is null. Gives the message of a failure, or null.
async (originState) => {
    const typedArrays = {
        i8: Int8Array, ui8: Uint8Array, ui8c: Uint8ClampedArray, i16: Int16Array, ui16: Uint16Array,
        i32: Int32Array, ui32: Uint32Array, f32: Float32Array, f64: Float64Array,
        bi64: BigInt64Array, bui64: BigUint64Array,
    };
    const fromBase64 = (base64, Type) => {
        const binary = atob(base64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return new Type(bytes.buffer);
    };
    const specials = { undefined: undefined, null: null, NaN: NaN, Infinity: Infinity, '-Infinity': -Infinity, '-0': -0 };

    // As `parseEvaluationResultValue()`, without handles and functions.
    const parse = (value, refs = new Map()) => {
        if (typeof value !== 'object' || value === null) {
            return value;
        }
        if ('ref' in value) return refs.get(value.ref);
        if ('v' in value) return specials[value.v];
        if ('d' in value) return new Date(value.d);
        if ('u' in value) return new URL(value.u);
        if ('bi' in value) return BigInt(value.bi);
        if ('e' in value) {
            const error = new Error(value.e.m);
            error.name = value.e.n;
            error.stack = value.e.s;
            return error;
        }
        if ('r' in value) return new RegExp(value.r.p, value.r.f);
        if ('a' in value) {
            const result = [];
            refs.set(value.id, result);
            for (const item of value.a) result.push(parse(item, refs));
            return result;
        }
        if ('o' in value) {
            const result = {};
            refs.set(value.id, result);
            for (const { k, v } of value.o) {
                if (k !== '__proto__') result[k] = parse(v, refs);
            }
            return result;
        }
        if ('m' in value) {
            const result = new Map();
            refs.set(value.id, result);
            for (const { k, v } of value.m) result.set(parse(k, refs), parse(v, refs));
            return result;
        }
        if ('s' in value) {
            const result = new Set();
            refs.set(value.id, result);
            for (const item of value.s) result.add(parse(item, refs));
            return result;
        }
        if ('ta' in value) return fromBase64(value.ta.b, typedArrays[value.ta.k]);
        if ('ab' in value) return fromBase64(value.ab.b, Uint8Array).buffer;
        return value;
    };

    const request = (idbRequest) => new Promise((resolve, reject) => {
        idbRequest.addEventListener('success', () => resolve(idbRequest.result));
        idbRequest.addEventListener('error', () => reject(idbRequest.error));
    });

    const entries = async (directory) => {
        const result = [];
        for await (const entry of directory.entries()) result.push(entry);
        return result;
    };

    const restoreDB = async (dbInfo) => {
        const openRequest = indexedDB.open(dbInfo.name, dbInfo.version);
        openRequest.addEventListener('upgradeneeded', () => {
            const db = openRequest.result;
            for (const store of dbInfo.stores) {
                const objectStore = db.createObjectStore(store.name, { autoIncrement: store.autoIncrement, keyPath: store.keyPathArray ?? store.keyPath });
                for (const index of store.indexes) {
                    objectStore.createIndex(index.name, index.keyPathArray ?? index.keyPath, { unique: index.unique, multiEntry: index.multiEntry });
                }
            }
        });

        const db = await request(openRequest);
        try {
            if (db.objectStoreNames.length === 0) return;
            const transaction = db.transaction(db.objectStoreNames, 'readwrite');
            await Promise.all(dbInfo.stores.map((store) => {
                const objectStore = transaction.objectStore(store.name);
                return Promise.all(store.records.map((record) => request(objectStore.add(
                    'value' in record ? record.value : parse(record.valueEncoded),
                    'key' in record ? record.key : parse(record.keyEncoded),
                ))));
            }));
        } finally {
            db.close();
        }
    };

    const restoreOPFS = async () => {
        let root;
        try {
            root = await navigator.storage.getDirectory();
        } catch (error) {
            // Without OPFS, there is nothing to clear: only entries to restore fail.
            if (originState?.opfs === undefined) return;
            throw error;
        }

        await Promise.all((await entries(root)).map(([name]) => root.removeEntry(name, { recursive: true })));

        for (const entry of originState?.opfs ?? []) {
            const parts = entry.path.split('/');
            let directory = root;
            for (const part of parts.slice(0, -1)) {
                directory = await directory.getDirectoryHandle(part, { create: true });
            }

            const name = parts[parts.length - 1];
            if (entry.type === 'directory') {
                await directory.getDirectoryHandle(name, { create: true });
                continue;
            }
            // As in Playwright, a file without `base64` reads `undefined`, which the data URL refuses.
            const blob = await (await fetch(`data:application/octet-stream;base64,${entry.base64 ?? undefined}`)).blob();
            const writable = await (await directory.getFileHandle(name, { create: true })).createWritable();
            await writable.write(blob);
            await writable.close();
        }
    };

    const registrations = navigator.serviceWorker ? await navigator.serviceWorker.getRegistrations() : [];
    await Promise.all(registrations.map(async (registration) => {
        // A worker that stalled in its script would hold the unregister for long, so it is not awaited.
        if (!registration.installing && !registration.waiting && !registration.active) {
            registration.unregister().catch(() => {});
        } else {
            await registration.unregister().catch(() => {});
        }
    }));

    try {
        for (const db of await indexedDB.databases()) {
            // Chrome calls back on a timer, which is slow: the delete is not awaited.
            if (db.name) indexedDB.deleteDatabase(db.name);
        }
        await Promise.all((originState?.indexedDB ?? []).map((dbInfo) => restoreDB(dbInfo)));
    } catch (error) {
        return 'Unable to restore IndexedDB: ' + error.message;
    }

    sessionStorage.clear();
    localStorage.clear();
    for (const { name, value } of originState?.localStorage ?? []) localStorage.setItem(name, value);

    try {
        await restoreOPFS();
    } catch (error) {
        return 'Unable to restore OPFS: ' + error.message;
    }

    return null;
}
