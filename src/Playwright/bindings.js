// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript; see THIRD-PARTY-NOTICES.md.

// `BindingsController`: the functions of a document that the test answers, for `Bindings` of PHP.
// Makes them once, and gives them.
(serialize, revive) => {
    // `JavaScriptSerializer::REVIVE` reads it, for a function in an argument.
    const property = '__playwright__binding__controller__';

    if (globalThis[property]) {
        return globalThis[property];
    }

    const send = globalThis.__playwright__binding__;
    const stringify = JSON.stringify;
    const bindings = new Map();
    let last = 0;
    const controller = {
        addBinding(name, noGlobal) {
            bindings.set(name, new Map());

            if (!noGlobal) {
                globalThis[name] = (...values) => controller.callBinding(name, ...values);
            }
        },

        callBinding(name, ...values) {
            const calls = bindings.get(name);

            if (!calls) {
                throw new Error(`binding "${name}" has been removed`);
            }

            const seq = ++last;

            return new Promise((resolve, reject) => {
                calls.set(seq, { resolve, reject });
                send(stringify({ name, seq, args: values.map((value) => serialize(value)) }));
            });
        },

        removeBinding(name) {
            bindings.delete(name);
            delete globalThis[name];
        },

        // The answer goes as an object: a promise or an object with `then()` stays what it is.
        deliver({ name, seq, value, isError }, ...handles) {
            const call = bindings.get(name)?.get(seq);
            bindings.get(name)?.delete(seq);
            call?.[isError ? 'reject' : 'resolve'](revive(value, handles));
        },
    };
    globalThis[property] = controller;

    return controller;
}
