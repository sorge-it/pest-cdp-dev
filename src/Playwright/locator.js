// SPDX-FileCopyrightText: 2017 Google Inc.
// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: Pest and contributors
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: translated from TypeScript and shortened; sources in THIRD-PARTY-NOTICES.md.

// The selector engine and action checks of Playwright that `Locator` needs, in an isolated world.
// A selector is CSS or `internal:text="…"i` or `"…"s`, with `nth` of `>> nth=N`, or a list of them
// for a guess. The scopes are the locators before `>>` of a chain, the outermost first. Each call
// counts the matches and answers for the first, or for each match where a read asks for it
// (`visible`, `focused`, `any checked`), which `Locator` sends without a strict check. A strict
// locator with more than one match only counts them.
async (selector, nth, operation, argument, scopes, strict) => {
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
            if (root.nodeName === 'INPUT' && (root.type === 'submit' || root.type === 'button')) {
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

    // Every element under the root in order, also those in open shadow roots, the root's own shadow
    // root included.
    const everyElement = (root) => {
        const elements = [];
        const visit = (node) => {
            for (const element of node.querySelectorAll('*')) {
                elements.push(element);

                if (element.shadowRoot) {
                    visit(element.shadowRoot);
                }
            }
        };

        visit(root);

        if (root.shadowRoot) {
            visit(root.shadowRoot);
        }

        return elements;
    };

    // As the text engine of Playwright: an element matches when its text does and none of its
    // children's does on its own; inside an element that does not match, nothing is searched.
    const byText = (body, root) => {
        const exact = body.endsWith('s');
        const wanted = normalize(JSON.parse(body.slice(0, -1)));
        const lower = wanted.toLowerCase();
        const matches = exact
            ? (text) => (wanted === '' && text.immediate.length === 0) || text.normalized === wanted
            : (text) => text.normalized.toLowerCase().includes(lower);
        const kind = (element) => {
            if (skipped(element) || !matches(textOf(element))) {
                return 'none';
            }

            for (let child = element.firstElementChild; child; child = child.nextElementSibling) {
                if (matches(textOf(child))) {
                    return 'selfAndChildren';
                }
            }

            return element.shadowRoot && matches(textOf(element.shadowRoot)) ? 'selfAndChildren' : 'self';
        };
        const found = [];
        let missed = null;

        // As in Playwright, the element of a scope is a candidate too, before the elements in it.
        for (const element of [...(root.nodeType === Node.ELEMENT_NODE ? [root] : []), ...everyElement(root)]) {
            if (!exact && missed !== null && missed.contains(element)) {
                continue;
            }

            const match = kind(element);

            if (match === 'none') {
                missed = element;
            } else if (match === 'self') {
                found.push(element);
            }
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

    // As the CSS parser of Playwright: complex selectors, each a list of compounds with the
    // combinator to the next, `''` for a descendant. A top-level `:scope`, also before a leading
    // combinator, sets `scoped`; `:has()`, `:is()`, `:where()` and `:not()` become `functions`.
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

        for (let i = 0; i < css.length; i++) {
            const char = css[i];

            // A comment is no part of the selector.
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

            const pseudo = depth === 0 && quote === null ? /^:(has|is|where|not)\(/i.exec(css.slice(i, i + 7)) : null;

            if (pseudo !== null) {
                const end = closing(css, i + pseudo[0].length - 1);

                if (end === -1) {
                    throw invalid();
                }

                if (pending !== null) {
                    list.at(-1).at(-1).combinator = pending === ' ' ? '' : pending;
                    pending = null;
                }

                compound.functions.push({ name: pseudo[1].toLowerCase(), args: parse(css.slice(i + pseudo[0].length, end), whole), source: css.slice(i, end + 1) });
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

            if (pending !== null) {
                list.at(-1).at(-1).combinator = pending === ' ' ? '' : pending;
                pending = null;
            }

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

    // As the evaluator of Playwright: a context is the scope of a search, which no compound
    // matches, and the origin that `:scope` matches when the scope was widened. One context per
    // scope and origin.
    const contexts = new Map();
    const contextOf = (scope, origin = null) => remember(contexts, scope, origin, () => ({ scope, origin, up: new Map(), matches: new Map() }));
    const scopeOf = (context) => {
        const element = context.origin ?? context.scope;

        return element.nodeType === Node.DOCUMENT_NODE ? element.documentElement : element;
    };
    // As `_expandContextForScopeMatching` of Playwright: with `:scope` in a complex, the search
    // starts at the parent of an element scope, so that the element itself can match.
    const widen = (context, complex) => {
        const parent = context.scope.nodeType === Node.ELEMENT_NODE && complex.some((compound) => compound.scoped) ? parentOf(context.scope) : null;

        return parent === null ? context : contextOf(parent, context.origin ?? context.scope);
    };

    // As `_matchesParents` of Playwright: the compounds before the last match up the tree to the
    // scope; the host of a shadow root is the parent of its elements.
    const up = (node, complex, index, context) => index < 0 || remember(context.up, complex[index], node, () => {
        const { combinator } = complex[index];
        const step = (each) => (each === context.scope ? null : (combinator === '+' || combinator === '~' ? each.previousElementSibling : parentOf(each)));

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
    const satisfies = (node, compound, context) => (!compound.scoped || node === scopeOf(context))
        && (compound.selector === '' || test(node, compound.selector))
        && compound.functions.every(({ name, args }) => {
            // As `hasEngine` of Playwright: the element is the scope, the origin stays.
            if (name === 'has') {
                return args.some((complex) => exists(complex, contextOf(node, context.origin)));
            }

            const any = args.some((complex) => {
                const widened = widen(context, complex);

                return matches(node, complex.at(-1), widened) && up(node, complex, complex.length - 2, widened);
            });

            return name === 'not' ? !any : any;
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
        const visit = function* (node) {
            yield* node.querySelectorAll(css);

            if (node.shadowRoot) {
                yield* visit(node.shadowRoot);
            }

            for (const each of node.querySelectorAll('*')) {
                if (each.shadowRoot) {
                    yield* visit(each.shadowRoot);
                }
            }
        };
        // As `_querySimple` of Playwright: when the last compound has no CSS but `*`, its first
        // `:is()` or `:where()` gives the candidates.
        const first = last.selector === '' || last.selector === '*' ? last.functions.find(({ name }) => name === 'is' || name === 'where') : undefined;

        if (last.scoped) {
            yield scopeOf(context);
        } else if (first !== undefined) {
            yield* list(first.args, context);
        } else if (any && complex.length > 1 && head.scoped && context.origin !== null) {
            // For `:has()`, whether there is a match counts, not its order: a complex that starts
            // at `:scope` looks only under the scope, or with `+` and `~` in the elements after it.
            const origin = scopeOf(context);

            if (head.combinator === '>' || head.combinator === '') {
                yield* visit(origin);
            }

            // `:scope + x` looks at the next element only; a longer complex also at the later ones.
            const all = head.combinator === '~' || complex.length > 2;

            for (let next = head.combinator === '+' || head.combinator === '~' ? origin.nextElementSibling : null; next !== null; next = all ? next.nextElementSibling : null) {
                if (test(next, css)) {
                    yield next;
                }

                // In `:scope + x` and `:scope ~ x`, only a sibling can match.
                if (complex.length > 2) {
                    yield* visit(next);
                }
            }
        } else {
            yield* visit(context.scope);
        }
    }

    // As `query` of Playwright, a candidate is not checked against the scope: only `:scope` gives
    // the scope as a candidate.
    const accepts = (node, complex, context) => satisfies(node, complex.at(-1), context) && up(node, complex, complex.length - 2, context);
    const select = (complex, outer) => {
        const context = widen(outer, complex);

        return [...candidates(complex, context, false)].filter((node) => accepts(node, complex, context));
    };
    const exists = (complex, outer) => {
        const context = widen(outer, complex);

        for (const node of candidates(complex, context, true)) {
            if (accepts(node, complex, context)) {
                return true;
            }
        }

        return false;
    };
    // As `isEngine` of Playwright: the matches of a list come in the order of the tree.
    const list = (complexes, context) => {
        const all = complexes.flatMap((complex) => select(complex, context));

        return complexes.length === 1 ? all : sorted(all);
    };

    // Without an open shadow root in the document, the browser finds what the engine finds, in the
    // same order, and faster. Not so for `:scope`, a `:has()` in a `:has()`, and `:has(> x)` on
    // `<html>`, where the engine finds no child; `tr:has(> td)` it reads as the engine does.
    const plain = (complexes, relative = false, inside = false) => complexes.every((complex) => complex.every((compound) => (!compound.scoped || (relative && compound.implied === true))
        && compound.functions.every(({ name, args }) => !(inside && name === 'has') && plain(args, name === 'has' && !relative, inside || name === 'has'))));
    const rooted = (complexes) => complexes.some((complex) => complex.some((compound) => compound.functions.some(({ name, args, source }) => rooted(args)
        || (name === 'has' && args.some((each) => each[0].implied === true && each[0].combinator === '>') && document.documentElement.matches(source)))));
    let hosts = null;
    const byCss = (part, root) => {
        const complexes = parse(part);

        if (root === document && plain(complexes)) {
            const walker = document.createTreeWalker(document, NodeFilter.SHOW_ELEMENT);

            for (let node = walker.nextNode(); hosts === null && node !== null; node = walker.nextNode()) {
                hosts = node.shadowRoot !== null ? true : null;
            }

            hosts ??= false;
        }

        return root === document && hosts === false && plain(complexes) && !rooted(complexes) ? [...document.querySelectorAll(part)] : list(complexes, contextOf(root));
    };

    // The end of the interceptor after a click: it needs no element, and the click may have left
    // the document of the selector.
    if (operation === 'hit') {
        const state = window.__cdpHitTarget;
        delete window.__cdpHitTarget;
        state?.end();

        return { count: 0, blocked: state?.blocked ?? null };
    }

    // Each match of the part under the roots, once. Then, as the nth engine of Playwright, the match
    // at the index, from the end when it is negative. In a guess, the first part with a match counts.
    const find = (part, index, roots) => {
        if (Array.isArray(part)) {
            for (const each of part) {
                const found = find(each, index, roots);

                if (found.length > 0) {
                    return found;
                }
            }

            return [];
        }

        const all = [...new Set(roots.flatMap((root) => (part.startsWith('internal:text=')
            ? byText(part.slice('internal:text='.length), root)
            : byCss(part, root))))];

        return index === null ? all : [all.at(index)].filter((node) => node !== undefined);
    };
    const elements = find(selector, nth, scopes.reduce((roots, [part, index]) => find(part, index, roots), [document]));
    const element = elements[0];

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

    const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));
    const describe = (node) => (node instanceof Element ? node.outerHTML.slice(0, 200).split('>')[0] + '>' : 'nothing');

    // As the hit target interceptor of Playwright: the first trusted event of a click, or the
    // `mousemove` of a hover, decides. If it reaches another element, as the page moved after the
    // check, it and each later one are stopped. Otherwise a later one, such as the click a label
    // hands to its input, passes. A trial stops each event.
    const intercept = (target, action, trial) => {
        const events = action === 'hover' ? ['mousemove'] : ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'click', 'auxclick', 'dblclick', 'contextmenu'];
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

        for (const type of events) {
            window.addEventListener(type, listener, { capture: true });
        }

        state.end = () => events.forEach((type) => window.removeEventListener(type, listener, { capture: true }));
        window.__cdpHitTarget?.end();
        window.__cdpHitTarget = state;
    };

    // The upper-case tag; a field named `tagName` hides that property of its form.
    const tagOf = (node) => (node instanceof HTMLFormElement ? 'FORM' : String(node.tagName).toUpperCase());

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

    // The valid roles of Playwright, and those of them that take `aria-disabled`.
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
    // As Playwright 1.65.1, the role is read in lower case, and so are `aria-checked` and
    // `aria-readonly` in `checked()` and `fill()`.
    const explicitRole = (node) => (node.getAttribute('role') ?? '').toLowerCase().split(' ').map((role) => role.trim()).find((role) => validRoles.includes(role)) ?? null;
    const presentational = (role) => role === 'none' || role === 'presentation';
    const closestTable = (node) => {
        for (let each = node; each; each = each.getRootNode().host) {
            const table = each.closest('table');

            if (table !== null) {
                return table;
            }
        }

        return null;
    };

    // As `hasPresentationConflictResolution()` of Playwright: a focusable element, or one with a
    // global ARIA attribute, keeps its implicit role under `none` or `presentation`.
    const global = [['aria-atomic'], ['aria-busy'], ['aria-controls'], ['aria-current'], ['aria-describedby'], ['aria-details'], ['aria-dropeffect'], ['aria-flowto'],
        ['aria-grabbed'], ['aria-hidden'], ['aria-keyshortcuts'],
        ['aria-label', ['caption', 'code', 'deletion', 'emphasis', 'generic', 'insertion', 'paragraph', 'presentation', 'strong', 'subscript', 'superscript']],
        ['aria-labelledby', ['caption', 'code', 'deletion', 'emphasis', 'generic', 'insertion', 'paragraph', 'presentation', 'strong', 'subscript', 'superscript']],
        ['aria-live'], ['aria-owns'], ['aria-relevant'], ['aria-roledescription', ['generic']]];
    const focusable = (node) => {
        const tag = tagOf(node);
        const native = ['BUTTON', 'DETAILS', 'SELECT', 'TEXTAREA'].includes(tag)
            || (['A', 'AREA'].includes(tag) && node.hasAttribute('href'))
            || (tag === 'INPUT' && !node.hidden);

        return !nativelyDisabled(node) && (native || !Number.isNaN(Number(String(node.getAttribute('tabindex')))));
    };
    const resolvesConflict = (node, role) => focusable(node) || global.some(([name, prohibited]) => !(prohibited ?? []).includes(role ?? '') && node.hasAttribute(name));

    // As `getImplicitAriaRole()` of Playwright, for the tags whose implicit role takes
    // `aria-disabled`.
    const tagTakes = (node) => {
        const tag = tagOf(node);

        if (['A', 'AREA'].includes(tag)) {
            return node.hasAttribute('href');
        }

        if (tag === 'INPUT') {
            return node.type.toLowerCase() !== 'hidden';
        }

        if (tag === 'TD') {
            const table = closestTable(node);

            return table !== null && ['grid', 'treegrid'].includes(explicitRole(table));
        }

        if (tag === 'TH') {
            // A header without a scope that is the only cell of the only row heads nothing.
            const row = node.parentElement !== null && tagOf(node.parentElement) === 'TR' ? node.parentElement : null;
            const alone = !node.nextElementSibling && !node.previousElementSibling && row !== null && (closestTable(row)?.rows.length ?? 2) <= 1;

            return ['col', 'colgroup', 'row', 'rowgroup'].includes(node.getAttribute('scope')) || !alone;
        }

        return ['BUTTON', 'DATALIST', 'DETAILS', 'FIELDSET', 'HR', 'OPTGROUP', 'OPTION', 'SELECT', 'TEXTAREA', 'TR'].includes(tag);
    };

    // The implicit role, unless a row, a cell or a header takes the role `none` or `presentation`
    // of its table, as Playwright passes it on.
    const inherits = { TD: ['TR'], TH: ['TR'], TR: ['THEAD', 'TBODY', 'TFOOT', 'TABLE'], THEAD: ['TABLE'], TBODY: ['TABLE'], TFOOT: ['TABLE'] };
    const implicitTakes = (node) => {
        if (!tagTakes(node)) {
            return false;
        }

        for (let each = node, parent = parentOf(each); parent !== null && (inherits[tagOf(each)] ?? []).includes(tagOf(parent)); each = parent, parent = parentOf(each)) {
            const role = explicitRole(parent);

            if (presentational(role) && !resolvesConflict(parent, role)) {
                return false;
            }
        }

        return true;
    };

    // Whether the role of the element, as `getAriaRole()` of Playwright computes it, takes
    // `aria-disabled`: its first valid explicit role, else its implicit role.
    const takesAriaDisabled = (node) => {
        const role = explicitRole(node);

        if (role === null) {
            return implicitTakes(node);
        }

        // An implicit role that takes `aria-disabled` is never one that prohibits a global attribute.
        return presentational(role) ? implicitTakes(node) && resolvesConflict(node, null) : disabledRoles.includes(role);
    };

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
    const disabled = (node) => nativelyDisabled(node) || (takesAriaDisabled(node) && ariaDisabled(node));

    // As `DOM.scrollIntoViewIfNeeded` with the rect of a position, which Playwright sends: each
    // scroll box around the element, and then the page, centres the point when it is out of view.
    const reveal = (point) => {
        const centre = (offset, start, size) => (offset < start || offset > start + size ? offset - (start + size / 2) : 0);

        for (let box = element.parentElement; box !== null && box !== document.body && box !== document.documentElement; box = box.parentElement) {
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

    // Where a click, a hover, a drag or a drop would land, or why it cannot yet: the checks of
    // Playwright before it. Only a click waits for an enabled element, or field of its label.
    // `force` skips the checks, `scroll` false the scroll, and a drop checks the target only once.
    const point = async ({ action, position = null, force = false, scroll = true, trial = false }) => {
        if (!force && !visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (!force && action === 'click' && disabled(retarget())) {
            return { wait: 'the element is not enabled' };
        }

        // As `_offsetPoint()` of Playwright: a position counts from the padding box.
        const at = () => {
            const rect = element.getBoundingClientRect();
            const style = getComputedStyle(element);

            return { left: rect.left + parseInt(style.borderLeftWidth, 10) + position.x, top: rect.top + parseInt(style.borderTopWidth, 10) + position.y, width: 0, height: 0 };
        };
        const target = () => {
            const rect = position === null ? element.getBoundingClientRect() : at();

            return { top: rect.top, left: rect.left, bottom: rect.top + rect.height, right: rect.left + rect.width };
        };
        const inside = (box) => box.top >= 0 && box.left >= 0 && box.bottom <= innerHeight && box.right <= innerWidth;

        // As Playwright: the element, or the point of a position in its border box.
        if (scroll && !inside(target()) && position === null) {
            element.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
        } else if (scroll && !inside(target())) {
            reveal(() => {
                const rect = element.getBoundingClientRect();

                return { x: rect.left + position.x, y: rect.top + position.y };
            });
        }

        if (!force) {
            const box = () => {
                const rect = element.getBoundingClientRect();

                return [rect.top, rect.left, rect.width, rect.height].join();
            };

            await frame();
            const before = box();
            await frame();

            if (box() !== before) {
                return { wait: 'the element is not stable' };
            }
        }

        const rects = [...element.getClientRects()];

        if (rects.length === 0) {
            return force ? { error: 'Element is not visible' } : { wait: 'the element is not visible' };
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
                return force ? { error: 'Element is outside of the viewport' } : { wait: 'the element is outside of the viewport' };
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

        for (let node = hit; node !== null; node = node.parentNode ?? node.host ?? null) {
            if (node === element) {
                // As Playwright: at a drop, the dragged element may stay under the mouse, so the
                // events are not checked.
                if (action !== 'drop') {
                    intercept(element, action, trial);
                }

                return { x, y };
            }
        }

        return { wait: `${describe(hit)} receives the ${action} instead` };
    };

    // As `retarget()` of Playwright with `follow-label`: the element, or the field of its label.
    const retarget = (node = element) => {
        let field = node;

        if (!field.matches('input, textarea, select') && !field.isContentEditable) {
            field = field.closest('button, [role=button], [role=checkbox], [role=radio]') ?? field;
        }

        if (!field.matches('a, input, textarea, button, select, [role=link], [role=button], [role=checkbox], [role=radio]') && !field.isContentEditable) {
            field = field.closest('label')?.control ?? field;
        }

        return field;
    };

    // As `fill()` of Playwright: the field, or the field of its label, is filled once the element is
    // visible and the field enabled and not read-only. An input of a type in `set` gets the value at
    // once; any other field gets its text selected, for the inserted value to replace it.
    const fill = (value) => {
        const field = retarget();

        // As `getReadonly()` of Playwright, but only by an explicit `role`, not an implicit one.
        const roles = ['checkbox', 'combobox', 'grid', 'gridcell', 'listbox', 'radiogroup', 'slider', 'spinbutton', 'textbox', 'columnheader', 'rowheader', 'searchbox', 'switch', 'treegrid'];
        let readonly = null;

        if (field.matches('input, textarea, select')) {
            readonly = field.hasAttribute('readonly');
        } else if (roles.includes(explicitRole(field))) {
            readonly = (field.getAttribute('aria-readonly') ?? '').toLowerCase() === 'true';
        } else if (field.isContentEditable) {
            readonly = false;
        }

        if (!visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (disabled(field)) {
            return { wait: 'the element is not enabled' };
        }

        if (readonly === null) {
            return { error: 'Element is not an <input>, <textarea>, <select> or [contenteditable] and does not have a role allowing [aria-readonly]' };
        }

        if (readonly) {
            return { wait: 'the element is not editable' };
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
                // The browser keeps the value of a colour in lower case.
                const wanted = type === 'color' ? value.trim().toLowerCase() : value.trim();
                field.focus();
                field.value = wanted;

                if (field.value !== wanted) {
                    return { error: 'Malformed value' };
                }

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
    // value picks the first option of that value or label, or each one in a `multiple` select.
    const selectOptions = (values) => {
        const field = retarget();

        if (!visible(element)) {
            return { wait: 'the element is not visible' };
        }

        if (disabled(field)) {
            return { wait: 'the element is not enabled' };
        }

        if (field.nodeName !== 'SELECT') {
            return { error: 'Element is not a <select> element' };
        }

        const chosen = [];
        let remaining = values;

        for (const option of field.options) {
            const wanted = (value) => value === option.value || value === option.label;

            if (!remaining.some(wanted)) {
                continue;
            }

            if (disabled(option)) {
                return { wait: 'the option being selected is not enabled' };
            }

            chosen.push(option);
            remaining = field.multiple ? remaining.filter((value) => !wanted(value)) : [];

            if (remaining.length === 0) {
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

        return {};
    };

    // As the state `checked` of Playwright: an input of the type `checkbox` or `radio`, or an
    // element with `aria-checked` and a role that allows it, here only an explicit one. An input
    // also tells whether it is `indeterminate`, which pest-plugin-browser reads apart from the state.
    const checked = (node = element) => {
        const field = retarget(node);

        if (field.nodeName === 'INPUT' && ['checkbox', 'radio'].includes(field.type)) {
            return { checked: field.checked, radio: field.type === 'radio', indeterminate: field.indeterminate };
        }

        if (['checkbox', 'menuitemcheckbox', 'option', 'radio', 'switch', 'menuitemradio', 'treeitem'].includes(explicitRole(field))) {
            return { checked: (field.getAttribute('aria-checked') ?? '').toLowerCase() === 'true', radio: false };
        }

        return { error: 'Not a checkbox or radio button' };
    };

    // As `focusNode()` of Playwright before a press or the keys of a text: an input that did not
    // have the focus gets the caret at its start. The focus of its document or shadow root
    // decides, as the page emulates the focus of the window.
    const focus = () => {
        const root = element.getRootNode();
        const focused = root.activeElement === element;

        if (element.isContentEditable && !focused) {
            root.activeElement?.blur?.();
        }

        element.focus();

        if (!focused && element.nodeName === 'INPUT') {
            try {
                element.setSelectionRange(0, 0);
            } catch {
                // An input of a type such as `email` has no selection.
            }
        }

        return {};
    };

    // As `setInputFiles()` of Playwright with the payloads of files: the field of the element, which
    // need not be visible, gets them, then `input` and `change`. Without payloads, only the checks.
    const files = (payloads) => {
        const field = retarget();

        if (field.nodeName !== 'INPUT') {
            return { error: 'Node is not an HTMLInputElement' };
        }

        if (field.webkitdirectory) {
            return { error: '[webkitdirectory] input requires passing a path to a directory' };
        }

        if (field.type !== 'file') {
            return { error: 'Not an input[type=file] element' };
        }

        if (payloads === null) {
            return {};
        }

        const transfer = new DataTransfer();

        for (const { name, mimeType, buffer } of payloads) {
            transfer.items.add(new File([Uint8Array.from(atob(buffer), (character) => character.charCodeAt(0))], name, { type: mimeType }));
        }

        field.files = transfer.files;
        field.dispatchEvent(new Event('input', { bubbles: true, composed: true }));
        field.dispatchEvent(new Event('change', { bubbles: true }));

        return {};
    };

    // As `inputValue()` of Playwright: the value of the field, or of the field of its label.
    const inputValue = () => {
        const field = retarget();

        return ['INPUT', 'TEXTAREA', 'SELECT'].includes(field.nodeName) ? { value: field.value } : { error: 'Node is not an <input>, <textarea> or <select> element' };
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

    const answer = { count: elements.length };

    // A strict locator with more than one match fails at once, as in Playwright: no action, such
    // as a scroll into view, happens before.
    if (element === undefined || (strict && elements.length > 1)) {
        return answer;
    }

    switch (operation) {
        case 'visible':
            return { ...answer, visible: elements.some(visible) };
        case 'first visible':
            return { ...answer, visible: visible(element) };
        case 'attribute':
            return { ...answer, value: element.getAttribute(argument) };
        case 'text':
            return { ...answer, value: element.textContent };
        case 'inner html':
            return { ...answer, value: element.innerHTML };
        case 'enabled':
            return { ...answer, disabled: disabled(retarget()) };
        case 'focused':
            return { ...answer, focused: elements.some((node) => node.getRootNode().activeElement === node) };
        case 'point':
            return { ...answer, ...(await point(argument)) };
        case 'fill':
            return { ...answer, ...fill(argument) };
        case 'select':
            return { ...answer, ...selectOptions(argument) };
        case 'checked':
            return { ...answer, ...checked() };
        case 'any checked':
            return { ...answer, ...anyChecked() };
        case 'focus':
            return { ...answer, ...focus() };
        case 'file input':
            return { ...answer, ...files(null) };
        case 'files':
            return { ...answer, ...files(argument) };
        case 'input value':
            return { ...answer, ...inputValue() };
        default:
            return answer;
    }
}
