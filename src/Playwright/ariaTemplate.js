// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: translated to JavaScript, with a reader of YAML of its own; see THIRD-PARTY-NOTICES.md.

// The template of `toMatchAriaSnapshot()` as the nodes that `inspect.js` compares, or the message of
// Playwright. The reader takes the YAML that people write for it: no anchors, tags or `? ` keys.
(function ariaTemplate(source) {
    class TemplateError extends Error {}

    const text = source.replaceAll('\r\n', '\n');
    let at = 0;

    const lineStart = (index) => text.lastIndexOf('\n', index - 1) + 1;
    const lineEnd = (index) => (text.indexOf('\n', index) === -1 ? text.length : text.indexOf('\n', index));
    const column = (index) => index - lineStart(index);
    const isEnd = (index) => index >= text.length || /\s/.test(text[index]);
    const isDash = () => text[at] === '-' && isEnd(at + 1);

    // As `prettifyError()` of the library `yaml`, which Playwright uses.
    const fail = (message, index = at) => {
        const start = lineStart(index);
        const line = text.slice(start, lineEnd(index));
        const before = start > 0 && /^ *$/.test(line.slice(0, index - start)) ? text.slice(lineStart(start - 1), start) : '';
        const picture = /[^ ]/.test(before + line) ? `:\n\n${before}${line}\n${' '.repeat(index - start)}^\n` : '';

        throw new TemplateError(`${message} at line ${text.slice(0, start).split('\n').length}, column ${index - start + 1}${picture}`);
    };

    // Goes over spaces, comments and, unless `inline`, line breaks to the next content.
    const skip = (inline = false) => {
        for (;;) {
            const start = at;
            at += /^[ \t]*/.exec(text.slice(at))[0].length;

            if (text[at] === '#' && (at === 0 || isEnd(at - 1))) {
                at = lineEnd(at);
            }

            if (text[at] !== '\n' || inline) {
                if (at < text.length && text[at] !== '\n' && column(start) === 0 && text.slice(start, at).includes('\t')) {
                    fail('Tabs are not allowed as indentation', start);
                }

                return;
            }

            at++;
        }
    };

    // As the core schema of YAML: a plain scalar can be a number, a boolean or null.
    const resolved = (plain) => {
        if (/^(~|null|Null|NULL)?$/.test(plain)) {
            return null;
        }

        if (/^(true|True|TRUE|false|False|FALSE)$/.test(plain)) {
            return plain.toLowerCase() === 'true';
        }

        if (/^[-+]?\.(inf|Inf|INF)$/.test(plain)) {
            return plain.startsWith('-') ? -Infinity : Infinity;
        }

        return /^[-+]?(\d+(\.\d*)?|\.\d+)([eE][-+]?\d+)?$|^0o[0-7]+$|^0x[\da-fA-F]+$/.test(plain) ? Number(plain) : (/^\.(nan|NaN|NAN)$/.test(plain) ? NaN : plain);
    };
    // The lines of a scalar as one: a line break is a space, and each empty line after it a break.
    const folded = (value) => value.replace(/[ \t]*\n((?:[ \t]*\n)*)[ \t]*/g, (match, empty) => '\n'.repeat(empty.split('\n').length - 1) || ' ');

    const escapes = { 0: '\0', a: '\x07', b: '\b', e: '\x1b', f: '\f', n: '\n', r: '\r', t: '\t', v: '\v', N: '\x85', _: '\xa0', L: '\u2028', P: '\u2029', ' ': ' ', '"': '"', '/': '/', '\\': '\\', '\t': '\t' };
    const unescaped = (raw, start) => {
        const parts = raw.split(/(\\(?:x[\da-fA-F]{2}|u[\da-fA-F]{4}|U[\da-fA-F]{8}|\n[ \t]*|[^]))/);
        let index = start;

        return parts.map((part, number) => {
            index += part.length;

            if (number % 2 === 0) {
                return folded(part);
            }

            if (part.length > 2 && part[1] !== '\n') {
                return String.fromCodePoint(Number.parseInt(part.slice(2), 16));
            }

            return part[1] === '\n' ? '' : escapes[part[1]] ?? fail(`Invalid escape sequence ${part}`, index - part.length);
        }).join('');
    };

    // Each line after the first one has more spaces than `indent`.
    const quoted = (indent) => {
        const quote = text[at];
        const start = at + 1;
        const missing = (index) => fail(`Missing closing ${quote}quote`, index);

        for (let index = start; ; index++) {
            if (index >= text.length) {
                missing(text.length);
            } else if (text[index] === '\\' && quote === '"') {
                index += text[index + 1] === '\n' ? 0 : 1;
            } else if (text[index] === quote && quote === "'" && text[index + 1] === quote) {
                index++;
            } else if (text[index] === quote) {
                at = index + 1;
                const raw = text.slice(start, index);

                return { value: quote === '"' ? unescaped(raw, start) : folded(raw).replaceAll("''", "'") };
            } else if (text[index] === '\n') {
                const next = index + 1 + /^[ \t]*/.exec(text.slice(index + 1))[0].length;

                if (text[next] !== '\n' && column(next) <= indent) {
                    missing(index);
                }
            }
        }
    };

    // One line of a plain scalar, without the spaces at its end.
    const plainLine = (inFlow) => {
        const [match] = (inFlow ? /^(?:(?!\s#|:(?:[\s,[\]{}]|$))[^\n,[\]{}])*/ : /^(?:(?!\s#|:(?:\s|$))[^\n])*/).exec(text.slice(at));
        at += match.trimEnd().length;

        return match.trimEnd();
    };
    const isColon = () => text[at] === ':' && isEnd(at + 1);
    const plain = (indent, inline, start) => {
        let value = plainLine(false);

        for (;;) {
            const from = at;
            const [breaks] = /^[ \t]*\n\s*/.exec(text.slice(at)) ?? [''];
            at += breaks.length;

            if (breaks === '' || at >= text.length || text[at] === '#' || column(at) <= indent) {
                at = from;

                return { value: resolved(value) };
            }

            value += (breaks.split('\n').length === 2 ? ' ' : '\n'.repeat(breaks.split('\n').length - 2)) + plainLine(false);

            if (isColon()) {
                fail(inline ? 'Nested mappings are not allowed in compact mappings' : 'Implicit keys need to be on a single line', start);
            }
        }
    };

    // A literal block `|` or a folded one `>`.
    const block = (indent) => {
        const [header, style, options, extra] = /^([|>])([-+]\d?|\d[-+]?|)(\S*)/.exec(text.slice(at));
        at += header.length;

        if (extra !== '') {
            fail(`Block scalar header includes extra characters: ${header}`, at - extra.length);
        }

        skip(true);

        if (!isEnd(at)) {
            fail(`Not a YAML token: ${text.slice(at, lineEnd(at))}`);
        }

        const lines = text.slice(lineEnd(at) + 1).split('\n');
        const spaces = (line) => /^ */.exec(line)[0].length;
        const filled = lines.find((line) => line.trim() !== '');
        const deep = filled !== undefined && spaces(filled) > indent ? spaces(filled) : Infinity;
        const width = /\d/.test(options) ? Math.max(indent, 0) + Number(/\d/.exec(options)[0]) : deep;
        const end = lines.findIndex((line) => line.trim() !== '' && spaces(line) < width);
        const own = end === -1 ? lines : lines.slice(0, end);
        at = Math.min(text.length, lineEnd(at) + 1 + own.join('\n').length);
        const content = own.map((line) => line.slice(width));
        const last = content.findLastIndex((line) => line !== '');
        const rest = content.length - last - (end === -1 ? 1 : 0);
        const ending = options.includes('-') || (last === -1 && !options.includes('+')) ? '' : (options.includes('+') ? '\n'.repeat(rest) : '\n');
        let value = '';
        let separator = '';
        let wasDeeper = false;

        for (const line of content.slice(0, last + 1)) {
            const isDeeper = /^[ \t]/.test(line);

            if (style === '|') {
                value += separator + line;
                separator = '\n';
            } else if (line === '') {
                value += separator === '\n' ? '\n' : '';
                separator = '\n';
            } else {
                value += (isDeeper && separator === ' ' ? '\n' : isDeeper && !wasDeeper && separator === '\n' ? '\n\n' : separator) + line;
                separator = isDeeper ? '\n' : ' ';
                wasDeeper = isDeeper;
            }
        }

        return { value: value + ending };
    };

    // `[a, b]` or `{a: b}`; as in YAML, a pair in the first one is a map of its own.
    const flow = () => {
        const isList = text[at++] === '[';
        const items = [];

        for (;;) {
            skip();

            if (text[at] === (isList ? ']' : '}')) {
                at++;

                return isList ? { items } : { pairs: items };
            }

            if (at >= text.length) {
                fail(`Flow ${isList ? 'sequence' : 'map'} in block collection must be sufficiently indented and end with a ${isList ? ']' : '}'}`);
            }

            const entry = () => (/["']/.test(text[at]) ? quoted(-1) : /[[{]/.test(text[at]) ? flow() : { value: resolved(plainLine(true)) });
            const key = entry();
            skip();
            let value = { value: null };
            const isPair = text[at] === ':';

            if (isPair) {
                at++;
                skip();
                value = entry();
                skip();
            }

            items.push(isList ? (isPair ? { pairs: [{ key, value }] } : key) : { key, value });

            if (text[at] === ',') {
                at++;
            } else if (at < text.length && text[at] !== (isList ? ']' : '}')) {
                fail(`Unexpected scalar in flow ${isList ? 'sequence' : 'map'}`);
            }
        }
    };

    // Whether a key and its colon are on this line.
    const isKey = () => {
        const start = at;
        const line = lineEnd(at);

        if (/["']/.test(text[at])) {
            quoted(-1);
        } else {
            plainLine(false);
        }

        skip(true);
        const found = at <= line && isColon();
        at = start;

        return found;
    };
    const lineIsDone = () => {
        const start = at;
        skip(true);

        if (at < text.length && text[at] !== '\n') {
            fail('Unexpected scalar at node end');
        }

        at = start;
    };

    // What follows a dash or a colon in this column, on the line or below it.
    const below = (indent, isValue) => {
        skip(true);

        if (at < text.length && text[at] !== '\n') {
            return node(indent, isValue);
        }

        skip();

        if (isValue && column(at) === indent && isDash()) {
            return sequence(true);
        }

        return at < text.length && column(at) > indent ? node(indent, false) : { value: null };
    };
    // A sequence `ofKey` begins in the column of its key, so the next key ends it.
    const sequence = (ofKey) => {
        const indent = column(at);
        const items = [];

        for (;;) {
            at++;
            items.push(below(indent, false));
            skip();

            if (at >= text.length || column(at) < indent || (column(at) === indent && !isDash() && (ofKey || indent === 0))) {
                return { items };
            }

            if (column(at) > indent || !isDash()) {
                fail(isDash() ? 'All sequence items must start at the same column' : 'Sequence item without - indicator', isDash() ? at : lineStart(at));
            }
        }
    };
    const mapping = () => {
        const indent = column(at);
        const pairs = [];

        for (;;) {
            if (!isKey()) {
                fail('Implicit map keys need to be followed by map values');
            }

            const start = at;
            const key = /["']/.test(text[at]) ? quoted(-1) : { value: resolved(plainLine(false)) };

            if (pairs.some((pair) => pair.key.value === key.value)) {
                fail('Map keys must be unique', start);
            }

            skip(true);
            at++;
            pairs.push({ key, value: below(indent, true) });
            skip();

            if (at >= text.length || column(at) < indent) {
                return { pairs };
            }

            if (isDash()) {
                fail('A block sequence may not be used as an implicit map key', lineStart(at));
            }

            if (column(at) > indent) {
                fail('All mapping items must start at the same column', lineStart(at));
            }
        }
    };
    const node = (indent, isValue) => {
        const char = text[at];
        const start = at;

        if (isDash()) {
            return isValue ? fail('Unexpected block-seq-ind on same line with key') : sequence(false);
        }

        if (/[|>]/.test(char)) {
            return block(indent);
        }

        if (/[&*!]/.test(char) || (char === '?' && isEnd(at + 1))) {
            fail('Anchors, aliases, tags and complex keys are not supported in an ARIA template');
        }

        if (/[\]}]/.test(char)) {
            fail(`Unexpected flow-${char === ']' ? 'seq' : 'map'}-end token in YAML stream: "${char}"`);
        }

        if (/[@`%,]/.test(char)) {
            fail(`Plain value cannot start with ${/[@`]/.test(char) ? 'reserved character' : char === '%' ? 'directive indicator character' : 'flow indicator character'} ${char}`);
        }

        if (/[[{]/.test(char)) {
            const found = flow();
            lineIsDone();

            return found;
        }

        if (isKey()) {
            return isValue ? fail('Nested mappings are not allowed in compact mappings') : mapping();
        }

        if (/["']/.test(char)) {
            const found = quoted(indent);
            lineIsDone();

            return found;
        }

        return plain(indent, isValue, start);
    };

    // The whole document, with an optional `---` before it and `...` after it.
    const root = () => {
        skip();
        at += /^---(?=\s|$)/.exec(text.slice(at))?.[0].length ?? 0;
        skip();
        const found = at < text.length ? node(-1, false) : { value: null };
        skip();

        if (at < text.length && !/^\.\.\.(?=\s|$)/.test(text.slice(at))) {
            fail(/^---(?=\s|$)/.test(text.slice(at)) ? 'Source contains multiple documents; please use YAML.parseAllDocuments()' : `Unexpected ${isDash() ? 'seq-item-ind' : 'scalar'} at node end`);
        }

        return found;
    };

    const normalize = (value) => value.replace(/[\u200b\u00ad]/g, '').replace(/\s+/g, ' ').trim();
    const textValue = (raw) => ({ raw, normalized: normalize(raw) });

    // As `KeyParser` of Playwright: `role "name" [attribute=value]`, or a regular expression as the name.
    const roleOf = (input) => {
        let position = 0;
        const refuse = (message, index = position) => {
            throw new TemplateError(`${message}:\n\n${input}\n${' '.repeat(index || position)}^\n`);
        };
        const take = (pattern) => {
            const [match] = pattern.exec(input.slice(position)) ?? [''];
            position += match.length;

            return match;
        };
        const identifier = (type) => (position >= input.length ? refuse(`Unexpected end of input when expecting ${type}`) : take(/^[a-zA-Z]+/));
        const name = () => {
            if (input[position] === '"') {
                const [string] = /^"(?:\\[^]|[^"\\])*"/.exec(input.slice(position)) ?? refuse('Unterminated string', input.length);
                position += string.length;

                return normalize(string.slice(1, -1).replace(/\\([^])/g, '$1'));
            }

            if (input[position] === '/') {
                const [regex] = /^\/(?:\\[^]|\[(?:\\[^]|[^\]\\])*\]|[^/\\[])*\//.exec(input.slice(position)) ?? refuse('Unterminated regex', input.length);
                position += regex.length;

                return { pattern: regex.slice(1, -1) };
            }

            return '';
        };
        const booleans = { true: true, false: false };
        const values = {
            checked: [{ ...booleans, mixed: 'mixed' }, 'a boolean or "mixed"'],
            disabled: [booleans, 'a boolean'],
            expanded: [booleans, 'a boolean'],
            active: [booleans, 'a boolean'],
            invalid: [{ ...booleans, grammar: 'grammar', spelling: 'spelling' }, 'a boolean, "grammar" or "spelling"'],
            pressed: [{ ...booleans, mixed: 'mixed' }, 'a boolean or "mixed"'],
            selected: [booleans, 'a boolean'],
        };
        const attribute = (key, value, index) => {
            if (key === 'level') {
                return Number.isNaN(Number(value)) ? refuse('Value of "level" attribute must be a number', index) : Number(value);
            }

            const [known, what] = Object.hasOwn(values, key) ? values[key] : refuse(`Unsupported attribute [${key}]`, index);

            return Object.hasOwn(known, value) ? known[value] : refuse(`Value of "${key}" attribute must be ${what}`, index);
        };

        take(/^\s+/);
        const found = { kind: 'role', role: identifier('role') };
        take(/^\s+/);
        found.name = name();
        take(/^\s+/);

        while (take(/^\[\s*/) !== '') {
            let start = position;
            const key = identifier('attribute');
            take(/^\s+/);
            let value = '';

            if (take(/^=\s*/) !== '') {
                start = position;
                value = take(/^[^\]\s]+/);
            }

            take(/^\s+/);

            if (take(/^\]/) === '') {
                refuse('Expected ]');
            }

            found[key] = attribute(key, value || 'true', start);
            take(/^\s+/);
        }

        return position < input.length ? refuse('Unexpected input') : found;
    };

    const refuse = (message) => {
        throw new TemplateError(message);
    };
    const stringOf = ({ value }, message) => (typeof value === 'string' ? value : refuse(message));

    // As `convertSeq()` and `convertMap()` of Playwright.
    const fill = (container, items) => {
        for (const item of items) {
            if (item.pairs) {
                item.pairs.forEach((pair) => add(container, pair));
            } else {
                (container.children ??= []).push(roleOf(stringOf(item, 'Sequence items should be strings or maps')));
            }
        }

        return container;
    };
    const add = (container, { key, value }) => {
        const name = stringOf(key, 'Only string keys are supported');
        container.children ??= [];

        if (name === 'text') {
            container.children.push({ kind: 'text', text: textValue(stringOf(value, 'Text value should be a string')) });
        } else if (name === '/children') {
            container.containerMode = ['contain', 'equal', 'deep-equal'].includes(value.value) ? value.value : refuse('Strict value should be "contain", "equal" or "deep-equal"');
        } else if (name.startsWith('/')) {
            container.props = { ...container.props, [name.slice(1)]: textValue(stringOf(value, 'Property value should be a string')) };
        } else {
            const child = roleOf(name);

            if (value.pairs) {
                refuse('Map values should be strings or sequences');
            }

            if (!value.items && value.value === null) {
                refuse('Node value should be a string or a sequence');
            }

            container.children.push(value.items ? fill(child, value.items) : { ...child, children: [{ kind: 'text', text: textValue(String(value.value)) }] });
        }
    };

    try {
        const { items } = root();

        if (!items) {
            refuse('Aria snapshot must be a YAML sequence, elements starting with " -"');
        }

        const fragment = fill({ kind: 'role', role: 'fragment' }, items);

        // `- button` stands for the button, not for its parent.
        return { template: fragment.children?.length === 1 && (fragment.containerMode ?? 'contain') === 'contain' ? fragment.children[0] : fragment };
    } catch (error) {
        if (error instanceof TemplateError) {
            return { error: error.message };
        }

        throw error;
    }
})
