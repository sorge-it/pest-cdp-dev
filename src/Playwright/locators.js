// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript on the helpers of `locator.js`; see THIRD-PARTY-NOTICES.md.

// The code of a language that gives the locator of a selector, as `asLocator()` of Playwright.
(function locators({ parseSelector, parseAttributeSelector, stringify }) {
    const title = (name) => name.charAt(0).toUpperCase() + name.slice(1);
    const snake = (name) => name.replace(/([a-z0-9])([A-Z])/g, '$1_$2').replace(/([A-Z])([A-Z][a-z])/g, '$1_$2').toLowerCase();
    const quoted = (text, quote) => quote + JSON.stringify(text).slice(1, -1).replace(/\\"/g, '"').replaceAll(quote, `\\${quote}`) + quote;
    // A regular expression in a selector has a backslash before each quote.
    const unescaped = (source) => source.replace(/(^|[^\\])(\\\\)*\\(['"`])/g, '$1$2$3');
    const flagsOf = ({ flags }, type, names) => {
        const named = [...flags].filter((flag) => flag in names).map((flag) => `${type}.${names[flag]}`);

        return named.length > 0 ? `, ${named.join(' | ')}` : '';
    };

    const languages = {
        javascript: {
            quote: "'",
            regex: (value) => unescaped(String(value)),
            call: (name) => name,
            getter: (name) => `${name}()`,
            options: (entries) => `{ ${entries.map(([name, value]) => `${name}: ${value}`).join(', ')} }`,
            role: (role) => quoted(role, "'"),
        },
        python: {
            quote: '"',
            regex: (value) => `re.compile(r"${unescaped(value.source).replace(/\\\//, '/').replace(/"/g, '\\"')}"${flagsOf(value, 're', { i: 'IGNORECASE', m: 'MULTILINE', s: 'DOTALL' })})`,
            call: (name) => (['and', 'or'].includes(name) ? `${name}_` : snake(name)),
            getter: snake,
            options: (entries) => entries.map(([name, value]) => `${snake(name)}=${typeof value === 'boolean' ? title(String(value)) : value}`).join(', '),
            role: (role) => quoted(role, '"'),
        },
        java: {
            quote: '"',
            regex: (value) => `Pattern.compile(${quoted(unescaped(value.source), '"')}${flagsOf(value, 'Pattern', { i: 'CASE_INSENSITIVE', m: 'MULTILINE', s: 'DOTALL' })})`,
            call: (name) => name,
            getter: (name) => `${name}()`,
            options: (entries, base, method) => `new ${base}.${title(method)}Options()${entries.map(([name, value]) => `.set${title(name)}(${value})`).join('')}`,
            role: (role) => `AriaRole.${snake(role).toUpperCase()}`,
        },
        csharp: {
            quote: '"',
            regex: (value) => `new Regex(${quoted(unescaped(value.source), '"')}${flagsOf(value, 'RegexOptions', { i: 'IgnoreCase', m: 'Multiline', s: 'Singleline' })})`,
            call: title,
            getter: title,
            options: (entries) => `new() { ${entries.map(([name, value, isRegex]) => `${title(name)}${isRegex ? 'Regex' : ''} = ${value}`).join(', ')} }`,
            role: (role) => `AriaRole.${title(role)}`,
        },
    };

    // A chain of calls as text, each written by `call(base, kind, body, options)`.
    const inCode = ({ quote, regex, call, getter, options: written, role: roleOf }) => {
        const text = (value) => (value instanceof RegExp ? regex(value) : quoted(value, quote));
        const entry = (name, value) => [name, text(value), value instanceof RegExp];
        const filter = (base, ...entries) => `${call('filter')}(${written(entries, base, 'filter')})`;
        const byText = (method) => (base, value, { exact }) => `${call(method)}(${text(value)}${exact && !(value instanceof RegExp) ? `, ${written([['exact', true]], base, method)}` : ''})`;
        const kinds = {
            default: (base, selector) => `${call('locator')}(${text(selector)})`,
            chain: (base, locator) => `${call('locator')}(${locator})`,
            and: (base, locator) => `${call('and')}(${locator})`,
            or: (base, locator) => `${call('or')}(${locator})`,
            nth: (base, index) => `${call('nth')}(${index})`,
            first: () => getter('first'),
            last: () => getter('last'),
            visible: () => getter('visible'),
            frame: () => getter('contentFrame'),
            'any-frame': () => `${call('frameLocator')}()`,
            'filter-visible': (base, value) => filter(base, ['visible', value === 'true']),
            has: (base, locator) => filter(base, ['has', locator]),
            hasNot: (base, locator) => filter(base, ['hasNot', locator]),
            'has-text': (base, value) => filter(base, entry('hasText', value)),
            'has-not-text': (base, value) => filter(base, entry('hasNotText', value)),
            'test-id': (base, value) => `${call('getByTestId')}(${text(value)})`,
            text: byText('getByText'),
            alt: byText('getByAltText'),
            placeholder: byText('getByPlaceholder'),
            label: byText('getByLabel'),
            title: byText('getByTitle'),
            role: (base, role, { attrs, exact, ...named }) => {
                const entries = ['name', 'description'].filter((name) => typeof named[name] === 'string' || named[name] instanceof RegExp).map((name) => entry(name, named[name]));

                if (exact && entries.some(([, , isRegex]) => !isRegex)) {
                    entries.push(['exact', true]);
                }

                entries.push(...attrs.map(({ name, value }) => [name, typeof value === 'string' ? text(value) : value]));

                return `${call('getByRole')}(${roleOf(role)}${entries.length > 0 ? `, ${written(entries, base, 'getByRole')}` : ''})`;
            },
        };

        return { call: (base, kind, body, options = {}) => kinds[kind](base, body, options), chain: (calls) => calls.join('.') };
    };

    // Each call as an object, with the next one in `next`.
    const inJson = {
        call: (base, kind, body, options = {}) => JSON.stringify({ kind, body, options }),
        chain: (calls) => {
            const objects = calls.map((call) => JSON.parse(call));

            objects.slice(1).forEach((object, index) => {
                let last = objects[index];

                while (last.next) {
                    last = last.next;
                }

                last.next = object;
            });

            return JSON.stringify(objects[0]);
        },
    };

    // As `detectExact()` of Playwright: the text in the body of a selector.
    const read = (body) => {
        const [, source, flags] = body.match(/^\/(.*)\/([dgimsuvy]*)$/) ?? [];

        if (source !== undefined) {
            return { text: new RegExp(source, flags), options: {} };
        }

        const [, string, sensitivity] = body.match(/^([^]*")([si]?)$/) ?? [];

        return { text: string === undefined ? body : JSON.parse(string), options: { exact: string !== undefined && sensitivity !== 'i' } };
    };

    const roleOptions = (part, attributes) => {
        const options = { attrs: [] };

        for (const { name, value, caseSensitive } of attributes) {
            if (name === 'name' || name === 'description') {
                if (typeof value === 'string') {
                    if (options.exact !== undefined && options.exact !== caseSensitive) {
                        throw new Error(`Conflicting exactness in internal:role selector: ${stringify({ parts: [part] })}`);
                    }

                    options.exact = caseSensitive;
                }

                options[name] = value;
            } else {
                options.attrs.push({ name: name === 'include-hidden' ? 'includeHidden' : name, value: name === 'level' && typeof value === 'string' ? Number(value) : value });
            }
        }

        return options;
    };

    const nested = { 'internal:has': 'has', 'internal:has-not': 'hasNot', 'internal:and': 'and', 'internal:or': 'or', 'internal:chain': 'chain' };
    const texts = { 'internal:text': 'text', 'internal:label': 'label', 'internal:has-text': 'has-text', 'internal:has-not-text': 'has-not-text' };

    // The kind, the body and the options of the call for a part of a selector.
    const describe = (part, render) => {
        const { name, body } = part;

        if (name === 'nth') {
            return [{ 0: 'first', '-1': 'last' }[body] ?? 'nth', ['0', '-1'].includes(body) ? '' : body];
        }

        if (name === 'visible') {
            return body === 'true' ? ['visible', ''] : ['filter-visible', body];
        }

        if (name in nested) {
            return [nested[name], render(body.parsed)];
        }

        if (name in texts) {
            const { text, options } = read(body);

            // No method takes an exact text of a filter.
            if (!options.exact || ['text', 'label'].includes(texts[name])) {
                return [texts[name], text, options];
            }
        }

        if (name === 'internal:role') {
            const { name: role, attributes } = parseAttributeSelector(body);

            return ['role', role, roleOptions(part, attributes)];
        }

        if (name === 'internal:testid') {
            return ['test-id', parseAttributeSelector(body).attributes[0].value];
        }

        if (name === 'internal:attr') {
            const [{ name: attribute, value, caseSensitive }] = parseAttributeSelector(body).attributes;

            if (['placeholder', 'alt', 'title'].includes(attribute)) {
                return [attribute, value, { exact: caseSensitive }];
            }
        }

        return name === 'internal:control' && body === 'any-frame' ? ['any-frame', ''] : ['default', stringify({ parts: [part] })];
    };

    // As `innerAsLocators()` of Playwright, with the first of its ways to write each part.
    const render = (language, { parts }) => {
        const calls = [];
        let base = 'Page';

        for (const part of parts) {
            const enters = part.name === 'internal:control' && part.body === 'enter-frame';

            if (enters && calls.length === 0) {
                throw new Error('No element with a frame');
            }

            if (enters) {
                calls.push(language.chain([calls.pop(), language.call(base, 'frame', '')]));
            } else if (part.name !== 'internal:describe') {
                calls.push(language.call(base, ...describe(part, (selector) => render(language, selector))));
            }

            base = enters || (part.name === 'internal:control' && part.body === 'any-frame') ? 'FrameLocator' : 'Locator';
        }

        return language.chain(calls);
    };

    return (name, selector) => {
        if (name === 'php') {
            // Pest reads a word as the text of an element, not as the name of a tag.
            return `'${(/^[a-z][\w\s-]*$/i.test(selector) ? `css=${selector}` : selector).replace(/[\\']/g, '\\$&')}'`;
        }

        try {
            return render(name === 'jsonl' ? inJson : inCode(languages[name]), parseSelector(selector));
        } catch {
            // As Playwright, a selector that is not valid stays as it is.
            return selector;
        }
    };
})
