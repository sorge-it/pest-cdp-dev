// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript; see THIRD-PARTY-NOTICES.md.

// The selector engines and action checks of Playwright for `Locator`, in an isolated world, or
// where the page runs for an engine of the context without `contentScript`. The chain lists levels,
// the outermost first; in each, the first selector with a match counts. `world` keeps the state
// between calls; where the page runs, it is not a global of the page. An `Element` is the `handle`:
// the match of an empty chain, or the scope of any other. A highlight calls it again by its name.
(async function engine(chain, operation, argument, strict, frameVisible = true, custom = [], isolated = true, world = globalThis, handle = null) {
    // An error of a selector, with the message of Playwright. The locator reports it as a selector
    // that is not valid; any other error of the page fails the script.
    class SelectorError extends Error {}

    const normalize = (text) => text.replace(/[\u200b\u00ad]/g, '').trim().replace(/\s+/g, ' ');
    const skipped = (node) => ['SCRIPT', 'NOSCRIPT', 'STYLE'].includes(node.nodeName)
        || (document.head !== null && document.head.contains(node));
    const texts = new Map();

    // As `elementText()` of Playwright: the text of the element and of its shadow root, and the
    // runs of text directly in it; a button of `input` has its value as text.
    const textOf = (root) => {
        let value = texts.get(root);

        if (value !== undefined) {
            return value;
        }

        value = { full: '', normalized: '', immediate: [] };

        if (!skipped(root)) {
            if (root.nodeName === 'INPUT' && ['submit', 'button', 'reset'].includes(root.type)) {
                value = { full: root.value, normalized: normalize(root.value), immediate: [root.value] };
            } else {
                let current = '';

                for (let child = root.firstChild; child; child = child.nextSibling) {
                    if (child.nodeType === Node.TEXT_NODE) {
                        value.full += child.nodeValue || '';
                        current += child.nodeValue || '';
                    } else if (child.nodeType !== Node.COMMENT_NODE) {
                        if (current) {
                            value.immediate.push(current);
                        }

                        current = '';

                        if (child.nodeType === Node.ELEMENT_NODE) {
                            value.full += textOf(child).full;
                        }
                    }
                }

                if (current) {
                    value.immediate.push(current);
                }

                if (root.shadowRoot) {
                    value.full += textOf(root.shadowRoot).full;
                }

                value.normalized = normalize(value.full);
            }
        }

        texts.set(root, value);

        return value;
    };

    const parentOf = (node) => node.parentElement ?? (node.parentNode instanceof ShadowRoot ? node.parentNode.host : null);

    // Each answer is computed once per context, as the caches of Playwright do; otherwise a
    // selector that fails on a deep page tries each chain of ancestors.
    const remember = (cache, key, node, compute) => {
        const known = cache.get(key) ?? new Map();
        cache.set(key, known);

        if (!known.has(node)) {
            known.set(node, compute());
        }

        return known.get(node);
    };

    // As `isElementVisible()` of Playwright: a box of some size, and visible by its style.
    const visible = (node) => {
        if (node.nodeType === Node.TEXT_NODE) {
            const range = document.createRange();
            range.selectNode(node);
            const box = range.getBoundingClientRect();

            return box.width > 0 && box.height > 0;
        }

        const style = getComputedStyle(node);

        if (style.display === 'contents') {
            return [...node.childNodes].some((child) => (child.nodeType === Node.ELEMENT_NODE || child.nodeType === Node.TEXT_NODE) && visible(child));
        }

        if (!node.checkVisibility() || style.visibility !== 'visible') {
            return false;
        }

        const box = node.getBoundingClientRect();

        return box.width > 0 && box.height > 0;
    };

    // As `_queryCSS` of Playwright: the matches under the root, then those in its open shadow
    // roots, one after the other; with `pierce` false, only the matches under the root.
    function* walk(root, css, pierce = true) {
        yield* root.querySelectorAll(css);

        if (!pierce) {
            return;
        }

        if (root.shadowRoot) {
            yield* walk(root.shadowRoot, css);
        }

        for (const each of root.querySelectorAll('*')) {
            if (each.shadowRoot) {
                yield* walk(each.shadowRoot, css);
            }
        }
    }

    const queryCSS = (root, css, pierce = true) => [...walk(root, css, pierce)];

    // As `elementMatchesText()` of Playwright: whether the text of the element matches, and
    // whether the text of a child or of its shadow root matches on its own.
    const matchesText = (element, matcher) => {
        if (skipped(element) || !matcher(textOf(element))) {
            return 'none';
        }

        for (let child = element.firstElementChild; child; child = child.nextElementSibling) {
            if (matcher(textOf(child))) {
                return 'selfAndChildren';
            }
        }

        return element.shadowRoot && matcher(textOf(element.shadowRoot)) ? 'selfAndChildren' : 'self';
    };

    // A string of CSS without its quotes, with each escape read: a hex code or one character.
    const unescapeCss = (text) => text.replace(/\\([0-9a-f]{1,6}\s?|[\s\S])/gi, (escape, body) => {
        if (!/^[0-9a-f]/i.test(body)) {
            return body === '\n' ? '' : body;
        }

        const code = parseInt(body, 16);

        return code === 0 || code > 0x10ffff || (code >= 0xd800 && code <= 0xdfff) ? '\ufffd' : String.fromCodePoint(code);
    });

    // As `createTextMatcher()` of Playwright: `/regex/flags`, a text in quotes as the whole text,
    // or a part of it in any case. In `internal:`, the text is JSON with `s` for the whole text or
    // `i` for a part; outside it, a quoted text matches a run of text in the element.
    const textMatcher = (selector, internal) => {
        if (selector[0] === '/' && selector.lastIndexOf('/') > 0) {
            const last = selector.lastIndexOf('/');
            const pattern = new RegExp(selector.substring(1, last), selector.substring(last + 1));

            return {
                kind: 'regex',
                matcher: (text) => {
                    pattern.lastIndex = 0;

                    return pattern.test(text.full);
                },
            };
        }

        const unquote = internal ? (text) => JSON.parse(text) : (text) => text.slice(1, -1).replace(/\\([\s\S])/g, '$1');
        let body = selector;
        let whole = false;

        if (body.length > 1 && body[0] === '"' && body.at(-1) === '"') {
            body = unquote(body);
            whole = true;
        } else if (internal && body.length > 1 && body[0] === '"' && body.at(-2) === '"' && ['i', 's'].includes(body.at(-1))) {
            whole = body.at(-1) === 's';
            body = unquote(body.slice(0, -1));
        } else if (body.length > 1 && body[0] === "'" && body.at(-1) === "'") {
            body = unquote(body);
            whole = true;
        }

        body = normalize(body);

        if (whole && internal) {
            return { kind: 'strict', matcher: (text) => text.normalized === body };
        }

        if (whole) {
            return { kind: 'strict', matcher: (text) => (!body && text.immediate.length === 0) || text.immediate.some((run) => normalize(run) === body) };
        }

        const lower = body.toLowerCase();

        return { kind: 'lax', matcher: (text) => text.normalized.toLowerCase().includes(lower) };
    };

    // As the text engine of Playwright: an element matches when its text does and none of its
    // children's does on its own; inside an element that does not match a part, nothing is
    // searched. The element of a scope is a candidate too, before the elements in it.
    const byText = (selector, root, pierce, internal) => {
        const { matcher, kind } = textMatcher(selector, internal);
        const found = [];
        let missed = null;
        const append = (element) => {
            if (kind === 'lax' && missed !== null && missed.contains(element)) {
                return;
            }

            const match = matchesText(element, matcher);

            if (match === 'none') {
                missed = element;
            }

            if (match === 'self' || (match === 'selfAndChildren' && kind === 'strict' && !internal)) {
                found.push(element);
            }
        };

        if (root.nodeType === Node.ELEMENT_NODE) {
            append(root);
        }

        for (const element of walk(root, '*', pierce)) {
            append(element);
        }

        return found;
    };

    // The index of the `)` that closes the `(` at `open`, past quotes and escapes; -1 without one.
    const closing = (css, open) => {
        let depth = 0;
        let quote = null;

        for (let i = open; i < css.length; i++) {
            const char = css[i];

            if (char === '\\') {
                i++;
            } else if (quote !== null) {
                quote = char === quote ? null : quote;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '(') {
                depth++;
            } else if (char === ')' && --depth === 0) {
                return i;
            }
        }

        return -1;
    };

    // The pseudo-classes that the CSS parser of Playwright reads as functions; without parentheses,
    // as a function without arguments. The first four take a list of selectors.
    const pseudoClasses = ['has', 'is', 'where', 'not', 'light', 'visible', 'text', 'text-is', 'text-matches', 'has-text', 'nth-match', 'left-of', 'right-of', 'above', 'below', 'near'];
    const at = (pattern, text, index) => {
        pattern.lastIndex = index;

        return pattern.exec(text);
    };

    // As the CSS parser of Playwright: complex selectors, each a list of compounds with the
    // combinator to the next, `''` for a descendant. A top-level `:scope`, also before a leading
    // combinator, sets `scoped`; the pseudo-classes of Playwright become `functions`.
    const parse = (css, whole = css) => {
        const invalid = () => new DOMException(`'${whole}' is not a valid selector.`, 'SyntaxError');
        const list = [[]];
        const empty = () => ({ selector: '', combinator: '', scoped: false, functions: [] });
        let compound = empty();
        let pending = null;
        let depth = 0;
        let quote = null;
        const filled = () => compound.selector !== '' || compound.scoped || compound.functions.length > 0;
        const close = () => {
            list.at(-1).push(compound);
            compound = empty();
        };
        const combine = () => {
            if (pending !== null) {
                list.at(-1).at(-1).combinator = pending === ' ' ? '' : pending;
                pending = null;
            }
        };

        // As `consumeFunctionArguments()` of Playwright: each argument is a number, a string or a
        // complex selector.
        const argumentsOf = (text) => {
            const pieces = [];
            let start = 0;
            let nesting = 0;
            let quoted = null;

            for (let i = 0; i < text.length; i++) {
                const char = text[i];

                if (char === '\\') {
                    i++;
                } else if (quoted !== null) {
                    quoted = char === quoted ? null : quoted;
                } else if (char === '"' || char === "'") {
                    quoted = char;
                } else if (char === '(' || char === '[') {
                    nesting++;
                } else if (char === ')' || char === ']') {
                    nesting--;
                } else if (char === ',' && nesting === 0) {
                    pieces.push(text.slice(start, i));
                    start = i + 1;
                }
            }

            return [...pieces, text.slice(start)].map((piece) => {
                const each = piece.trim();

                if (/^[+-]?(\d+(\.\d+)?|\.\d+)(e[+-]?\d+)?$/i.test(each)) {
                    return Number(each);
                }

                if (each.length > 1 && (each[0] === '"' || each[0] === "'") && each.at(-1) === each[0]) {
                    return unescapeCss(each.slice(1, -1));
                }

                return parse(each, whole)[0];
            });
        };

        for (let i = 0; i < css.length; i++) {
            const char = css[i];

            // A comment is not a part of the selector.
            if (quote === null && css.startsWith('/*', i)) {
                const end = css.indexOf('*/', i + 2);

                if (end === -1) {
                    throw invalid();
                }

                i = end + 1;

                continue;
            }

            // As the CSS parser of Playwright, which takes no pseudo-element, such as `::part()`.
            if (quote === null && css.startsWith('::', i)) {
                throw invalid();
            }

            const pseudo = depth === 0 && quote === null && char === ':' ? at(/:([a-z-]+)(\(|(?![\w-]))/iy, css, i) : null;

            if (pseudo !== null && pseudoClasses.includes(pseudo[1].toLowerCase())) {
                const name = pseudo[1].toLowerCase();
                const end = pseudo[2] === '(' ? closing(css, i + pseudo[0].length - 1) : i + pseudo[0].length - 1;

                if (end === -1) {
                    throw invalid();
                }

                combine();

                const inner = css.slice(i + pseudo[0].length, end);
                let args = [];

                if (pseudo[2] === '(') {
                    args = ['has', 'is', 'where', 'not'].includes(name) ? parse(inner, whole) : argumentsOf(inner);
                }

                compound.functions.push({ name, args, source: css.slice(i, end + 1) });
                i = end;

                continue;
            }

            if (depth === 0 && quote === null && (/\s/.test(char) || '>+~,'.includes(char))) {
                if (filled()) {
                    close();
                }

                // A leading combinator, as in `:has(> img)`, starts at `:scope`.
                if (char !== ',' && !/\s/.test(char) && list.at(-1).length === 0) {
                    list.at(-1).push({ ...empty(), scoped: true, implied: true });
                }

                if (/\s/.test(char)) {
                    pending ??= list.at(-1).length > 0 ? ' ' : null;
                } else if (list.at(-1).length === 0 || (pending !== null && pending !== ' ')) {
                    throw invalid();
                } else if (char === ',') {
                    list.push([]);
                    pending = null;
                } else {
                    pending = char;
                }

                continue;
            }

            combine();

            if (quote !== null) {
                quote = char === quote ? null : quote;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '(' || char === '[') {
                depth++;
            } else if (char === ')' || char === ']') {
                depth--;
            } else if (depth === 0 && /^:scope(?![\w-])/i.test(css.slice(i, i + 7))) {
                compound.scoped = true;
                i += 5;

                continue;
            }

            compound.selector += char;

            // An escape takes one character, or up to six hex digits and one whitespace character after
            // them.
            if (char === '\\') {
                const escape = /^[0-9a-f]{1,6}\s?/i.exec(css.slice(i + 1, i + 8))?.[0] ?? css[i + 1] ?? '';

                compound.selector += escape;
                i += escape.length;
            }
        }

        if (filled()) {
            close();
        }

        if (quote !== null || depth !== 0 || (pending !== null && pending !== ' ') || list.at(-1).length === 0) {
            throw invalid();
        }

        return list;
    };

    // As the evaluator of Playwright: a context is the scope of a search, which no compound
    // matches, the origin that `:scope` matches when the scope was widened, and whether the search
    // goes into open shadow roots.
    const contexts = new Map();
    const lightContexts = new Map();
    const contextOf = (scope, origin = null, pierce = true) => remember(pierce ? contexts : lightContexts, scope, origin, () => ({ scope, origin, pierce, up: new Map(), matches: new Map(), queries: new Map() }));
    const scopeOf = (context) => {
        const element = context.origin ?? context.scope;

        return element.nodeType === Node.DOCUMENT_NODE ? element.documentElement : element;
    };
    // As `_expandContextForScopeMatching` of Playwright: with `:scope` in a complex, the search
    // starts at the parent of an element scope, so that the element itself can match.
    const widen = (context, complex) => {
        const parent = context.scope.nodeType === Node.ELEMENT_NODE && complex.some((compound) => compound.scoped) ? parentOf(context.scope) : null;

        return parent === null ? context : contextOf(parent, context.origin ?? context.scope, context.pierce);
    };

    // As `_matchesParents` of Playwright: the compounds before the last match up the tree to the
    // scope; the host of a shadow root is the parent of its elements, unless `pierce` is false.
    const up = (node, complex, index, context) => index < 0 || remember(context.up, complex[index], node, () => {
        const { combinator } = complex[index];
        const parent = (each) => (context.pierce ? parentOf(each) : each.parentElement);
        const step = (each) => (each === context.scope ? null : (combinator === '+' || combinator === '~' ? each.previousElementSibling : parent(each)));

        for (let next = step(node); next !== null; next = step(next)) {
            if (matches(next, complex[index], context)) {
                if (up(next, complex, index - 1, context)) {
                    return true;
                }

                // When the compound before has the same combinator, a farther ancestor or sibling
                // cannot match where this one failed.
                if (combinator !== '>' && combinator !== '+' && complex[index - 1]?.combinator === combinator) {
                    return false;
                }
            }

            if (combinator === '>' || combinator === '+') {
                return false;
            }
        }

        return false;
    });
    const matches = (node, compound, context) => remember(context.matches, compound, node, () => node !== context.scope && satisfies(node, compound, context));
    // What the browser answers for a CSS without a function does not depend on the context.
    const natives = new Map();
    const test = (node, css) => remember(natives, css, node, () => node.matches(css));
    const matchesAny = (node, args, context) => args.some((complex) => {
        const widened = widen(context, complex);

        return matches(node, complex.at(-1), widened) && up(node, complex, complex.length - 2, widened);
    });

    // The scores of the layout pseudo-classes in the current search, which orders its matches by
    // them, as `_markScore` of Playwright.
    let scores = null;

    // As the engines of the pseudo-classes in `selectorEvaluator.ts` of Playwright, with their
    // messages.
    const expectText = (name, args) => {
        if (args.length !== 1 || typeof args[0] !== 'string') {
            throw new SelectorError(`"${name}" engine expects a single string`);
        }
    };
    const expectList = (name, args) => {
        if (args.length === 0) {
            throw new SelectorError(`"${name}" engine expects non-empty selector list`);
        }
    };
    // As `_checkSelector()` of Playwright: each selector of a list is a complex selector, not a
    // string or a number.
    const listOf = (list) => {
        for (const each of list) {
            if (!Array.isArray(each) || each.length === 0) {
                throw new SelectorError(`Malformed selector "${each}"`);
            }
        }

        return list;
    };
    const check = (pseudo, node, context) => {
        const { name, args } = pseudo;

        switch (name) {
            case 'has':
                expectList(name, args);

                // As `hasEngine` of Playwright: the element is the scope, the origin stays.
                return listOf(args).some((complex) => exists(complex, contextOf(node, context.origin, context.pierce)));
            case 'is':
            case 'where':
                expectList('is', args);

                return matchesAny(node, listOf(args), context);
            case 'not':
                expectList(name, args);

                return !matchesAny(node, listOf(args), context);
            case 'light':
                return matchesAny(node, listOf(args), contextOf(context.scope, context.origin, false));
            case 'visible':
                if (args.length > 0) {
                    throw new SelectorError('"visible" engine expects no arguments');
                }

                return visible(node);
            case 'text': {
                expectText(name, args);
                const lower = normalize(args[0]).toLowerCase();

                return matchesText(node, (text) => text.normalized.toLowerCase().includes(lower)) === 'self';
            }
            case 'text-is': {
                expectText(name, args);
                const wanted = normalize(args[0]);

                return matchesText(node, (text) => (!wanted && text.immediate.length === 0) || text.immediate.some((run) => normalize(run) === wanted)) !== 'none';
            }
            case 'text-matches': {
                if (args.length === 0 || typeof args[0] !== 'string' || args.length > 2 || (args.length === 2 && typeof args[1] !== 'string')) {
                    throw new SelectorError('"text-matches" engine expects a regexp body and optional regexp flags');
                }

                const pattern = new RegExp(args[0], args[1]);

                return matchesText(node, (text) => {
                    pattern.lastIndex = 0;

                    return pattern.test(text.full);
                }) === 'self';
            }
            case 'has-text': {
                expectText(name, args);
                const lower = normalize(args[0]).toLowerCase();

                return !skipped(node) && textOf(node).normalized.toLowerCase().includes(lower);
            }
            case 'nth-match':
                return query(pseudo, context).includes(node);
            default: {
                const distance = typeof args.at(-1) === 'number' ? args.at(-1) : undefined;
                const list = distance === undefined ? args : args.slice(0, -1);

                if (list.length === 0) {
                    throw new SelectorError(`"${name}" engine expects a selector list and optional maximum distance in pixels`);
                }

                // The anchors are found once for each context, as `_cacheQuery` of Playwright.
                const anchors = remember(context.queries, pseudo, null, () => select(listOf(list), context));
                const score = layoutScore(name, node, anchors, distance);

                if (score !== undefined) {
                    scores?.set(node, score);
                }

                return score !== undefined;
            }
        }
    };
    const satisfies = (node, compound, context) => (!compound.scoped || node === scopeOf(context))
        && (compound.selector === '' || test(node, compound.selector))
        && compound.functions.every((pseudo) => check(pseudo, node, context));

    // As the engines of Playwright that find elements for a compound without CSS: `:is()`,
    // `:where()`, `:light()` and `:nth-match()`.
    const query = (pseudo, context) => remember(context.queries, pseudo, null, () => {
        const { name, args } = pseudo;

        if (name === 'light') {
            return select(listOf(args), contextOf(context.scope, context.origin, false));
        }

        if (name !== 'nth-match') {
            expectList('is', args);

            return select(listOf(args), context);
        }

        const index = args.at(-1);

        if (args.length < 2) {
            throw new SelectorError('"nth-match" engine expects non-empty selector list and an index argument');
        }

        if (typeof index !== 'number' || index < 1) {
            throw new SelectorError('"nth-match" engine expects a one-based index as the last argument');
        }

        const elements = select(listOf(args.slice(0, -1)), context);

        return index - 1 < elements.length ? [elements[index - 1]] : [];
    });

    // As `sortInDOMOrder` of Playwright: only the ancestors of the matches are visited, and the
    // children of an element come before the elements of its shadow root.
    const sorted = (elements) => {
        const entries = new Map();
        const roots = [];
        const result = [];
        const append = (element) => remember(entries, 'all', element, () => {
            const parent = parentOf(element);

            (parent === null ? roots : append(parent).children).push(element);

            return { children: [], taken: false };
        });
        const visit = (element) => {
            const entry = append(element);

            if (entry.taken) {
                result.push(element);
            }

            const children = new Set(entry.children);

            [...element.children, ...(element.shadowRoot?.children ?? [])].filter((child) => children.has(child)).forEach(visit);
        };

        for (const element of elements) {
            append(element).taken = true;
        }

        roots.forEach(visit);

        return result;
    };

    // As the CSS engine of Playwright: the candidates of the last compound under the scope and in
    // its open shadow roots, one after the other, so that `:has()` stops at the first match.
    function* candidates(complex, context, any) {
        const last = complex.at(-1);
        const css = last.selector === '' ? '*' : last.selector;
        const head = complex[0];
        // As `_querySimple` of Playwright: when the last compound has no CSS but `*`, its first
        // function that finds elements gives the candidates.
        const first = last.selector === '' || last.selector === '*' ? last.functions.find(({ name }) => ['is', 'where', 'light', 'nth-match'].includes(name)) : undefined;

        if (last.scoped) {
            yield scopeOf(context);
        } else if (first !== undefined) {
            yield* query(first, context);
        } else if (any && complex.length > 1 && head.scoped && context.origin !== null) {
            // For `:has()`, whether there is a match counts, not its order: a complex that starts
            // at `:scope` looks only under the scope, or with `+` and `~` in the elements after it.
            const origin = scopeOf(context);

            if (head.combinator === '>' || head.combinator === '') {
                yield* walk(origin, css, context.pierce);
            }

            // `:scope + x` looks at the next element only; a longer complex also at the later ones.
            const all = head.combinator === '~' || complex.length > 2;

            for (let next = head.combinator === '+' || head.combinator === '~' ? origin.nextElementSibling : null; next !== null; next = all ? next.nextElementSibling : null) {
                if (test(next, css)) {
                    yield next;
                }

                // In `:scope + x` and `:scope ~ x`, only a sibling can match.
                if (complex.length > 2) {
                    yield* walk(next, css, context.pierce);
                }
            }
        } else {
            yield* walk(context.scope, css, context.pierce);
        }
    }

    // As `query` of Playwright, a candidate is not checked against the scope: only `:scope` gives
    // the scope as a candidate. The scores of a layout pseudo-class order the matches, nearest first.
    const accepts = (node, complex, context) => satisfies(node, complex.at(-1), context) && up(node, complex, complex.length - 2, context);
    const selectOne = (complex, outer) => {
        const context = widen(outer, complex);
        const before = scores;
        scores = new Map();

        try {
            const found = [...candidates(complex, context, false)].filter((node) => accepts(node, complex, context));
            const ranked = scores;

            return ranked.size === 0 ? found : found.sort((a, b) => {
                const first = ranked.get(a);
                const second = ranked.get(b);

                if (first === second) {
                    return 0;
                }

                return first === undefined ? 1 : (second === undefined ? -1 : first - second);
            });
        } finally {
            scores = before;
        }
    };
    const exists = (complex, outer) => {
        const context = widen(outer, complex);
        const before = scores;
        scores = new Map();

        try {
            for (const node of candidates(complex, context, true)) {
                if (accepts(node, complex, context)) {
                    return true;
                }
            }

            return false;
        } finally {
            scores = before;
        }
    };
    // As `isEngine` of Playwright: the matches of a list come in the order of the tree.
    const select = (complexes, context) => {
        const all = complexes.flatMap((complex) => selectOne(complex, context));

        return complexes.length === 1 ? all : sorted(all);
    };

    // As `layoutSelectorUtils.ts` of Playwright: the distance of the box of an element to the
    // nearest box of the inner elements on that side, plus how far it is shifted across.
    const sides = {
        'left-of': (box, other) => [other.left - box.right, Math.max(other.bottom - box.bottom, 0) + Math.max(box.top - other.top, 0)],
        'right-of': (box, other) => [box.left - other.right, Math.max(other.bottom - box.bottom, 0) + Math.max(box.top - other.top, 0)],
        above: (box, other) => [other.top - box.bottom, Math.max(box.left - other.left, 0) + Math.max(other.right - box.right, 0)],
        below: (box, other) => [box.top - other.bottom, Math.max(box.left - other.left, 0) + Math.max(other.right - box.right, 0)],
    };
    const near = (box, other, distance) => {
        const score = Math.max(box.left - other.right, 0) + Math.max(other.left - box.right, 0) + Math.max(other.top - box.bottom, 0) + Math.max(box.top - other.bottom, 0);

        return score > (distance ?? 50) ? undefined : score;
    };
    const layoutScore = (name, element, inner, distance) => {
        const box = element.getBoundingClientRect();
        let best;

        for (const each of inner) {
            if (each === element) {
                continue;
            }

            const other = each.getBoundingClientRect();
            let score;

            if (name === 'near') {
                score = near(box, other, distance);
            } else {
                const [gap, shift] = sides[name](box, other);
                score = gap < 0 || (distance !== undefined && gap > distance) ? undefined : gap + shift;
            }

            if (score !== undefined && (best === undefined || score < best)) {
                best = score;
            }
        }

        return best;
    };

    // Without an open shadow root in the document, the browser finds what the engine finds, in the
    // same order, and faster. Not so for `:scope`, a `:has()` in a `:has()`, `:has(> x)` on
    // `<html>` and a pseudo-class of Playwright; `tr:has(> td)` it reads as the engine does.
    const plain = (complexes, relative = false, inside = false) => complexes.every((complex) => complex.every((compound) => (!compound.scoped || (relative && compound.implied === true))
        && compound.functions.every(({ name, args }) => ['has', 'is', 'where', 'not'].includes(name) && !(inside && name === 'has') && plain(args, name === 'has' && !relative, inside || name === 'has'))));
    const rooted = (complexes) => complexes.some((complex) => complex.some((compound) => compound.functions.some(({ name, args, source }) => rooted(args)
        || (name === 'has' && args.some((each) => each[0].implied === true && each[0].combinator === '>') && document.documentElement.matches(source)))));
    let hosts = null;
    const byCss = (root, part) => {
        const complexes = part.body;

        if (root === document && plain(complexes)) {
            const walker = document.createTreeWalker(document, NodeFilter.SHOW_ELEMENT);

            for (let node = walker.nextNode(); hosts === null && node !== null; node = walker.nextNode()) {
                hosts = node.shadowRoot !== null ? true : null;
            }

            hosts ??= false;
        }

        return root === document && hosts === false && plain(complexes) && !rooted(complexes) ? [...document.querySelectorAll(part.source)] : select(complexes, contextOf(root));
    };

    // The upper-case tag; a field named `tagName` hides that property of its form.
    const tagOf = (node) => (node instanceof HTMLFormElement ? 'FORM' : String(node.tagName).toUpperCase());

    // As `roleUtils.ts` of Playwright 1.65.1: the role of an element, whether it is hidden for
    // ARIA, its accessible name and description, and its states.
    const validRoles = ['alert', 'alertdialog', 'application', 'article', 'banner', 'blockquote', 'button', 'caption', 'cell', 'checkbox', 'code', 'columnheader', 'combobox',
        'complementary', 'contentinfo', 'definition', 'deletion', 'dialog', 'directory', 'document', 'emphasis', 'feed', 'figure', 'form', 'generic', 'grid',
        'gridcell', 'group', 'heading', 'img', 'insertion', 'link', 'list', 'listbox', 'listitem', 'log', 'main', 'mark', 'marquee', 'math', 'meter', 'menu',
        'menubar', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'navigation', 'none', 'note', 'option', 'paragraph', 'presentation', 'progressbar', 'radio', 'radiogroup',
        'region', 'row', 'rowgroup', 'rowheader', 'scrollbar', 'search', 'searchbox', 'separator', 'slider',
        'spinbutton', 'status', 'strong', 'subscript', 'superscript', 'switch', 'tab', 'table', 'tablist', 'tabpanel', 'term', 'textbox', 'time', 'timer',
        'toolbar', 'tooltip', 'tree', 'treegrid', 'treeitem'];
    const disabledRoles = ['application', 'button', 'composite', 'gridcell', 'group', 'input', 'link', 'menuitem', 'scrollbar', 'separator', 'tab', 'checkbox', 'columnheader',
        'combobox', 'grid', 'listbox', 'menu', 'menubar', 'menuitemcheckbox', 'menuitemradio', 'option', 'radio', 'radiogroup', 'row', 'rowheader', 'searchbox', 'select',
        'slider', 'spinbutton', 'switch', 'tablist', 'textbox', 'toolbar', 'tree', 'treegrid', 'treeitem'];
    const checkedRoles = ['checkbox', 'menuitemcheckbox', 'option', 'radio', 'switch', 'menuitemradio', 'treeitem'];
    const pressedRoles = ['button'];
    const selectedRoles = ['gridcell', 'option', 'row', 'tab', 'rowheader', 'columnheader', 'treeitem'];
    const expandedRoles = ['application', 'button', 'checkbox', 'combobox', 'gridcell', 'link', 'listbox', 'menuitem', 'row', 'rowheader', 'tab', 'treeitem', 'columnheader',
        'menuitemcheckbox', 'menuitemradio', 'rowheader', 'switch'];
    const levelRoles = ['heading', 'listitem', 'row', 'treeitem'];
    // As Playwright 1.65.1, the role is read in lower case, and so are `aria-checked` and
    // `aria-readonly` in `checked()` and `fill()`.
    const explicitRole = (node) => (node.getAttribute('role') ?? '').toLowerCase().split(' ').map((role) => role.trim()).find((role) => validRoles.includes(role)) ?? null;
    const presentational = (role) => role === 'none' || role === 'presentation';
    const isTrue = (value) => (value ?? '').toLowerCase() === 'true';

    // As `isNativelyDisabled()` of Playwright: a form control with `disabled`, an option of a
    // disabled `optgroup`, or a control in a disabled `fieldset` but outside its first legend.
    const nativelyDisabled = (node) => {
        if (!['BUTTON', 'INPUT', 'SELECT', 'TEXTAREA', 'OPTION', 'OPTGROUP'].includes(tagOf(node))) {
            return false;
        }

        const fieldset = node.closest('fieldset[disabled]');
        const legend = fieldset?.querySelector(':scope > legend');

        return node.hasAttribute('disabled')
            || (tagOf(node) === 'OPTION' && node.closest('optgroup[disabled]') !== null)
            || (fieldset !== null && (!legend || !legend.contains(node)));
    };

    // As `hasPresentationConflictResolution()` of Playwright: a focusable element, or one with a
    // global ARIA attribute, keeps its implicit role under `none` or `presentation`.
    const global = [['aria-atomic'], ['aria-busy'], ['aria-controls'], ['aria-current'], ['aria-describedby'], ['aria-details'], ['aria-dropeffect'], ['aria-flowto'],
        ['aria-grabbed'], ['aria-hidden'], ['aria-keyshortcuts'],
        ['aria-label', ['caption', 'code', 'deletion', 'emphasis', 'generic', 'insertion', 'paragraph', 'presentation', 'strong', 'subscript', 'superscript']],
        ['aria-labelledby', ['caption', 'code', 'deletion', 'emphasis', 'generic', 'insertion', 'paragraph', 'presentation', 'strong', 'subscript', 'superscript']],
        ['aria-live'], ['aria-owns'], ['aria-relevant'], ['aria-roledescription', ['generic']]];
    const hasGlobal = (node, role) => global.some(([name, prohibited]) => !(prohibited ?? []).includes(role ?? '') && node.hasAttribute(name));
    const hasTabIndex = (node) => !Number.isNaN(Number(String(node.getAttribute('tabindex'))));
    const focusable = (node) => {
        const tag = tagOf(node);
        const native = ['BUTTON', 'DETAILS', 'SELECT', 'TEXTAREA'].includes(tag)
            || (['A', 'AREA'].includes(tag) && node.hasAttribute('href'))
            || (tag === 'INPUT' && !node.hidden);

        return !nativelyDisabled(node) && (native || hasTabIndex(node));
    };
    const resolvesConflict = (node, role) => hasGlobal(node, role) || focusable(node);

    const enclosingHost = (node) => {
        let each = node;

        while (each.parentElement) {
            each = each.parentElement;
        }

        return parentOf(each);
    };
    const closestCrossShadow = (node, css) => {
        for (let each = node; each; each = enclosingHost(each)) {
            const found = each.closest(css);

            if (found !== null) {
                return found;
            }
        }

        return null;
    };
    // As `getIdRefs()` of Playwright: the first element of each id in the document or shadow root
    // of the element.
    const idRefs = (node, ref) => {
        let root = node;

        while (root.parentNode) {
            root = root.parentNode;
        }

        if (!ref || ![Node.DOCUMENT_FRAGMENT_NODE, Node.DOCUMENT_NODE].includes(root.nodeType)) {
            return [];
        }

        const result = [];

        for (const id of ref.split(/[ \t\n\f\r]+/).filter((each) => each !== '')) {
            const found = root.querySelector(`#${CSS.escape(id)}`);

            if (found !== null && !result.includes(found)) {
                result.push(found);
            }
        }

        return result;
    };

    // As `kImplicitRoleByTagName` of Playwright.
    const landmarks = 'article:not([role]), aside:not([role]), main:not([role]), nav:not([role]), section:not([role]), [role=article], [role=complementary], [role=main], [role=navigation], [role=region]';
    const tagRoles = { ARTICLE: 'article', ASIDE: 'complementary', BLOCKQUOTE: 'blockquote', BUTTON: 'button', CAPTION: 'caption', CODE: 'code', DATALIST: 'listbox', DD: 'definition',
        DEL: 'deletion', DETAILS: 'group', DFN: 'term', DIALOG: 'dialog', DT: 'term', EM: 'emphasis', FIELDSET: 'group', FIGURE: 'figure', H1: 'heading', H2: 'heading',
        H3: 'heading', H4: 'heading', H5: 'heading', H6: 'heading', HR: 'separator', HTML: 'document', INS: 'insertion', LI: 'listitem', MAIN: 'main', MARK: 'mark',
        MATH: 'math', MENU: 'list', METER: 'meter', NAV: 'navigation', OL: 'list', OPTGROUP: 'group', OPTION: 'option', OUTPUT: 'status', P: 'paragraph',
        PROGRESS: 'progressbar', SEARCH: 'search', STRONG: 'strong', SUB: 'subscript', SUP: 'superscript', SVG: 'img', TABLE: 'table', TBODY: 'rowgroup',
        TEXTAREA: 'textbox', TFOOT: 'rowgroup', THEAD: 'rowgroup', TIME: 'time', TR: 'row', UL: 'list' };
    const inputRoles = { button: 'button', checkbox: 'checkbox', image: 'button', number: 'spinbutton', radio: 'radio', range: 'slider', reset: 'button', submit: 'button' };
    const labelled = (node) => node.hasAttribute('aria-label') || node.hasAttribute('aria-labelledby');
    const headerCell = (node) => node !== null && tagOf(node) === 'TH';
    const dataCell = (node) => node !== null && tagOf(node) === 'TD' && (node.textContent.trim() !== '' || node.children.length > 0);
    const tagRole = (node) => {
        const tag = tagOf(node);

        switch (tag) {
            case 'A':
            case 'AREA':
                return node.hasAttribute('href') ? 'link' : null;
            case 'FOOTER':
                return closestCrossShadow(node, landmarks) ? null : 'contentinfo';
            case 'HEADER':
                return closestCrossShadow(node, landmarks) ? null : 'banner';
            case 'FORM':
                return labelled(node) ? 'form' : null;
            case 'SECTION':
                return labelled(node) ? 'region' : null;
            case 'IMG':
                return node.getAttribute('alt') === '' && !node.getAttribute('title') && !hasGlobal(node) && !hasTabIndex(node) ? 'presentation' : 'img';
            case 'SELECT':
                return node.multiple || node.size > 1 ? 'listbox' : 'combobox';
            case 'INPUT': {
                const type = node.type.toLowerCase();

                if (['email', 'search', 'tel', 'text', 'url', ''].includes(type)) {
                    const list = idRefs(node, node.getAttribute('list'))[0];

                    if (list !== undefined && tagOf(list) === 'DATALIST') {
                        return 'combobox';
                    }

                    return type === 'search' ? 'searchbox' : 'textbox';
                }

                // As all browsers, Playwright reads a file input as a button.
                return type === 'hidden' ? null : (type === 'file' ? 'button' : inputRoles[type] ?? 'textbox');
            }
            case 'TD': {
                const table = closestCrossShadow(node, 'table');
                const role = table ? explicitRole(table) : '';

                return role === 'grid' || role === 'treegrid' ? 'gridcell' : 'cell';
            }
            case 'TH': {
                const scope = node.getAttribute('scope');

                if (scope === 'col' || scope === 'colgroup') {
                    return 'columnheader';
                }

                if (scope === 'row' || scope === 'rowgroup') {
                    return 'rowheader';
                }

                const next = node.nextElementSibling;
                const previous = node.previousElementSibling;

                // As Chromium, a header that is the only cell of the only row heads nothing.
                if (!next && !previous) {
                    const row = node.parentElement !== null && tagOf(node.parentElement) === 'TR' ? node.parentElement : null;
                    const table = row === null ? null : closestCrossShadow(row, 'table');

                    return table && table.rows.length <= 1 ? null : 'columnheader';
                }

                if (headerCell(next) && headerCell(previous)) {
                    return 'columnheader';
                }

                return dataCell(next) || dataCell(previous) ? 'rowheader' : 'columnheader';
            }
            default:
                return tagRoles[tag] ?? null;
        }
    };

    // As `getImplicitAriaRole()` of Playwright: the role of the tag, unless an element of a list
    // or a table takes the role `none` or `presentation` of its parent.
    const presentationParents = { DD: ['DL', 'DIV'], DIV: ['DL'], DT: ['DL', 'DIV'], LI: ['OL', 'UL'], TBODY: ['TABLE'], TD: ['TR'], TFOOT: ['TABLE'], TH: ['TR'],
        THEAD: ['TABLE'], TR: ['THEAD', 'TBODY', 'TFOOT', 'TABLE'] };
    const implicitRole = (node) => {
        const role = tagRole(node);

        if (!role) {
            return null;
        }

        for (let each = node, parent = parentOf(each); parent !== null && (presentationParents[tagOf(each)] ?? []).includes(tagOf(parent)); each = parent, parent = parentOf(each)) {
            const parentRole = explicitRole(parent);

            if (presentational(parentRole) && !resolvesConflict(parent, parentRole)) {
                return parentRole;
            }
        }

        return role;
    };

    // As `getAriaRole()` of Playwright: the first valid explicit role, else the implicit one.
    const ariaRoles = new Map();
    const roleOf = (node) => remember(ariaRoles, 'role', node, () => {
        const role = explicitRole(node);

        if (role === null) {
            return implicitRole(node);
        }

        if (presentational(role)) {
            const implicit = implicitRole(node);

            if (resolvesConflict(node, implicit)) {
                return implicit;
            }
        }

        return role;
    });

    // As `hasAriaDisabledInChain()` of Playwright: the nearest `aria-disabled` of `true` or
    // `false`, up the ancestors and across shadow roots.
    const ariaDisabled = (node) => {
        const value = (node.getAttribute('aria-disabled') ?? '').toLowerCase();

        if (value === 'true' || value === 'false') {
            return value === 'true';
        }

        const parent = parentOf(node);

        return parent !== null && ariaDisabled(parent);
    };

    // As `getAriaDisabled()` of Playwright.
    const disabled = (node) => nativelyDisabled(node) || (disabledRoles.includes(roleOf(node) ?? '') && ariaDisabled(node));

    // As `isElementHiddenForAria()` of Playwright: a style, script or template, an element that its
    // style hides, one in an element with `display: none` or `aria-hidden="true"`, or a child of a
    // shadow host that no slot takes.
    const ignoredForAria = (node) => ['STYLE', 'SCRIPT', 'NOSCRIPT', 'TEMPLATE'].includes(tagOf(node));
    const hiddenChain = new Map();
    const hiddenInChain = (node) => remember(hiddenChain, 'hidden', node, () => {
        if (node.parentElement !== null && node.parentElement.shadowRoot && !node.assignedSlot) {
            return true;
        }

        if (getComputedStyle(node).display === 'none' || isTrue(node.getAttribute('aria-hidden'))) {
            return true;
        }

        const parent = parentOf(node);

        return parent !== null && hiddenInChain(parent);
    });
    const hiddenForAria = (node) => {
        if (ignoredForAria(node)) {
            return true;
        }

        const style = getComputedStyle(node);
        const slot = node.nodeName === 'SLOT';

        if (style.display === 'contents' && !slot) {
            for (let child = node.firstChild; child; child = child.nextSibling) {
                if ((child.nodeType === Node.ELEMENT_NODE && !hiddenForAria(child)) || (child.nodeType === Node.TEXT_NODE && visible(child))) {
                    return false;
                }
            }

            return true;
        }

        // An option of a select and a slot are not hidden by their own style.
        const option = node.nodeName === 'OPTION' && node.closest('select') !== null;

        if (!option && !slot && (!node.checkVisibility() || style.visibility !== 'visible')) {
            return true;
        }

        return hiddenInChain(node);
    };

    // As `getCSSContent()` of Playwright: the strings and `attr()` of the CSS `content` of the
    // element or of a pseudo-element. Of the element itself, only the text after `/` counts.
    const contents = new Map();
    const cssContent = (node, value, pseudo) => {
        let depth = 0;
        let quote = null;
        let slash = -1;

        for (let i = 0; i < value.length && slash === -1; i++) {
            const char = value[i];

            if (char === '\\') {
                i++;
            } else if (quote !== null) {
                quote = char === quote ? null : quote;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '(' || char === ')') {
                depth += char === '(' ? 1 : -1;
            } else if (char === '/' && depth === 0) {
                slash = i;
            }
        }

        if (slash === -1 && !pseudo) {
            return undefined;
        }

        const text = value.slice(slash + 1).trim();
        const pattern = /\s*(?:(["'])((?:\\[\s\S]|(?!\1)[^\\])*)\1|attr\(\s*([\w-]+)\s*\))/y;
        const parts = [];

        while (pattern.lastIndex < text.length) {
            const match = pattern.exec(text);

            if (match === null) {
                return undefined;
            }

            parts.push(match[3] === undefined ? unescapeCss(match[2]) : (node.getAttribute(match[3]) ?? ''));
        }

        return parts.join('');
    };
    const contentOf = (node, pseudo = null) => remember(contents, pseudo ?? '', node, () => {
        const style = getComputedStyle(node, pseudo);
        const value = style.content;
        let content;

        // As all browsers, a pseudo-element that is not shown gives no text.
        if (value && value !== 'none' && value !== 'normal' && style.display !== 'none' && style.visibility !== 'hidden') {
            content = cssContent(node, value, pseudo !== null);
        }

        // As Playwright, a pseudo-element that is not inline adds a space on each side.
        return pseudo !== null && content !== undefined && (style.display || 'inline') !== 'inline' ? ` ${content} ` : content;
    });

    // As `getAriaLabelledByElements()` of Playwright: null without an element of an id.
    const labelledByElements = (node) => {
        const refs = node.ariaLabelledByElements || idRefs(node, node.getAttribute('aria-labelledby'));

        return refs?.length ? [...refs] : null;
    };
    // A flat string of the accessible name: whitespace collapsed, except a non-breaking space.
    const flat = (text) => text.split('\u00a0').map((chunk) => chunk.replace(/\r\n/g, '\n').replace(/[\u200b\u00ad]/g, '').replace(/\s\s*/g, ' ')).join('\u00a0').trim();
    const hiddenReference = (options) => Boolean(options.embeddedInLabelledBy?.hidden || options.embeddedInDescribedBy?.hidden
        || options.embeddedInNativeTextAlternative?.hidden || options.embeddedInLabel?.hidden);
    // As `isTextNodeNotRendered()` of Playwright.
    const notRendered = (text) => {
        const parent = text.parentElement;

        return parent !== null && Boolean((parent.shadowRoot && !text.assignedSlot) || (tagOf(parent) === 'DETAILS' && !parent.open));
    };
    const allowsNameFromContent = (role, descendant) => ['button', 'cell', 'checkbox', 'columnheader', 'gridcell', 'heading', 'link', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'option',
        'radio', 'row', 'rowheader', 'switch', 'tab', 'tooltip', 'treeitem'].includes(role)
        || (descendant && ['', 'caption', 'code', 'contentinfo', 'definition', 'deletion', 'emphasis', 'insertion', 'list', 'listitem', 'mark', 'none', 'paragraph', 'presentation',
            'region', 'row', 'rowgroup', 'section', 'strong', 'subscript', 'superscript', 'table', 'term', 'time'].includes(role));
    const fromLabels = (labels, options) => labels.map((label) => textAlternative(label, {
        ...options,
        embeddedInLabel: { hidden: hiddenForAria(label) },
        embeddedInNativeTextAlternative: undefined,
        embeddedInLabelledBy: undefined,
        embeddedInDescribedBy: undefined,
        embeddedInTargetElement: undefined,
    })).filter((text) => text !== '').join(' ');
    // The text of the first child of the tag, such as the legend of a fieldset; null without one.
    const fromChild = (node, tag, options, embedding) => {
        for (let child = node.firstElementChild; child; child = child.nextElementSibling) {
            if (tagOf(child) === tag && (tag !== 'TITLE' || child.ownerSVGElement)) {
                return textAlternative(child, { ...options, [embedding]: { hidden: hiddenForAria(child) } });
            }
        }

        return null;
    };

    // As `innerAccumulatedElementText()` of Playwright: the text of the children, a block with a
    // space around it, and the CSS content before and after.
    const accumulated = (node, options) => {
        const tokens = [contentOf(node, '::before') || ''];
        const skipNotRendered = !options.includeHidden && !hiddenReference(options);
        const visit = (child, skipSlotted) => {
            if (skipSlotted && child.assignedSlot) {
                return;
            }

            if (child.nodeType === Node.ELEMENT_NODE) {
                const display = getComputedStyle(child).display || 'inline';
                const token = textAlternative(child, options);

                tokens.push(display !== 'inline' || child.nodeName === 'BR' ? ` ${token} ` : token);
            } else if (child.nodeType === Node.TEXT_NODE && !(skipNotRendered && notRendered(child))) {
                tokens.push(child.textContent || '');
            }
        };
        const content = contentOf(node);

        if (content !== undefined) {
            tokens.push(content);
        } else {
            const assigned = node.nodeName === 'SLOT' ? node.assignedNodes() : [];

            if (assigned.length > 0) {
                assigned.forEach((child) => visit(child, false));
            } else {
                for (let child = node.firstChild; child; child = child.nextSibling) {
                    visit(child, true);
                }

                for (let child = node.shadowRoot?.firstChild; child; child = child.nextSibling) {
                    visit(child, true);
                }

                idRefs(node, node.getAttribute('aria-owns')).forEach((owned) => visit(owned, true));
            }
        }

        tokens.push(contentOf(node, '::after') || '');

        return tokens.join('');
    };

    // Step 2e of `getTextAlternativeInternal()` of Playwright: the native text alternative of an
    // element of HTML or SVG, or null without one.
    const nativeAlternative = (node, tag, labelledBy, options, childOptions) => {
        const title = () => node.getAttribute('title') || '';
        const type = tag === 'INPUT' ? node.type : null;
        const labels = [...(node.labels ?? [])];

        if (['button', 'submit', 'reset'].includes(type)) {
            options.visited.add(node);
            const value = node.value || '';

            return value.trim() ? value : ({ submit: 'Submit', reset: 'Reset' }[type] ?? title());
        }

        if (type === 'file' || type === 'image') {
            options.visited.add(node);

            if (labels.length > 0 && !options.embeddedInLabelledBy) {
                return fromLabels(labels, options);
            }

            return type === 'file' ? 'Choose File' : ([node.getAttribute('alt') || '', title()].find((text) => text.trim()) ?? 'Submit');
        }

        if (!labelledBy && (tag === 'BUTTON' || tag === 'OUTPUT')) {
            options.visited.add(node);

            if (labels.length > 0) {
                return fromLabels(labels, options);
            }

            if (tag === 'OUTPUT') {
                return title();
            }
        }

        if (!labelledBy && ['TEXTAREA', 'SELECT', 'INPUT', 'METER', 'PROGRESS'].includes(tag)) {
            options.visited.add(node);

            if (labels.length > 0) {
                return fromLabels(labels, options);
            }

            const placeholder = (tag === 'INPUT' && ['text', 'password', 'number', 'search', 'tel', 'email', 'url'].includes(type)) || tag === 'TEXTAREA';

            return !placeholder || title() ? title() : (node.getAttribute('placeholder') || '');
        }

        const caption = { FIELDSET: 'LEGEND', FIGURE: 'FIGCAPTION' }[tag];

        if (!labelledBy && caption !== undefined) {
            options.visited.add(node);

            return fromChild(node, caption, childOptions, 'embeddedInNativeTextAlternative') ?? title();
        }

        if (tag === 'IMG' || tag === 'AREA') {
            options.visited.add(node);

            return (node.getAttribute('alt') || '').trim() ? node.getAttribute('alt') : title();
        }

        if (tag === 'TABLE') {
            options.visited.add(node);
            const text = fromChild(node, 'CAPTION', childOptions, 'embeddedInNativeTextAlternative');

            // As all browsers, `summary` names a table, and the title does not.
            if (text !== null || node.getAttribute('summary')) {
                return text ?? node.getAttribute('summary');
            }
        }

        if (tag === 'SVG' || node.ownerSVGElement) {
            options.visited.add(node);
            const text = fromChild(node, 'TITLE', childOptions, 'embeddedInLabelledBy');

            if (text !== null) {
                return text;
            }
        }

        if (node.ownerSVGElement && tag === 'A' && (node.getAttribute('xlink:title') || '').trim()) {
            options.visited.add(node);

            return node.getAttribute('xlink:title');
        }

        return null;
    };

    // Steps 2c and 2d of `getTextAlternativeInternal()` of Playwright: a control inside a label or
    // a name gives its value; null for any other element.
    const embeddedControl = (node, role, tag, childOptions) => {
        if (role === 'textbox' || role === 'searchbox') {
            childOptions.visited.add(node);

            return tag === 'INPUT' || tag === 'TEXTAREA' ? node.value : (node.textContent ?? '');
        }

        if (role === 'combobox' || role === 'listbox') {
            // Marked before the options are read, so an option does not name its own list again.
            childOptions.visited.add(node);
            const owned = (element, css) => [...element.querySelectorAll(css), ...idRefs(element, element.getAttribute('aria-owns')).flatMap((each) => [...(each.matches(css) ? [each] : []), ...each.querySelectorAll(css)])];
            let selected;

            if (tag === 'SELECT') {
                selected = node.selectedOptions.length === 0 && node.options.length > 0 ? [node.options[0]] : [...node.selectedOptions];
            } else {
                const listbox = role === 'combobox' ? owned(node, '*').find((each) => roleOf(each) === 'listbox') : node;
                selected = listbox ? owned(listbox, '[aria-selected="true" i]').filter((each) => roleOf(each) === 'option') : [];
            }

            return selected.length === 0 && tag === 'INPUT' ? node.value : selected.map((option) => textAlternative(option, childOptions)).join(' ');
        }

        if (['progressbar', 'scrollbar', 'slider', 'spinbutton', 'meter'].includes(role)) {
            return node.getAttribute(['aria-valuetext', 'aria-valuenow'].find((name) => node.hasAttribute(name)) ?? 'value') ?? '';
        }

        return role === 'menu' ? '' : null;
    };

    // As `compositeString()` of Playwright: `sources` gets each element that gives a part of the
    // text, or this one when no element in it does.
    const sourced = (node, { sources }, compute) => {
        const before = sources?.length;
        const text = compute();

        if (text && sources?.length === before) {
            sources?.push(node);
        }

        return text;
    };

    // As `getTextAlternativeInternal()` of Playwright: the steps of
    // https://w3c.github.io/accname/#computation-steps, with the differences of the browsers that
    // Playwright takes.
    const textAlternative = (node, options) => {
        if (options.visited.has(node)) {
            return '';
        }

        const childOptions = { ...options, embeddedInTargetElement: options.embeddedInTargetElement === 'self' ? 'descendant' : options.embeddedInTargetElement };

        // Step 2a: a hidden element counts only inside a reference to a hidden element.
        if (!options.includeHidden && (ignoredForAria(node) || (!hiddenReference(options) && hiddenForAria(node)))) {
            options.visited.add(node);

            return '';
        }

        const labelledBy = labelledByElements(node);

        // Step 2b: the elements of `aria-labelledby`.
        if (!options.embeddedInLabelledBy) {
            const name = (labelledBy ?? []).map((ref) => textAlternative(ref, {
                ...options,
                embeddedInLabelledBy: { hidden: hiddenForAria(ref) },
                embeddedInDescribedBy: undefined,
                embeddedInTargetElement: undefined,
                embeddedInLabel: undefined,
                embeddedInNativeTextAlternative: undefined,
            })).join(' ');

            if (name) {
                if (options.derived && options.embeddedInTargetElement && labelledBy.some((ref) => node.contains(ref))) {
                    options.derived.value = true;
                }

                return name;
            }
        }

        const role = roleOf(node) ?? '';
        const tag = tagOf(node);
        const own = [...(node.labels ?? [])].includes(node) || (labelledBy ?? []).includes(node);

        if ((options.embeddedInLabel || options.embeddedInLabelledBy || options.embeddedInTargetElement === 'descendant') && !own) {
            const value = sourced(node, options, () => embeddedControl(node, role, tag, childOptions));

            if (value !== null) {
                options.visited.add(node);

                return value;
            }
        }

        // Step 2d: `aria-label`.
        const ariaLabel = node.getAttribute('aria-label') || '';

        if (ariaLabel.trim()) {
            options.visited.add(node);

            return sourced(node, options, () => ariaLabel);
        }

        const native = presentational(role) ? null : sourced(node, options, () => nativeAlternative(node, tag, labelledBy, options, childOptions));

        if (native !== null) {
            return native;
        }

        // Steps 2f and 2h: the name from the content; only the element itself trims it first.
        if (allowsNameFromContent(role, options.embeddedInTargetElement === 'descendant') || (tag === 'SUMMARY' && !presentational(role))
            || options.embeddedInLabelledBy || options.embeddedInDescribedBy || options.embeddedInLabel || options.embeddedInNativeTextAlternative) {
            options.visited.add(node);
            const before = options.sources?.length;
            const name = accumulated(node, childOptions);

            if (name.trim()) {
                options.sources?.push(node);

                if (options.derived && options.embeddedInTargetElement) {
                    options.derived.value = true;
                }
            }

            if (options.embeddedInTargetElement === 'self' ? name.trim() : name) {
                return name;
            }

            options.sources?.splice(before);
        }

        // Step 2i: the title.
        options.visited.add(node);
        const title = node.getAttribute('title') || '';

        return (!presentational(role) || tag === 'IFRAME' || tag === 'FRAME') && title.trim() ? sourced(node, options, () => title) : '';
    };

    const prohibitsName = ['caption', 'code', 'definition', 'deletion', 'emphasis', 'generic', 'insertion', 'mark', 'paragraph', 'presentation', 'strong', 'subscript', 'suggestion',
        'superscript', 'term', 'time'];
    const names = new Map();
    // As `getElementAccessibleName()` of Playwright.
    const accessibleName = (node, includeHidden) => remember(names, includeHidden, node, () => (prohibitsName.includes(roleOf(node) ?? '')
        ? ''
        : flat(textAlternative(node, { includeHidden, visited: new Set(), embeddedInTargetElement: 'self' }))));
    // As `getElementAccessibleDescription()` of Playwright: `aria-describedby`, else
    // `aria-description`, else the title.
    const accessibleDescription = (node, includeHidden) => {
        if (node.hasAttribute('aria-describedby')) {
            return flat(idRefs(node, node.getAttribute('aria-describedby')).map((ref) => textAlternative(ref, {
                includeHidden,
                visited: new Set(),
                embeddedInDescribedBy: { hidden: hiddenForAria(ref) },
            })).join(' '));
        }

        return flat(node.getAttribute(node.hasAttribute('aria-description') ? 'aria-description' : 'title') || '');
    };

    // As `getAriaChecked()`, `getAriaPressed()`, `getAriaSelected()`, `getAriaExpanded()` and
    // `getAriaLevel()` of Playwright.
    const ariaChecked = (node) => {
        const tag = tagOf(node);

        if (tag === 'INPUT' && node.indeterminate) {
            return 'mixed';
        }

        if (tag === 'INPUT' && ['checkbox', 'radio'].includes(node.type)) {
            return node.checked;
        }

        const value = checkedRoles.includes(roleOf(node) ?? '') ? (node.getAttribute('aria-checked') ?? '').toLowerCase() : '';

        return value === 'mixed' ? 'mixed' : value === 'true';
    };
    const ariaPressed = (node) => {
        const value = pressedRoles.includes(roleOf(node) ?? '') ? (node.getAttribute('aria-pressed') ?? '').toLowerCase() : '';

        return value === 'mixed' ? 'mixed' : value === 'true';
    };
    const ariaSelected = (node) => (tagOf(node) === 'OPTION' ? node.selected : selectedRoles.includes(roleOf(node) ?? '') && isTrue(node.getAttribute('aria-selected')));
    const ariaExpanded = (node) => {
        if (tagOf(node) === 'DETAILS') {
            return node.open;
        }

        const value = node.getAttribute('aria-expanded');

        return expandedRoles.includes(roleOf(node) ?? '') && value !== null ? value.toLowerCase() === 'true' : undefined;
    };
    const ariaLevel = (node) => {
        const native = /^H([1-6])$/.exec(tagOf(node));

        if (native !== null) {
            return Number(native[1]);
        }

        const value = levelRoles.includes(roleOf(node) ?? '') && node.hasAttribute('aria-level') ? Number(node.getAttribute('aria-level')) : Number.NaN;

        return Number.isInteger(value) && value >= 1 ? value : 0;
    };

    // As `parseAttributeSelector()` of Playwright: a name and attributes in brackets, each with an
    // operator and a value in quotes with `i` or `s`, a regular expression or a word; `true` and
    // `false` are booleans.
    const parseAttributeSelector = (selector) => {
        let position = 0;
        let end = selector.length === 0;
        const next = () => selector[position] || '';
        const eat = () => {
            const char = next();
            position++;
            end = position >= selector.length;

            return char;
        };
        const fail = (stage) => {
            if (end) {
                throw new SelectorError(`Unexpected end of selector while parsing selector \`${selector}\``);
            }

            throw new SelectorError(`Error while parsing selector \`${selector}\` - unexpected symbol "${next()}" at position ${position}${stage ? ` during ${stage}` : ''}`);
        };
        const skipSpaces = () => {
            while (!end && /\s/.test(next())) {
                eat();
            }
        };
        const nameChar = (char) => char >= '\u0080' || /[\w-]/.test(char);
        const identifier = () => {
            let result = '';
            skipSpaces();

            while (!end && nameChar(next())) {
                result += eat();
            }

            return result;
        };
        const quoted = (quote) => {
            let result = eat();

            while (!end && next() !== quote) {
                if (next() === '\\') {
                    eat();
                }

                result += eat();
            }

            if (next() !== quote) {
                fail('parsing quoted string');
            }

            return result + eat();
        };
        const regex = () => {
            let source = '';
            let inClass = false;
            eat();

            while (!end) {
                if (next() === '\\') {
                    source += eat();

                    if (end) {
                        fail('parsing regular expression');
                    }
                } else if (inClass && next() === ']') {
                    inClass = false;
                } else if (!inClass && next() === '[') {
                    inClass = true;
                } else if (!inClass && next() === '/') {
                    break;
                }

                source += eat();
            }

            if (eat() !== '/') {
                fail('parsing regular expression');
            }

            let flags = '';

            while (!end && /[dgimsuvy]/.test(next())) {
                flags += eat();
            }

            try {
                return new RegExp(source, flags);
            } catch (error) {
                throw new SelectorError(`Error while parsing selector \`${selector}\`: ${error.message}`, { cause: error });
            }
        };
        const token = () => {
            skipSpaces();
            const result = next() === "'" || next() === '"' ? quoted(next()).slice(1, -1) : identifier();

            if (!result) {
                fail('parsing property path');
            }

            return result;
        };
        const attribute = () => {
            eat();
            const path = [token()];
            skipSpaces();

            while (next() === '.') {
                eat();
                path.push(token());
                skipSpaces();
            }

            if (next() === ']') {
                eat();

                return { name: path.join('.'), op: '<truthy>', value: null, caseSensitive: false };
            }

            skipSpaces();
            let op = end ? '' : eat();

            if (!end && op !== '=') {
                op += eat();
            }

            if (!['=', '*=', '^=', '$=', '|=', '~='].includes(op)) {
                fail('parsing operator');
            }

            let value = '';
            let caseSensitive = true;
            skipSpaces();

            if (next() === '/') {
                if (op !== '=') {
                    throw new SelectorError(`Error while parsing selector \`${selector}\` - cannot use ${op} in attribute with regular expression`);
                }

                value = regex();
            } else if (next() === "'" || next() === '"') {
                value = quoted(next()).slice(1, -1);
                skipSpaces();

                if (/^[is]$/i.test(next())) {
                    caseSensitive = eat().toLowerCase() === 's';
                }
            } else {
                while (!end && (nameChar(next()) || next() === '+' || next() === '.')) {
                    value += eat();
                }

                value = value === 'true' ? true : value === 'false' ? false : value;
            }

            skipSpaces();

            if (next() !== ']') {
                fail('parsing attribute value');
            }

            eat();

            if (op !== '=' && typeof value !== 'string') {
                throw new SelectorError(`Error while parsing selector \`${selector}\` - cannot use ${op} in attribute with non-string matching value - ${value}`);
            }

            return { name: path.join('.'), op, value, caseSensitive };
        };
        const name = identifier();
        const attributes = [];
        skipSpaces();

        while (next() === '[') {
            attributes.push(attribute());
            skipSpaces();
        }

        if (!end) {
            fail();
        }

        if (!name && attributes.length === 0) {
            throw new SelectorError(`Error while parsing selector \`${selector}\` - selector cannot be empty`);
        }

        return { name, attributes };
    };

    // As `matchesAttributePart()` of Playwright.
    const matchesPart = (value, { op, value: expected, caseSensitive }) => {
        const actual = typeof value === 'string' && !caseSensitive ? value.toUpperCase() : value;
        const wanted = typeof expected === 'string' && !caseSensitive ? expected.toUpperCase() : expected;

        if (op === '<truthy>') {
            return Boolean(actual);
        }

        if (op === '=' && wanted instanceof RegExp) {
            wanted.lastIndex = 0;

            return typeof actual === 'string' && wanted.test(actual);
        }

        if (op === '=') {
            return actual === wanted;
        }

        if (typeof actual !== 'string' || typeof wanted !== 'string') {
            return false;
        }

        return {
            '*=': () => actual.includes(wanted),
            '^=': () => actual.startsWith(wanted),
            '$=': () => actual.endsWith(wanted),
            '|=': () => actual === wanted || actual.startsWith(`${wanted}-`),
            '~=': () => actual.split(' ').includes(wanted),
        }[op]();
    };

    // As `createAttributeMatcher()` of Playwright: a regular expression, the whole value, or in
    // any case a part of it.
    const attributeMatcher = ({ value, caseSensitive }) => {
        if (value instanceof RegExp) {
            return (text) => {
                value.lastIndex = 0;

                return value.test(text);
            };
        }

        if (caseSensitive) {
            return (text) => text === value;
        }

        const lower = value.toLowerCase();

        return (text) => text.toLowerCase().includes(lower);
    };

    // As `roleSelectorEngine.ts` of Playwright: the options of the attributes, checked with the
    // messages of Playwright.
    const roleAttributes = ['checked', 'description', 'disabled', 'expanded', 'include-hidden', 'level', 'name', 'pressed', 'selected'];
    const roleOptions = (attributes, role) => {
        const options = { role };
        const only = (attribute, supported) => {
            if (!supported.includes(role)) {
                throw new SelectorError(`"${attribute.name}" attribute is only supported for roles: ${supported.slice().sort().map((each) => `"${each}"`).join(', ')}`);
            }
        };
        const flag = (attribute, values) => {
            if (attribute.op !== '<truthy>' && !values.includes(attribute.value)) {
                throw new SelectorError(`"${attribute.name}" must be one of ${values.map((each) => JSON.stringify(each)).join(', ')}`);
            }

            if (!['<truthy>', '='].includes(attribute.op)) {
                throw new SelectorError(`"${attribute.name}" does not support "${attribute.op}" matcher`);
            }

            return attribute.op === '<truthy>' ? true : attribute.value;
        };
        const text = (attribute) => {
            if (attribute.op === '<truthy>') {
                throw new SelectorError(`"${attribute.name}" attribute must have a value`);
            }

            if (typeof attribute.value !== 'string' && !(attribute.value instanceof RegExp)) {
                throw new SelectorError(`"${attribute.name}" attribute must be a string or a regular expression`);
            }

            return { value: attribute.value, op: attribute.op, caseSensitive: attribute.caseSensitive };
        };

        for (const attribute of attributes) {
            switch (attribute.name) {
                case 'checked':
                case 'pressed':
                    only(attribute, attribute.name === 'checked' ? checkedRoles : pressedRoles);
                    options[attribute.name] = flag(attribute, [true, false, 'mixed']);
                    break;
                case 'selected':
                case 'expanded':
                    only(attribute, attribute.name === 'selected' ? selectedRoles : expandedRoles);
                    options[attribute.name] = flag(attribute, [true, false]);
                    break;
                case 'level': {
                    only(attribute, levelRoles);
                    const level = typeof attribute.value === 'string' ? Number(attribute.value) : attribute.value;

                    if (attribute.op !== '=' || typeof level !== 'number' || Number.isNaN(level)) {
                        throw new SelectorError('"level" attribute must be compared to a number');
                    }

                    options.level = level;
                    break;
                }
                case 'disabled':
                case 'include-hidden':
                    options[attribute.name] = flag(attribute, [true, false]);
                    break;
                case 'name':
                case 'description':
                    options[attribute.name] = text(attribute);
                    break;
                default:
                    throw new SelectorError(`Unknown attribute "${attribute.name}", must be one of ${roleAttributes.map((each) => `"${each}"`).join(', ')}.`);
            }
        }

        return options;
    };
    // As the role engine of Playwright: each element under the root, then those in its shadow
    // roots, with the role and states, not hidden for ARIA unless `include-hidden`, and the name
    // and description. `internal:role` reads a name in any case as a part.
    const byRole = (internal) => (root, part) => {
        const parsed = parseAttributeSelector(part.body);
        const role = parsed.name.toLowerCase();

        if (!role) {
            throw new SelectorError('Role must not be empty');
        }

        const options = roleOptions(parsed.attributes, role);
        const hidden = Boolean(options['include-hidden']);
        const states = [['selected', ariaSelected], ['checked', ariaChecked], ['pressed', ariaPressed], ['expanded', ariaExpanded], ['level', ariaLevel], ['disabled', disabled]];
        const fits = (text, wanted) => {
            const expected = typeof wanted.value === 'string' ? normalize(wanted.value) : wanted.value;
            const op = internal && !wanted.caseSensitive && wanted.op === '=' ? '*=' : wanted.op;

            return matchesPart(normalize(text), { op, value: expected, caseSensitive: wanted.caseSensitive });
        };
        const match = (element) => roleOf(element) === role
            && states.every(([state, read]) => options[state] === undefined || read(element) === options[state])
            && (hidden || !hiddenForAria(element))
            && (options.name === undefined || fits(accessibleName(element, hidden), options.name))
            && (options.description === undefined || fits(accessibleDescription(element, hidden), options.description));
        const result = [];
        const search = (node) => {
            const shadows = node.shadowRoot ? [node.shadowRoot] : [];

            for (const element of node.querySelectorAll('*')) {
                if (match(element)) {
                    result.push(element);
                }

                if (element.shadowRoot) {
                    shadows.push(element.shadowRoot);
                }
            }

            shadows.forEach(search);
        };

        search(root);

        return result;
    };

    // As `getElementLabels()` of Playwright: the texts of the elements of `aria-labelledby`, else
    // `aria-label`, else the labels of a field.
    const labelsOf = (element) => {
        const labelledBy = labelledByElements(element);

        if (labelledBy !== null) {
            return labelledBy.map(textOf);
        }

        const ariaLabel = element.getAttribute('aria-label');

        if (ariaLabel !== null && ariaLabel.trim()) {
            return [{ full: ariaLabel, normalized: normalize(ariaLabel), immediate: [ariaLabel] }];
        }

        const field = ['BUTTON', 'METER', 'OUTPUT', 'PROGRESS', 'SELECT', 'TEXTAREA'].includes(element.nodeName) || (element.nodeName === 'INPUT' && element.type !== 'hidden');

        return field && element.labels ? [...element.labels].map(textOf) : [];
    };

    // As the XPath engine of Playwright: XPath of the browser, which does not go into shadow
    // roots. Inside an element, a path from the root starts at the element.
    const byXPath = (root, part) => {
        const selector = part.body.startsWith('/') && root.nodeType !== Node.DOCUMENT_NODE ? `.${part.body}` : part.body;
        const result = [];
        const iterator = (root.ownerDocument ?? root).evaluate(selector, root, null, XPathResult.ORDERED_NODE_ITERATOR_TYPE);

        for (let node = iterator.iterateNext(); node; node = iterator.iterateNext()) {
            if (node.nodeType === Node.ELEMENT_NODE) {
                result.push(node);
            }
        }

        return result;
    };

    // As `selectorParser.ts` of Playwright 1.65.1: the parts between `>>`, each an engine and its
    // body. A body in quotes is text, one that starts with `//`, `(//` or `..` is XPath, and any
    // other is CSS. `*` before a part captures it.
    const nestedNames = ['internal:has', 'internal:has-not', 'internal:and', 'internal:or', 'internal:chain', 'left-of', 'right-of', 'above', 'below', 'near'];
    const split = (selector) => {
        const result = { parts: [] };
        let index = 0;
        let quote;
        let start = 0;
        const append = () => {
            const part = selector.substring(start, index).trim();
            const equals = part.indexOf('=');
            let name = 'css';
            let body = part;

            if (equals !== -1 && /^[\w+:*-]+$/.test(part.substring(0, equals).trim())) {
                name = part.substring(0, equals).trim();
                body = part.substring(equals + 1);
            } else if (part.length > 1 && ['"', "'"].includes(part[0]) && part.at(-1) === part[0]) {
                name = 'text';
            } else if (/^\(*\/\//.test(part) || part.startsWith('..')) {
                name = 'xpath';
            }

            const capture = name[0] === '*';
            result.parts.push({ name: capture ? name.substring(1) : name, body });

            if (capture && result.capture !== undefined) {
                throw new SelectorError('Only one of the selectors can capture using * modifier');
            }

            if (capture) {
                result.capture = result.parts.length - 1;
            }
        };

        if (!selector.includes('>>')) {
            index = selector.length;
            append();

            return result;
        }

        // A quote after the text of `text=` is part of the text.
        const textQuote = () => {
            const match = selector.substring(start, index).match(/^\s*text\s*=(.*)$/);

            return !!match && !!match[1];
        };

        while (index < selector.length) {
            const char = selector[index];

            if (char === '\\' && index + 1 < selector.length) {
                index += 2;
            } else if (char === quote) {
                quote = undefined;
                index++;
            } else if (!quote && ['"', "'", '`'].includes(char) && !textQuote()) {
                quote = char;
                index++;
            } else if (!quote && char === '>' && selector[index + 1] === '>') {
                append();
                index += 2;
                start = index;
            } else {
                index++;
            }
        }

        append();

        return result;
    };
    const parseSelector = (selector) => {
        const strings = split(selector);
        const parts = strings.parts.map((part) => {
            if (part.name === 'css' || part.name === 'css:light') {
                const body = part.name === 'css:light' ? `:light(${part.body})` : part.body;

                return { name: 'css', body: parse(body), source: body };
            }

            if (!nestedNames.includes(part.name)) {
                return { ...part, source: part.body };
            }

            const malformed = new SelectorError(`Malformed selector: ${part.name}=${part.body}`);
            let inner;

            try {
                inner = JSON.parse(`[${part.body}]`);
            } catch {
                throw malformed;
            }

            const distance = ['left-of', 'right-of', 'above', 'below', 'near'].includes(part.name) && typeof inner[1] === 'number';

            if (inner.length < 1 || inner.length > (distance ? 2 : 1) || typeof inner[0] !== 'string') {
                throw malformed;
            }

            return { name: part.name, body: { parsed: parseSelector(inner[0]) }, source: part.body };
        });

        if (nestedNames.includes(parts[0].name)) {
            throw new SelectorError(`"${parts[0].name}" selector cannot be first`);
        }

        return { capture: strings.capture, parts };
    };
    // As `stringifySelector()` of Playwright: the name of the engine, but not for CSS and an XPath
    // that starts with `//` or `..`, unless the part captures.
    const stringify = (selector) => selector.parts.map((part, index) => {
        const bare = index !== selector.capture && (part.name === 'css' || (part.name === 'xpath' && (part.source.startsWith('//') || part.source.startsWith('..'))));

        return `${index === selector.capture ? '*' : ''}${bare ? '' : `${part.name}=`}${part.source}`;
    }).join(' >> ');
    const eachPart = (selector, visitor) => selector.parts.forEach((part) => {
        visitor(part);

        if (nestedNames.includes(part.name)) {
            eachPart(part.body.parsed, visitor);
        }
    });
    // The engines that the server of Playwright 1.65.1 knows; it rejects any other, such as
    // `left-of=`. Its injected script has no engine for `_react` and `_vue`, which fail there.
    const builtins = ['css', 'css:light', 'xpath', 'xpath:light', '_react', '_vue', 'text', 'text:light', 'id', 'id:light', 'data-testid', 'data-testid:light', 'data-test-id',
        'data-test-id:light', 'data-test', 'data-test:light', 'nth', 'visible', 'internal:control', 'internal:has', 'internal:has-not', 'internal:has-text',
        'internal:has-not-text', 'internal:and', 'internal:or', 'internal:chain', 'role', 'internal:attr', 'internal:label', 'internal:text', 'internal:role',
        'internal:testid', 'internal:describe', 'aria-ref', 'aria-template'];

    // What the ARIA tree of `inspect.js` needs.
    const treeTools = {
        world, visible, normalize, roleOf, disabled, checkedRoles, disabledRoles, expandedRoles, levelRoles, pressedRoles, selectedRoles,
        ariaChecked, ariaPressed, ariaSelected, ariaExpanded, ariaLevel, hiddenForAria, notRendered, contentOf, prohibitsName, textAlternative, flat,
    };

    // As the engines of `injectedScript.ts` of Playwright.
    const isElement = (root) => root.nodeType === Node.ELEMENT_NODE;
    const byAttribute = (attribute, pierce) => (root, part) => queryCSS(root, `[${attribute}=${JSON.stringify(part.body)}]`, pierce);
    const attributeOf = (part, what) => {
        const parsed = parseAttributeSelector(part.body);

        if (parsed.name || parsed.attributes.length !== 1) {
            throw new SelectorError(`Malformed ${what} selector: ${part.body}`);
        }

        return parsed.attributes[0];
    };
    const engines = new Map([
        ['xpath', byXPath],
        ['xpath:light', byXPath],
        ['role', byRole(false)],
        ['text', (root, part) => byText(part.body, root, true, false)],
        ['text:light', (root, part) => byText(part.body, root, false, false)],
        ...['id', 'data-testid', 'data-test-id', 'data-test'].flatMap((attribute) => [[attribute, byAttribute(attribute, true)], [`${attribute}:light`, byAttribute(attribute, false)]]),
        ['css', byCss],
        ['nth', () => []],
        ['visible', (root, part) => (isElement(root) && visible(root) === (part.body === 'true') ? [root] : [])],
        ['internal:control', (root, part) => {
            if (['enter-frame', 'any-frame', 'return-empty'].includes(part.body)) {
                return [];
            }

            if (part.body !== 'component') {
                throw new SelectorError(`Internal error, unknown internal:control selector ${part.body}`);
            }

            // The mounted component, or the root of a fragment.
            return isElement(root) ? [root.childElementCount === 1 ? root.firstElementChild : root] : [];
        }],
        ['internal:has', (root, part) => (isElement(root) && querySelectorAll(part.body.parsed, root).length > 0 ? [root] : [])],
        ['internal:has-not', (root, part) => (isElement(root) && querySelectorAll(part.body.parsed, root).length === 0 ? [root] : [])],
        ['internal:and', () => []],
        ['internal:or', () => []],
        ['internal:chain', (root, part) => querySelectorAll(part.body.parsed, root)],
        ['internal:label', (root, part) => {
            const { matcher } = textMatcher(part.body, true);

            return queryCSS(root, '*').filter((element) => labelsOf(element).some(matcher));
        }],
        ['internal:text', (root, part) => byText(part.body, root, true, true)],
        ['internal:has-text', (root, part) => (isElement(root) && textMatcher(part.body, true).matcher(textOf(root)) ? [root] : [])],
        ['internal:has-not-text', (root, part) => (isElement(root) && !textMatcher(part.body, true).matcher(textOf(root)) ? [root] : [])],
        ['internal:attr', (root, part) => {
            const attribute = attributeOf(part, 'attribute');
            const matcher = attributeMatcher(attribute);

            return queryCSS(root, `[${attribute.name}]`).filter((element) => matcher(element.getAttribute(attribute.name)));
        }],
        ['internal:testid', (root, part) => {
            const attribute = attributeOf(part, 'test id');
            const ids = attribute.name.split(',');
            const matcher = attributeMatcher(attribute);

            return queryCSS(root, ids.map((id) => `[${id}]`).join(',')).filter((element) => ids.some((id) => element.getAttribute(id) !== null && matcher(element.getAttribute(id))));
        }],
        ['internal:role', byRole(true)],
        ['internal:describe', (root) => (isElement(root) ? [root] : [])],
        // As Playwright, only in the last ARIA snapshot of the document.
        ['aria-ref', (root, part) => (world.__cdpAriaRefs?.get(part.body)?.isConnected ? [world.__cdpAriaRefs.get(part.body)] : [])],
        ['aria-template', (root, part) => {
            const template = JSON.parse(part.body);
            const start = root.nodeType === Node.DOCUMENT_NODE ? root.documentElement : root;
            let search;
            // Not in `use`: `inspect` is async, so an error there does not come here.
            engine.inspect(treeTools, 'console', {
                use: ({ elementsOfTemplate }) => {
                    search = elementsOfTemplate;
                },
            });

            return start === null ? [] : search(start, template);
        }],
    ]);

    // Each source of `selectorEngines` gives an object with `queryAll()`, evaluated once in the world
    // of the document, so it keeps its state, as in Playwright. As `_queryEngineAll()`, each match
    // must be a node; a `NodeList` counts as its nodes.
    world.__cdpEngines ??= new Map();

    for (const { name, source, create = () => globalThis.eval(`(${source})`) } of custom) {
        engines.set(name, (root, part) => {
            if (!world.__cdpEngines.has(name)) {
                world.__cdpEngines.set(name, create());
            }

            const found = [...world.__cdpEngines.get(name).queryAll(root, part.body)];

            for (const element of found) {
                if (!('nodeName' in element)) {
                    throw new Error(`Expected a Node but got ${Object.prototype.toString.call(element)}`);
                }
            }

            return found;
        });
    }

    // As `querySelectorAll()` of Playwright: each part searches in the matches of the part before.
    // `nth=` takes one, `internal:and` and `internal:or` combine with the matches of their
    // selector, and a capture becomes `internal:has` for the parts after it.
    const querySelectorAll = (selector, root) => {
        if (selector.capture !== undefined) {
            if (selector.parts.some((part) => part.name === 'nth')) {
                throw new SelectorError("Can't query n-th element in a request with the capture.");
            }

            const parts = selector.parts.slice(0, selector.capture + 1);
            const rest = { parts: selector.parts.slice(selector.capture + 1) };

            return querySelectorAll({ parts: rest.parts.length === 0 ? parts : [...parts, { name: 'internal:has', body: { parsed: rest }, source: stringify(rest) }] }, root);
        }

        let roots = new Set([root]);

        for (const part of selector.parts) {
            if (part.name === 'nth') {
                const list = [...roots];
                const index = Number(part.body) === -1 ? list.length - 1 : Number(part.body);
                roots = new Set(list.slice(index, index + 1));
            } else if (part.name === 'internal:and') {
                const and = querySelectorAll(part.body.parsed, root);
                roots = new Set(and.filter((element) => roots.has(element)));
            } else if (part.name === 'internal:or') {
                roots = new Set(sorted(new Set([...roots, ...querySelectorAll(part.body.parsed, root)])));
            } else {
                const engine = engines.get(part.name);

                if (engine === undefined) {
                    throw new TypeError("Cannot read properties of undefined (reading 'queryAll')");
                }

                roots = new Set([...roots].flatMap((each) => engine(each, part)));
            }
        }

        return [...roots];
    };

    // As `splitSelectorByFrame()` and `resolveFramesForSelector()` of Playwright: the chunks of a
    // selector between the frames that it enters, and whether it starts in any frame. The messages
    // name the selector, where Playwright names the locator of JavaScript that gives it.
    const control = (part, body) => part.name === 'internal:control' && part.body === body;
    const splitByFrame = (text, selector) => {
        const chunks = [];
        let chunk = { parts: [] };
        let any = false;
        let start = 0;

        selector.parts.forEach((part, index) => {
            if (control(part, 'any-frame')) {
                if (index !== 0) {
                    throw new SelectorError(`"any-frame" is only allowed as the first selector token, while parsing selector ${text}`);
                }

                any = true;
                start = index + 1;
            } else if (control(part, 'enter-frame')) {
                if (chunk.parts.length === 0) {
                    throw new SelectorError('Selector cannot start with entering frame, select the iframe first');
                }

                chunks.push(chunk);
                chunk = { parts: [] };
                start = index + 1;
            } else {
                if (selector.capture === index) {
                    chunk.capture = index - start;
                }

                chunk.parts.push(part);
            }
        });

        if (chunk.parts.length === 0) {
            throw new SelectorError(any && chunks.length === 0 ? `Selector cannot be empty after frameLocator(), while parsing selector ${text}` : `Selector cannot end with entering frame, while parsing selector ${text}`);
        }

        chunks.push(chunk);

        if (selector.capture !== undefined && chunk.capture === undefined) {
            throw new SelectorError('Can not capture the selector before diving into the frame. Only use * after the last frame has been selected');
        }

        chunks.forEach((each) => each.parts.filter((part) => nestedNames.includes(part.name)).forEach((part) => eachPart(part.body.parsed, (inner) => {
            if (control(inner, 'enter-frame')) {
                throw new SelectorError(`Frame locators are not allowed inside composite locators, while querying "${text}"`);
            }

            if (control(inner, 'any-frame')) {
                throw new SelectorError(`frameLocator() is not allowed inside composite locators, while querying "${text}"`);
            }
        })));

        return { any, chunks };
    };
    // The chunks again as one selector, for the frame that the chain goes on in.
    const join = (chunks) => chunks.map(stringify).join(' >> internal:control=enter-frame >> ');
    const shown = (node) => frameVisible && visible(node);
    const describe = (node) => (node instanceof Element ? node.outerHTML.slice(0, 200).split('>')[0] + '>' : 'nothing');

    // As `_queryFrames()` of Playwright: the elements of a chunk before a frame must each be an
    // `iframe` or a `frame`. The locator goes on in the frame of the first of them that has one,
    // with the rest of the chain.
    const enter = (found, chunk, rest) => {
        if (strict && found.length > 1) {
            return { count: found.length };
        }

        const other = found.find((node) => node.nodeName !== 'IFRAME' && node.nodeName !== 'FRAME');

        if (other !== undefined) {
            return { count: 0, failed: `Selector "${stringify(chunk)}" resolved to ${describe(other)}, <iframe> was expected` };
        }

        world.__cdpFrameOwners = found;

        return { count: found.length, enter: rest, visible: found.map(shown) };
    };

    // The end of the interceptor after a click: it needs no element, and the click may have left
    // the document of the selector.
    if (operation === 'hit') {
        const state = world.__cdpHitTarget;
        delete world.__cdpHitTarget;
        state?.end();

        return { count: 0, blocked: state?.blocked ?? null, decided: state?.decided ?? null };
    }

    let elements;
    let main = false;

    try {
        const levels = chain.map((level) => level.map((selector) => {
            const parsed = parseSelector(selector);
            const byFrame = splitByFrame(selector, parsed);

            eachPart(parsed, (part) => {
                const own = custom.find((engine) => engine.name === part.name);

                if (!builtins.includes(part.name) && own === undefined) {
                    throw new SelectorError(`Unknown engine "${part.name}" while parsing selector ${stringify(parsed)}`);
                }

                main ||= own !== undefined && !own.contentScript;
            });

            return byFrame;
        }));

        // As `parseSelector()` of Playwright: an engine without `contentScript` needs the world
        // where the page runs, so PHP calls again there.
        if (main && isolated) {
            return { count: 0, main: true };
        }

        // In each level, the first selector with a match under the matches of the level before. A
        // selector that enters a frame, or starts in any frame, hands the rest of the chain to PHP.
        let roots = [handle ?? document];

        for (const [index, level] of levels.entries()) {
            const later = chain.slice(index + 1);
            let found = [];

            for (const { any, chunks } of level) {
                // As `_jumpToAriaRefFrameIfNeeded()` of Playwright: the reference names its frame.
                const [first] = chunks[0].parts;
                const other = index === 0 && first.name === 'aria-ref' ? /^f(\d+)e\d+$/.exec(first.body) : null;

                if (other !== null && !world.__cdpAriaRefs?.has(first.body)) {
                    return { count: 0, jump: Number(other[1]) };
                }

                if (any) {
                    // As `_anyFrameCandidates()` of Playwright: this frame, then the frame of each
                    // `iframe` and `frame` under the matches so far, at any depth.
                    const owners = [...new Set(roots.flatMap((root) => querySelectorAll(parseSelector('css=frame,iframe'), root)))];
                    world.__cdpFrameOwners = owners;

                    return { count: owners.length, any: { here: [...chain.slice(0, index), [join(chunks)], ...later], rest: [[join(chunks)], ...later] }, visible: owners.map(shown) };
                }

                found = [...new Set(roots.flatMap((root) => querySelectorAll(chunks[0], root)))];

                if (found.length > 0 && chunks.length > 1) {
                    return enter(found, chunks[0], [[join(chunks.slice(1))], ...later]);
                }

                if (found.length > 0) {
                    break;
                }
            }

            roots = found;
        }

        elements = roots;
    } catch (error) {
        // The parser and the engines fail with the messages of Playwright, and CSS, XPath and a
        // regular expression with the `SyntaxError` of the browser.
        if (error instanceof SelectorError || error instanceof SyntaxError || (error instanceof DOMException && error.name === 'SyntaxError')) {
            return { count: 0, invalid: String(error) };
        }

        throw error;
    }

    // As `markTargets` of `_callOnSelectorInternal()` and `markTargetElements()`: an action marks
    // each match, a read of one element marks the first, and any other read marks none. The
    // snapshotter of a trace keeps the mark, so the snapshot at the input highlights the target.
    const mark = {
        target: 'all', point: 'all', fill: 'all', select: 'all', focus: 'all', blur: 'all', 'file input': 'all', expect: 'all',
        files: 'all', checked: 'first', attribute: 'first', text: 'first',
        'inner html': 'first', 'inner text': 'first', 'input value': 'first', enabled: 'first', editable: 'first',
    }[operation];

    if (mark !== undefined) {
        const init = { bubbles: true, cancelable: true, composed: true };
        document.dispatchEvent(new CustomEvent('__playwright_reset_targets__', init));

        for (const node of mark === 'all' ? elements : elements.slice(0, 1)) {
            node.dispatchEvent(new CustomEvent('__playwright_mark_target__', init));
        }
    }

    // As `retarget()` of Playwright: for an action or a state, the element around a text node stands
    // for it; null for a node without one, such as the document.
    const forElement = ['checked', 'drop', 'editable', 'enabled', 'file input', 'files', 'fill', 'first visible', 'input value', 'point', 'screenshot', 'scrollable', 'select', 'select text', 'state', 'target'];
    const element = elements[0]?.nodeType !== Node.ELEMENT_NODE && forElement.includes(operation) ? elements[0]?.parentElement : elements[0];

    const frame = () => new Promise((resolve) => world.requestAnimationFrame(resolve));

    // As the state `stable` of Playwright: the same box in two frames, one after the other. For an
    // element in a button, such as an icon that turns, the box is that of the button.
    const stable = async () => {
        const box = () => {
            const rect = retarget(element, false).getBoundingClientRect();

            return [rect.top, rect.left, rect.width, rect.height].join();
        };

        await frame();
        const before = box();
        await frame();

        return box() === before;
    };

    // As the hit target interceptor of Playwright: the first trusted event of a click or a tap, or
    // the `mousemove` of a hover, decides. When it reaches another element, it and each later event
    // are stopped; a later one that a label hands to its input passes. A trial stops each event.
    const intercept = (target, action, trial) => {
        const events = {
            hover: ['mousemove'],
            tap: ['pointerdown', 'pointerup', 'touchstart', 'touchend', 'touchcancel'],
        }[action] ?? ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'click', 'auxclick', 'dblclick', 'contextmenu'];
        const state = { blocked: null, decided: false };
        const listener = (event) => {
            if (!event.isTrusted) {
                return;
            }

            if (!state.decided) {
                state.decided = true;

                if (!event.composedPath().includes(target)) {
                    state.blocked = `${describe(event.composedPath()[0])} receives the ${action} instead`;
                }
            }

            if (trial || state.blocked !== null) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        };

        // Chrome makes the touch listeners of a window passive, and a passive one stops no default.
        for (const type of events) {
            window.addEventListener(type, listener, { capture: true, passive: false });
        }

        state.end = () => events.forEach((type) => window.removeEventListener(type, listener, { capture: true }));
        world.__cdpHitTarget?.end();
        world.__cdpHitTarget = state;
    };


    // As `DOM.scrollIntoViewIfNeeded` with the rect of a position, which Playwright sends: each
    // scroll box around the element, and then the page, centres the point when it is out of view.
    const reveal = (point) => {
        const centre = (offset, start, size) => (offset < start || offset > start + size ? offset - (start + size / 2) : 0);

        // No scroll box moves an element with `position: fixed`.
        for (let inner = element, box; getComputedStyle(inner).position !== 'fixed'; inner = box) {
            box = inner.parentElement;

            if (box === null || box === document.body || box === document.documentElement) {
                break;
            }

            const style = getComputedStyle(box);

            if (!/auto|scroll|overlay/.test(style.overflowX + style.overflowY)) {
                continue;
            }

            const rect = box.getBoundingClientRect();
            const { x, y } = point();
            box.scrollBy({ left: centre(x, rect.left, box.clientWidth), top: centre(y, rect.top, box.clientHeight), behavior: 'instant' });
        }

        const { x, y } = point();
        window.scrollBy({ left: centre(x, 0, innerWidth), top: centre(y, 0, innerHeight), behavior: 'instant' });
    };

    // As `DOM.scrollIntoViewIfNeeded`, which Playwright sends: at once, where the method of the
    // element follows `scroll-behavior: smooth`. A sheet changes no node, so no `MutationObserver`
    // of the page sees it.
    const scrollIfNeeded = () => {
        let box = element;

        while (box !== null && getComputedStyle(box).scrollBehavior !== 'smooth') {
            box = box.parentElement ?? box.getRootNode().host ?? null;
        }

        if (box === null) {
            element.scrollIntoViewIfNeeded(true);

            return;
        }

        const sheet = new CSSStyleSheet();
        sheet.replaceSync('* { scroll-behavior: auto !important; }');
        document.adoptedStyleSheets.push(sheet);
        element.scrollIntoViewIfNeeded(true);
        document.adoptedStyleSheets.pop();
    };

    // Where a click, a hover, a drag or a drop would land, or why it cannot yet: the checks of
    // Playwright before it. Only a click and a tap wait for an enabled element, or field of its label.
    // `force` skips the checks, `scroll` false the scroll, and a drop checks the target only once.
    // With `state`, as `_setChecked()`: a box that has the state needs no click.
    const point = async ({ action, position = null, force = false, scroll = true, trial = false, attempt = 0, state = null }) => {
        if (state !== null) {
            const box = checked();

            if (box.error !== undefined || box.checked === state) {
                return { ...box, done: true };
            }

            if (!state && box.radio) {
                return { error: 'Cannot uncheck radio button. Radio buttons can only be unchecked by selecting another radio button in the same group' };
            }

            world.__cdpClicked = element;
        }

        if (!force && !frameVisible) {
            return { wait: 'the element is inside a hidden frame' };
        }

        if (!force && !visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (!force && ['click', 'tap'].includes(action) && disabled(retarget())) {
            return { wait: 'the element is not enabled' };
        }

        if (!force && ['click', 'tap'].includes(action) && inert(retarget())) {
            return { wait: 'the element is inert' };
        }

        // As `_offsetPoint()` of Playwright: a position counts from the padding box.
        const at = () => {
            const rect = element.getBoundingClientRect();
            const style = getComputedStyle(element);

            return { left: rect.left + parseInt(style.borderLeftWidth, 10) + position.x, top: rect.top + parseInt(style.borderTopWidth, 10) + position.y };
        };

        // As `_retryPointerAction()` of Playwright: each new attempt scrolls the element to another
        // edge, which moves it from under a fixed bar. Only one that passed the checks and `scrolled`
        // counts: Playwright waits up to 500 ms between its attempts, so few of them fail a check.
        const edge = [null, 'end', 'center', 'start'][attempt % 4];
        const bring = () => {
            if (scroll && edge !== null) {
                element.scrollIntoView({ block: edge, inline: edge, behavior: 'instant' });
            } else if (scroll && position === null) {
                scrollIfNeeded();
            } else if (scroll) {
                reveal(() => {
                    const rect = element.getBoundingClientRect();

                    return { x: rect.left + position.x, y: rect.top + position.y };
                });
            }
        };

        // As `_performPointerAction()` of Playwright: only a stable element scrolls, as a page can
        // react to a scroll. In an iframe it gets into view before too: one out of view draws no
        // frames. Not to the edge, or each check of an element that moves would scroll again.
        if (scroll && window.parent !== window) {
            scrollIfNeeded();
        }

        if (!force && !(await stable())) {
            return { wait: 'the element is not stable' };
        }

        bring();

        const rects = [...element.getClientRects()];

        if (rects.length === 0) {
            return force ? { error: 'Element is not visible' } : { wait: 'the element is not visible', scrolled: true };
        }

        let x;
        let y;

        if (position === null) {
            const area = rects
                .map((rect) => ({
                    left: Math.max(rect.left, 0),
                    top: Math.max(rect.top, 0),
                    right: Math.min(rect.right, innerWidth),
                    bottom: Math.min(rect.bottom, innerHeight),
                }))
                .find((rect) => (rect.right - rect.left) * (rect.bottom - rect.top) > 0.99);

            if (area === undefined) {
                return force ? { error: 'Element is outside of the viewport' } : { wait: 'the element is outside of the viewport', scrolled: true };
            }

            x = (area.left + area.right) / 2;
            y = (area.top + area.bottom) / 2;
        } else {
            ({ left: x, top: y } = at());
        }

        // As `roundPoint()` of Playwright.
        x = ((x * 100) | 0) / 100;
        y = ((y * 100) | 0) / 100;

        if (force) {
            return { x, y };
        }

        let hit = document.elementFromPoint(x, y);

        while (hit !== null && hit.shadowRoot) {
            const inner = hit.shadowRoot.elementFromPoint(x, y);

            if (inner === null || inner === hit) {
                break;
            }

            hit = inner;
        }

        // As `retarget()` of Playwright with `button-link`.
        const receiver = element.matches('input, textarea, select') || element.isContentEditable
            ? element
            : element.closest('button, [role=button], a, [role=link]') ?? element;

        for (let node = hit; node !== null; node = node.assignedSlot ?? node.parentNode ?? node.host ?? null) {
            if (node === receiver) {
                // As Playwright: at a drop, the dragged element may stay under the mouse, so the
                // events are not checked.
                if (action !== 'drop') {
                    intercept(receiver, action, trial);
                }

                return { x, y };
            }
        }

        return { wait: `${describe(hit)} receives the ${action} instead`, scrolled: true };
    };

    // As `retarget()` of Playwright: the element, or the button around it, and with `followLabel`
    // the field of its label.
    const retarget = (node = element, followLabel = true) => {
        let field = node;

        if (!field.matches('input, textarea, select') && !field.isContentEditable) {
            field = field.closest('button, [role=button], [role=checkbox], [role=radio]') ?? field;
        }

        if (followLabel && !field.matches('a, input, textarea, button, select, option, optgroup, [role=link], [role=button], [role=checkbox], [role=radio]') && !field.isContentEditable) {
            field = field.closest('label')?.control ?? field;
        }

        return field;
    };

    // As Playwright before the picture of an element: visible and stable. `display: contents` has
    // no box model. The frame in PHP then scrolls the element into view with the protocol.
    const screenshot = async () => {
        if (!frameVisible) {
            return { wait: 'the element is inside a hidden frame' };
        }

        if (!visible(element)) {
            return { wait: 'the element is not visible' };
        }

        const ready = await scrollable();

        return ready.wait === undefined && getComputedStyle(element).display === 'contents' ? { error: 'Node is either not visible or not an HTMLElement' } : ready;
    };

    // As `scrollIntoViewIfNeeded()` of Playwright before the scroll: stable, visible or not. The
    // frame in PHP reads the element in this world for its `scrollIntoView()`.
    const scrollable = async () => {
        if (!(await stable())) {
            return { wait: 'the element is not stable' };
        }

        world.__cdpFrameOwners = [element];

        return {};
    };

    // As `isElementInert()` of Playwright, by the attribute of the element or of one around it.
    const inert = (node) => node !== null && (node.hasAttribute('inert') || inert(parentOf(node)));

    // As `getReadonly()` of Playwright, by the explicit or the implicit role; null for an element
    // that cannot be read-only.
    const readonlyRoles = ['checkbox', 'combobox', 'grid', 'gridcell', 'listbox', 'radiogroup', 'slider', 'spinbutton', 'textbox', 'columnheader', 'rowheader', 'searchbox', 'switch', 'treegrid'];
    const isReadonly = (field) => {
        if (field.matches('input, textarea, select')) {
            return field.hasAttribute('readonly');
        }

        if (readonlyRoles.includes(roleOf(field))) {
            return (field.getAttribute('aria-readonly') ?? '').toLowerCase() === 'true';
        }

        return field.isContentEditable ? false : null;
    };
    const notEditable = { error: 'Element is not an <input>, <textarea>, <select> or [contenteditable] and does not have a role allowing [aria-readonly]' };

    // As `checkElementStates()` of Playwright with one state of `waitForElementState()`.
    const inState = async (state) => {
        if (state === 'stable') {
            return (await stable()) ? {} : { wait: 'the element is not stable' };
        }

        if (state === 'visible' || state === 'hidden') {
            const isVisible = visible(element);

            return isVisible === (state === 'visible') ? {} : { wait: `the element is ${isVisible ? 'visible' : 'not visible'}` };
        }

        const field = retarget();
        const isDisabled = disabled(field);

        if (state !== 'editable') {
            return isDisabled === (state === 'disabled') ? {} : { wait: `the element is ${isDisabled ? 'not enabled' : 'enabled'}` };
        }

        const readonly = isReadonly(field);

        if (readonly === null) {
            return notEditable;
        }

        return isDisabled || readonly ? { wait: `the element is not ${isDisabled ? 'enabled' : 'editable'}` } : {};
    };

    // As `selectText()` of Playwright: the text of the field, or of the field of its label, is
    // selected and gets the focus; of any other element, its editing host gets the focus.
    const selectText = (force) => {
        if (!force && !visible(element)) {
            return { wait: 'the element is not visible' };
        }

        const field = retarget();

        if (field.nodeName === 'INPUT') {
            field.select();
            field.focus();
        } else if (field.nodeName === 'TEXTAREA') {
            field.selectionStart = 0;
            field.selectionEnd = field.value.length;
            field.focus();
        } else {
            let host = field;

            while (host.isContentEditable && host.parentElement?.isContentEditable) {
                host = host.parentElement;
            }

            host.focus();
            getSelection().selectAllChildren(field);
        }

        return {};
    };

    // As `fill()` of Playwright: the field, or the field of its label, is filled once the element is
    // visible and the field enabled and not read-only. An input of a type in `set` gets the value at
    // once; any other field gets its text selected, for the inserted value to replace it. `force`
    // skips the checks.
    const fill = ({ value, force }) => {
        const field = retarget();
        const readonly = isReadonly(field);

        // As `waitForFrameVisible` of Playwright for `fill()` and `selectOption()`.
        if (!force && !frameVisible) {
            return { wait: 'the element is inside a hidden frame' };
        }

        if (!force && !visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (!force && disabled(field)) {
            return { wait: 'the element is not enabled' };
        }

        if (!force && readonly === null) {
            return notEditable;
        }

        if (!force && readonly) {
            return { wait: 'the element is not editable' };
        }

        if (!force && inert(field)) {
            return { wait: 'the element is inert' };
        }

        if (field.nodeName === 'INPUT') {
            const type = field.type.toLowerCase();
            const set = ['color', 'date', 'time', 'datetime-local', 'month', 'range', 'week'];

            if (!set.includes(type) && !['', 'email', 'number', 'password', 'search', 'tel', 'text', 'url'].includes(type)) {
                return { error: `Input of type "${type}" cannot be filled` };
            }

            if (type === 'number' && isNaN(Number(value.trim()))) {
                return { error: 'Cannot type text into input[type=number]' };
            }

            if (set.includes(type)) {
                field.focus();
                field.value = value.trim();
                field.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));

                return { input: false };
            }

            field.select();
        } else if (field.nodeName === 'TEXTAREA') {
            field.selectionStart = 0;
            field.selectionEnd = field.value.length;
        } else if (field.isContentEditable) {
            const range = document.createRange();
            range.selectNodeContents(field);
            getSelection().removeAllRanges();
            getSelection().addRange(range);
        } else {
            return { error: 'Element is not an <input>, <textarea> or [contenteditable] element' };
        }

        field.focus();

        return { input: true };
    };

    // As `selectOptions()` of Playwright, once the element is visible and the field enabled: each
    // choice picks the first option that has all it names, or each one in a `multiple` select.
    // `force` skips the checks.
    const selectOptions = ({ options, force }) => {
        const field = retarget();

        if (!force && !frameVisible) {
            return { wait: 'the element is inside a hidden frame' };
        }

        if (!force && !visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (!force && disabled(field)) {
            return { wait: 'the element is not enabled' };
        }

        if (!force && inert(field)) {
            return { wait: 'the element is inert' };
        }

        if (field.nodeName !== 'SELECT') {
            return { error: 'Element is not a <select> element' };
        }

        const chosen = [];
        let remaining = options;

        for (const [index, option] of [...field.options].entries()) {
            const labelled = (label) => label === option.label || normalize(label) === normalize(option.label);
            const wanted = ({ element: chosenElement, valueOrLabel, value, label, index: position }) => (chosenElement === undefined || world.__cdpObjects?.[chosenElement] === option)
                && (valueOrLabel === undefined || valueOrLabel === option.value || labelled(valueOrLabel))
                && (value === undefined || value === option.value) && (label === undefined || labelled(label)) && (position === undefined || position === index);

            if (!remaining.some(wanted)) {
                continue;
            }

            if (disabled(option)) {
                return { wait: 'the option being selected is not enabled' };
            }

            chosen.push(option);
            remaining = field.multiple ? remaining.filter((choice) => !wanted(choice)) : [];

            if (!field.multiple) {
                break;
            }
        }

        if (remaining.length > 0) {
            return { wait: 'did not find some options' };
        }

        // As Playwright: no option is selected, then each chosen one.
        field.value = undefined;
        chosen.forEach((option) => {
            option.selected = true;
        });
        field.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));

        return { value: chosen.map((option) => option.value) };
    };

    // As the state `checked` of Playwright: an input of the type `checkbox` or `radio`, or an
    // element with `aria-checked` and a role that allows it. An input also tells whether it is
    // `indeterminate`, which pest-plugin-browser reads apart from the state.
    const checked = (node = element) => {
        const field = retarget(node);

        if (field.nodeName === 'INPUT' && ['checkbox', 'radio'].includes(field.type)) {
            return { checked: field.checked, radio: field.type === 'radio', indeterminate: field.indeterminate };
        }

        if (checkedRoles.includes(roleOf(field))) {
            return { checked: (field.getAttribute('aria-checked') ?? '').toLowerCase() === 'true', radio: false };
        }

        return { error: 'Not a checkbox or radio button' };
    };

    // As `focusNode()` of Playwright. Before a press or the keys of a text, an input that did not
    // have the focus gets the caret at its start; `keepSelection` leaves it. The focus of its
    // document or shadow root decides, as the page emulates the focus of the window.
    const focus = (keepSelection) => {
        if (element.nodeType !== Node.ELEMENT_NODE) {
            return { error: 'Node is not an element' };
        }

        const root = element.getRootNode();
        const focused = root.activeElement === element;

        if (element.isContentEditable && !focused) {
            root.activeElement?.blur?.();
        }

        element.focus();

        if (!keepSelection && !focused && element.nodeName === 'INPUT') {
            try {
                element.setSelectionRange(0, 0);
            } catch {
                // An input of a type such as `email` has no selection.
            }
        }

        return {};
    };

    const transfer = (payloads) => {
        const files = new DataTransfer();

        for (const { name, mimeType, buffer, lastModifiedMs } of payloads) {
            files.items.add(new File([Uint8Array.from(atob(buffer), (character) => character.charCodeAt(0))], name, { type: mimeType, lastModified: lastModifiedMs }));
        }

        return files;
    };

    // As the check of `_setInputFiles()` of Playwright: the field of the element, which need not be
    // visible, takes these files. The frame in PHP reads the field in this world for paths.
    const fileInput = ({ multiple = false, directory = false } = {}) => {
        const field = retarget();

        if (field.nodeName !== 'INPUT') {
            return { error: 'Node is not an HTMLInputElement' };
        }

        if (multiple && !field.multiple && !field.webkitdirectory) {
            return { error: 'Non-multiple file input can only accept single file' };
        }

        if (directory && !field.webkitdirectory) {
            return { error: 'File input does not support directories, pass individual files instead' };
        }

        if (!directory && field.webkitdirectory) {
            return { error: '[webkitdirectory] input requires passing a path to a directory' };
        }

        if (field.type !== 'file') {
            return { error: 'Not an input[type=file] element' };
        }

        world.__cdpFrameOwners = [field];

        return {};
    };

    // As `setInputFiles()` of Playwright with the payloads of files, then `input` and `change`.
    const files = (payloads) => {
        const checkedInput = fileInput({ multiple: payloads.length > 1 });

        if (checkedInput.error !== undefined) {
            return checkedInput;
        }

        const field = retarget();
        field.files = transfer(payloads).files;
        field.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));

        return {};
    };

    // As `_drop()` of Playwright: the drag events with the files and the data at the point.
    const drop = ({ payloads, data, x, y }) => {
        const dataTransfer = transfer(payloads);
        data.forEach(({ mimeType, value }) => dataTransfer.setData(mimeType, value));
        const send = (type) => element.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, composed: true, clientX: x, clientY: y, dataTransfer }));
        send('dragenter');

        if (send('dragover')) {
            send('dragleave');

            return { error: 'Drop target did not accept the drop — its dragover handler did not call preventDefault()' };
        }

        send('drop');

        return {};
    };

    // As `inputValue()` of Playwright: the value of the field, or of the field of its label.
    const inputValue = () => {
        const field = element && retarget();

        return ['INPUT', 'TEXTAREA', 'SELECT'].includes(field?.nodeName) ? { value: field.value } : { error: 'Node is not an <input>, <textarea> or <select> element' };
    };

    // As `isChecked()` of each match in turn, as pest-plugin-browser asks them: the first that is
    // checked, or that is not a checkbox or a radio, decides.
    const anyChecked = () => {
        for (const node of elements) {
            const state = checked(node);

            if (state.error !== undefined || state.checked) {
                return state;
            }
        }

        return { checked: false };
    };

    // As `innerText()` of Playwright, which only an element of HTML has.
    const innerTexts = (nodes) => (nodes.some((node) => node.namespaceURI !== 'http://www.w3.org/1999/xhtml')
        ? { error: 'Node is not an HTMLElement' }
        : { value: nodes.map((node) => node.innerText) });

    // As `Highlight` of Playwright: a pane over the page, whose shadow root the page cannot read.
    // `draw()` puts a box of the colour over each element, with the label under it.
    const overlay = () => {
        const pane = document.createElement('x-pw-glass');
        pane.setAttribute('popover', 'manual');
        Object.assign(pane.style, {
            inset: '0', width: '100%', height: '100%', maxWidth: 'none', maxHeight: 'none', padding: '0', margin: '0', border: 'none',
            overflow: 'visible', pointerEvents: 'none', display: 'flex', backgroundColor: 'transparent',
        });
        const root = pane.attachShadow({ mode: 'closed' });
        const sheet = new CSSStyleSheet();
        sheet.replaceSync(`
            :host { font-size: 13px; font-family: system-ui, "Ubuntu", "Droid Sans", sans-serif; color: #333; color-scheme: light; }
            x-pw-highlight { position: absolute; }
            x-pw-tooltip { position: absolute; top: 0; left: 0; display: flex; flex-direction: column; max-width: 600px; overflow: hidden; font-size: 12.8px; line-height: 1.5; background-color: white; border-radius: 6px; box-shadow: 0 0.5rem 1.2rem rgba(0, 0, 0, .3); }
            x-pw-tooltip-line { display: flex; max-width: 600px; padding: 6px; }
        `);
        root.adoptedStyleSheets.push(sheet);
        document.documentElement.append(pane);
        pane.showPopover();
        let drawn = null;

        const draw = (nodes, color, label = null, css = '') => {
            const boxes = nodes.map((node) => node.getBoundingClientRect());
            const state = JSON.stringify([color, boxes]);

            if (state === drawn) {
                return;
            }

            drawn = state;
            root.replaceChildren();

            for (const [index, box] of boxes.entries()) {
                const cover = document.createElement('x-pw-highlight');
                Object.assign(cover.style, { backgroundColor: color, left: `${box.x}px`, top: `${box.y}px`, width: `${box.width}px`, height: `${box.height}px` });
                cover.style.cssText += css;
                root.append(cover);

                if (label === null) {
                    continue;
                }

                const tooltip = document.createElement('x-pw-tooltip');
                const line = document.createElement('x-pw-tooltip-line');
                line.textContent = boxes.length > 1 ? `${label} [${index + 1} of ${boxes.length}]` : label;
                tooltip.append(line);
                root.append(tooltip);

                // As `tooltipPosition()`: under the box, else above it, else at the end of the page.
                const { offsetWidth: width, offsetHeight: height } = tooltip;
                const left = Math.min(Math.max(5, box.left), pane.offsetWidth - width - 5);
                let top = Math.max(0, box.bottom) + 5;

                if (top + height > pane.offsetHeight - 5) {
                    top = Math.max(0, box.top) > height + 5 ? Math.max(0, box.top) - height - 5 : pane.offsetHeight - 5 - height;
                }

                Object.assign(tooltip.style, { left: `${left}px`, top: `${top}px` });
            }
        };

        return { pane, draw };
    };

    const hideHighlight = () => world.__cdpHighlights?.get(JSON.stringify(chain))?.remove();

    // As `setElementHighlights()` of Playwright: the matches are found again at each frame, until
    // the pane or the document is gone. A highlight takes the place of the one of the same chain.
    const highlight = async ({ label, style }) => {
        hideHighlight();
        const { pane, draw } = overlay();
        world.__cdpHighlights ??= new Map();
        world.__cdpHighlights.set(JSON.stringify(chain), pane);

        const tick = async () => {
            if (!pane.isConnected) {
                return;
            }

            const { nodes = [] } = await engine(chain, 'nodes', null, false, frameVisible, custom, isolated, world);
            const targets = nodes.filter((node) => node.nodeName !== 'X-PW-GLASS');
            draw(targets, targets.length > 1 ? '#f6b26b7f' : '#6fa8dc7f', label, style);
            world.requestAnimationFrame(tick);
        };

        await tick();
    };

    const answer = { count: elements.length };

    // The state of the box that `point` kept for `check()` and `uncheck()`: the click can change
    // what the selector matches.
    if (operation === 'clicked state') {
        const box = world.__cdpClicked;

        return box?.isConnected ? { count: 1, ...checked(box) } : { count: 0 };
    }

    // What the operations of `inspect.js` need.
    const tools = () => ({
        ...treeTools, SelectorError, element, elements, shown, textOf, parentOf, retarget, isReadonly, notEditable, checked,
        accessibleName, accessibleDescription, idRefs, labelledByElements, labelsOf,
        closestCrossShadow, parseSelector, parseAttributeSelector, stringify, eachPart, engines, querySelectorAll, serialize: engine.serialize, revive: engine.revive,
    });

    // These take each match, or none.
    switch (operation) {
        case 'nodes':
            return { ...answer, nodes: elements };
        case 'highlight':
            await highlight(argument);

            return answer;
        case 'hide highlight':
            hideHighlight();

            return answer;
        case 'evaluate':
            // An empty chain stands for no element.
            return { ...answer, value: await globalThis.eval(`(${argument})`)(chain.length === 0 ? [] : elements, world.__cdpObjects) };
    }

    // As `waitForSelector()` of Playwright, a wait inside a handle fails once its element left the page.
    if (operation === 'first visible' && handle?.isConnected === false) {
        return { ...answer, error: 'Element is not attached to the DOM' };
    }

    // A strict locator with more than one match fails at once, as in Playwright: no action, such
    // as a scroll into view, happens before.
    if (element === undefined || (strict && elements.length > 1)) {
        return answer;
    }

    // As `assertDone()` of Playwright: an action on a handle fails once its element left the page.
    // Such an element is hidden and stable, its text stays readable, and its field takes files.
    const attached = ['blur', 'checked', 'drop', 'editable', 'enabled', 'fill', 'focus', 'point', 'screenshot', 'scrollable', 'select', 'select text', 'state', 'target'];

    if (element === null && operation === 'first visible') {
        return { ...answer, visible: false };
    }

    if (element === null && operation === 'input value') {
        return { ...answer, ...inputValue() };
    }

    if (element === null || (!element.isConnected && attached.includes(operation))) {
        return ['hidden', 'stable'].includes(argument) ? answer : { ...answer, error: 'Element is not attached to the DOM' };
    }

    switch (operation) {
        case 'evaluate until true':
            return globalThis.eval(`(${argument})`)(element, world.__cdpObjects) ? answer : { ...answer, wait: 'the function gives no value that is true' };
        case 'visible':
            return { ...answer, visible: elements.some(shown) };
        case 'first visible':
            // For the handle that `waitForElement()` in PHP gives.
            world.__cdpFrameOwners = [element];

            return { ...answer, visible: shown(element) };
        case 'owners':
            // For `contentFrames()` of the frame in PHP, which reads them in this world.
            world.__cdpFrameOwners = elements;

            return { ...answer, visible: elements.map(shown) };
        case 'attribute':
            return { ...answer, value: element.getAttribute(argument) };
        case 'text':
            return { ...answer, value: element.textContent };
        case 'inner html':
            return { ...answer, value: element.innerHTML };
        case 'inner text': {
            const { error, value: [value] = [] } = innerTexts([element]);

            return { ...answer, value, error };
        }
        case 'all texts':
            return { ...answer, value: elements.map((node) => node.textContent) };
        case 'all inner texts':
            return { ...answer, ...innerTexts(elements) };
        case 'state':
            return { ...answer, ...(await inState(argument)) };
        case 'scrollable':
            return { ...answer, ...(await scrollable()) };
        case 'select text':
            return { ...answer, ...selectText(argument) };
        case 'enabled':
            return { ...answer, disabled: disabled(retarget()) };
        case 'editable':
            // As pest-plugin-browser: an element that no text goes into is not editable.
            return { ...answer, editable: isReadonly(retarget()) === false && !disabled(retarget()), refused: isReadonly(retarget()) === null ? notEditable.error : null };
        case 'focused':
            return { ...answer, focused: elements.some((node) => node.getRootNode().activeElement === node) };
        case 'point':
            return { ...answer, ...(await point(argument)) };
        case 'screenshot':
            return { ...answer, ...(await screenshot()) };
        case 'mask':
            overlay().draw(elements, argument);

            return answer;
        case 'fill':
            return { ...answer, ...fill(argument) };
        case 'select':
            return { ...answer, ...selectOptions(argument) };
        case 'checked':
            return { ...answer, ...checked() };
        case 'any checked':
            return { ...answer, ...anyChecked() };
        case 'focus':
            return { ...answer, ...focus(argument === true) };
        case 'file input':
            return { ...answer, ...fileInput(argument ?? undefined) };
        case 'files':
            return { ...answer, ...files(argument) };
        case 'drop':
            return { ...answer, ...drop(argument) };
        case 'blur':
            element.blur?.();

            return element.nodeType === Node.ELEMENT_NODE ? answer : { ...answer, error: 'Node is not an element' };
        case 'input value':
            return { ...answer, ...inputValue() };
        default:
            return { ...answer, ...(await engine.inspect?.(tools(), operation, argument)) };
    }
})
