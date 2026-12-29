// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

// Runs the code of a test where the page runs, as `UtilityScript.evaluate()` of Playwright, for
// `Evaluation`: once, or with `polling` until it gives a value that is true.
(serialize, revive) => {
    // A test can replace the timers of the page later.
    const requestFrame = globalThis.requestAnimationFrame?.bind(globalThis);
    const setTimer = globalThis.setTimeout.bind(globalThis);

    // As `normalizeEvaluationExpression()`: a method such as `read() {}` becomes a function.
    const normalize = (text, isFunction) => {
        let expression = text.trim();
        const parses = () => {
            try {
                return Boolean(new Function(`(${expression})`));
            } catch {
                return false;
            }
        };

        if (isFunction && !parses()) {
            expression = expression.startsWith('async ') ? `async function ${expression.slice('async '.length)}` : `function ${expression}`;

            if (!parses()) {
                throw new Error('Passed function is not well-serializable!');
            }
        }

        return /^(async)?\s*function(\s|\()/.test(expression) ? `(${expression})` : expression;
    };

    // As `_jsonValueNoThrow()`.
    const json = (value) => {
        try {
            return serialize(value);
        } catch {
            return serialize(undefined);
        }
    };

    return ({ expression, isFunction, argument, hasSubject, asJson, polling, milliseconds }, subject, ...objects) => {
        const code = normalize(expression, isFunction);
        const parameters = [...(hasSubject ? [subject] : []), typeof argument === 'string' ? globalThis.eval(argument) : revive(argument, objects)];
        const isCalled = (value) => isFunction === true || (isFunction !== false && typeof value === 'function');

        if (polling === undefined) {
            const evaluated = globalThis.eval(code);
            const value = isCalled(evaluated) ? evaluated(...parameters) : evaluated;

            if (!asJson) {
                return value;
            }

            return value && typeof value === 'object' && typeof value.then === 'function' ? (async () => json(await value))() : json(value);
        }

        return (async () => {
            const end = Date.now() + milliseconds;
            let predicate;

            while (true) {
                let value = predicate ?? globalThis.eval(code);

                if (isCalled(value)) {
                    predicate = value;
                    value = value(...parameters);
                }

                if (value) {
                    return { value: await value };
                }

                if (Date.now() >= end) {
                    return null;
                }

                await new Promise((resolve) => (polling === null ? requestFrame(resolve) : setTimer(resolve, polling)));
            }
        })();
    };
}
