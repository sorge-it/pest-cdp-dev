// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript on the helpers of `locator.js`; see THIRD-PARTY-NOTICES.md.

// The object `playwright` for the console of the browser, as `ConsoleAPI` of Playwright.
(function installConsole(engine, preview, locators, { testId, custom }) {
    if (globalThis.playwright) {
        return;
    }

    // As `createStacklessError()` of Playwright.
    const failure = (message) => {
        const error = new Error(message);
        delete error.stack;

        return error;
    };

    // The engine calls `use` before its first wait, so the result is there at once. Each call has
    // the caches of the engine for itself.
    const using = (call) => {
        let result = null;

        engine([], 'console', {
            testId,
            use: (tools) => {
                try {
                    result = { value: call({ ...tools, asLocator: locators(tools) }) };
                } catch (error) {
                    result = { error: error instanceof tools.SelectorError ? failure(error.message) : error };
                }
            },
        }, false, true, custom, false);

        if ('error' in result) {
            throw result.error;
        }

        return result.value;
    };

    const find = ({ parseSelector, eachPart, engines, querySelectorAll }, selector) => {
        const parsed = parseSelector(selector);

        eachPart(parsed, ({ name }) => {
            if (!engines.has(name)) {
                throw failure(`Unknown engine "${name}" while parsing selector ${selector}`);
            }
        });

        return { parsed, elements: querySelectorAll(parsed, document) };
    };

    // The matches in the message of an error, as `_generateSelectors()` of Playwright.
    const listed = ({ asLocator, stringify, generateSelector }, parsed, elements) => {
        const lines = elements.slice(0, 10).map((element, index) => `\n    ${index + 1}) ${preview.call(element)} aka ${asLocator('javascript', generateSelector(element))}`);

        return `${asLocator('javascript', stringify(parsed))} resolved to ${elements.length} element${elements.length === 1 ? '' : 's'}:${lines.join('')}${elements.length > 10 ? '\n    ...' : ''}\n`;
    };
    const unsupported = ['xpath:light', 'text:light', 'id:light', 'data-testid:light', 'data-test-id:light', 'data-test:light'];

    const querySelector = (selector, strict) => using((tools) => {
        const { parsed, elements } = find(tools, selector);

        if (strict && elements.length > 1) {
            throw failure(`strict mode violation: ${listed(tools, parsed, elements)}`);
        }

        const part = parsed.parts.find(({ name }) => unsupported.includes(name));

        if (part !== undefined && elements.length > 0) {
            throw failure(`"${part.name}" selector is not supported: ${listed(tools, parsed, elements)}`);
        }

        return elements[0];
    });
    const querySelectorAll = (selector) => using((tools) => find(tools, selector).elements);

    const assertSelector = (selector, usage) => {
        if (typeof selector !== 'string') {
            throw new Error(`Usage: playwright.${usage}('Playwright >> selector').`);
        }
    };
    const assertElement = (element, usage) => {
        if (!(element instanceof Element)) {
            throw new Error(`Usage: playwright.${usage}(element).`);
        }
    };

    // As `escapeRegexForSelector()`, `escapeForTextSelector()` and `escapeForAttributeSelector()`.
    const regex = (value) => (value.unicode || value.unicodeSets ? String(value) : String(value).replace(/(^|[^\\])(\\\\)*(["'`])/g, '$1$2\\$3').replace(/>>/g, '\\>\\>'));
    const inText = (text, exact = false) => (typeof text === 'string' ? `${JSON.stringify(text)}${exact ? 's' : 'i'}` : regex(text));
    const inAttribute = (text, exact = false) => (typeof text === 'string' ? `"${text.replaceAll('\\', '\\\\').replaceAll('"', '\\"')}"${exact ? 's' : 'i'}` : regex(text));
    const byAttribute = (name) => (text, options) => `internal:attr=[${name}=${inAttribute(text, options?.exact)}]`;
    const byRole = (role, options = {}) => {
        const names = { checked: 'checked', disabled: 'disabled', selected: 'selected', expanded: 'expanded', includeHidden: 'include-hidden', level: 'level', name: 'name', description: 'description', pressed: 'pressed' };
        const attributes = Object.entries(names).filter(([key]) => options[key] !== undefined)
            .map(([key, name]) => `[${name}=${['name', 'description'].includes(key) ? inAttribute(options[key], options.exact) : options[key]}]`);

        return `internal:role=${role}${attributes.join('')}`;
    };

    const selectorOf = Symbol('selector');

    class Locator {
        constructor(start, options) {
            const filters = {
                hasText: (text) => `internal:has-text=${inText(text)}`,
                hasNotText: (text) => `internal:has-not-text=${inText(text)}`,
                has: (locator) => `internal:has=${JSON.stringify(locator[selectorOf])}`,
                hasNot: (locator) => `internal:has-not=${JSON.stringify(locator[selectorOf])}`,
            };
            const selector = [
                start,
                ...Object.keys(filters).filter((name) => options?.[name]).map((name) => filters[name](options[name])),
                ...(options?.visible === undefined ? [] : [`visible=${Boolean(options.visible)}`]),
            ].join(' >> ');
            this[selectorOf] = selector;

            if (selector) {
                this.element = querySelector(selector, false);
                this.elements = querySelectorAll(selector);
            }

            this.locator = (next, nextOptions) => new Locator(selector ? `${selector} >> ${next}` : next, nextOptions);
            this.getByTestId = (id) => this.locator(`internal:testid=[${testId.includes(',') ? JSON.stringify(testId) : testId}=${inAttribute(id, true)}]`);
            this.getByAltText = (...text) => this.locator(byAttribute('alt')(...text));
            this.getByLabel = (text, how) => this.locator(`internal:label=${inText(text, how?.exact)}`);
            this.getByPlaceholder = (...text) => this.locator(byAttribute('placeholder')(...text));
            this.getByText = (text, how) => this.locator(`internal:text=${inText(text, how?.exact)}`);
            this.getByTitle = (...text) => this.locator(byAttribute('title')(...text));
            this.getByRole = (...role) => this.locator(byRole(...role));
            this.filter = (how) => new Locator(selector, how);
            this.visible = () => new Locator(selector, { visible: true });
            this.first = () => this.locator('nth=0');
            this.last = () => this.locator('nth=-1');
            this.nth = (index) => this.locator(`nth=${index}`);
            this.and = (locator) => new Locator(`${selector} >> internal:and=${JSON.stringify(locator[selectorOf])}`);
            this.or = (locator) => new Locator(`${selector} >> internal:or=${JSON.stringify(locator[selectorOf])}`);
        }
    }

    const { locator, getByTestId, getByAltText, getByLabel, getByPlaceholder, getByText, getByTitle, getByRole } = new Locator('');

    globalThis.playwright = {
        $: (selector, strict) => {
            assertSelector(selector, 'query');

            return querySelector(selector, Boolean(strict));
        },
        $$: (selector) => {
            assertSelector(selector, '$$');

            return querySelectorAll(selector);
        },
        // The console of the browser has the function `inspect()`.
        inspect: (selector) => {
            assertSelector(selector, 'inspect');
            globalThis.inspect(querySelector(selector, false));
        },
        selector: (element) => {
            assertElement(element, 'selector');

            return using(({ generateSelector }) => generateSelector(element));
        },
        generateLocator: (element, language) => {
            assertElement(element, 'locator');

            return using(({ asLocator, generateSelector }) => asLocator(language || 'javascript', generateSelector(element)));
        },
        ariaSnapshot: (element, options) => {
            const root = element || document.body;

            if (root.nodeType !== Node.ELEMENT_NODE) {
                throw failure('Can only capture aria snapshot of Element nodes.');
            }

            return using(({ ariaSnapshot, toYaml }) => toYaml(ariaSnapshot(root, { mode: 'default', prefix: '', ...options }).value, options?.mode === 'codegen'));
        },
        // The recorder gives the page the function that ends a pause.
        resume: () => {
            if (!globalThis.__pw_resume) {
                return false;
            }

            globalThis.__pw_resume().catch(() => {});

            return undefined;
        },
        locator, getByTestId, getByAltText, getByLabel, getByPlaceholder, getByText, getByTitle, getByRole,
    };
})
