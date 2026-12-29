// The code of a recording as a test for Pest, one more language beside those of `codegen.js`.
(function pest(asLocator, { base, host }) {
    const ENTER = ' >> internal:control=enter-frame >> ';
    const MODIFIERS = [[1, 'Alt'], [2, 'ControlOrMeta'], [4, 'ControlOrMeta'], [8, 'Shift']];
    const ESCAPES = { '\n': '\\n', '\r': '\\r', '\t': '\\t' };

    const escaped = (char) => ESCAPES[char] ?? `\\u{${char.codePointAt(0).toString(16)}}`;
    const quote = (text) => (/\p{Cc}/u.test(text) ? `"${text.replace(/[\\"$]/g, '\\$&').replace(/\p{Cc}/gu, escaped)}"` : `'${text.replace(/[\\']/g, '\\$&')}'`);
    const write = (value) => {
        if (typeof value === 'string') {
            return quote(value);
        }

        if (value === null || typeof value !== 'object') {
            return String(value);
        }

        return `[${(Array.isArray(value) ? value.map(write) : Object.entries(value).map(([key, each]) => `${quote(key)} => ${write(each)}`)).join(', ')}]`;
    };
    // Without what a call has as its default.
    const listed = (...values) => values.filter((value) => typeof value !== 'object' || Object.keys(value).length > 0).map(write);
    const held = (modifiers) => MODIFIERS.filter(([bit]) => modifiers & bit).map(([, name]) => name);

    const isOfApp = (url) => base !== null && (url === base || url.startsWith(`${base}/`));
    const pathOf = (url) => (isOfApp(url) ? url.slice(base.length) || '/' : url);

    const click = ({ button, modifiers, clickCount, position }) => {
        const options = {
            ...(button === 'left' ? {} : { button }),
            ...(held(modifiers).length > 0 ? { modifiers: held(modifiers) } : {}),
            ...(clickCount > 1 ? { clickCount } : {}),
            ...(position ? { position } : {}),
        };

        return button === 'right' && Object.keys(options).length === 1 ? ['rightClick'] : ['click', ...listed(options)];
    };
    // The method of each action and its arguments after the element; a text says why there is none.
    const calls = {
        click,
        hover: () => ['hover'],
        check: (action, element) => [element?.isRadio ? 'radio' : 'check'],
        uncheck: () => ['uncheck'],
        fill: ({ text }) => ['fill', quote(text)],
        press: ({ key, modifiers }) => ['keys', quote([...held(modifiers), key].join('+'))],
        select: ({ options }) => ['select', write(options.length === 1 ? options[0] : options)],
        setInputFiles: ({ files }) => (files.length === 1 ? ['attach', quote(files[0])] : `attach() takes one file, not ${files.length}`),
        assertText: ({ text }) => ['assertSeeIn', quote(text)],
        assertChecked: ({ checked }) => [checked ? 'assertChecked' : 'assertNotChecked'],
        assertVisible: () => ['assertVisible'],
        assertValue: ({ value }) => ['assertValue', quote(value)],
        assertSnapshot: () => 'Pest has no assertion for an ARIA snapshot',
    };

    const statement = (page, action, element) => {
        const call = calls[action.name](action, element);

        if (typeof call === 'string') {
            return `// ${call}: ${asLocator('php', action.selector)}`;
        }

        const [method, ...values] = call;
        // `internal:control=any-frame` names no frame to go into, and a name counts only inside its frame.
        const isInAnyFrame = action.selector.startsWith('internal:control=any-frame');
        const frames = isInAnyFrame ? [action.selector] : action.selector.split(ENTER);
        const selector = asLocator('php', frames.pop());
        const names = element && !isInAnyFrame ? listed(...[element.name, element.value].filter((name) => name !== null)) : [selector];
        const inner = (subject) => `${subject}->${method}(${[...names, ...values].join(', ')})`;

        return `${frames.reduceRight((within, frame) => (subject) => `${subject}->withinFrame(${asLocator('php', frame)}, fn ($frame) => ${within('$frame')})`, inner)(page)};`;
    };

    const pages = new Map();

    // The first action of a page opens it: the recording can start on a page that is open.
    const opened = (context, contextOptions) => {
        const { page } = pages.get(context.pageGuid);
        const url = context.action.name === 'navigate' ? context.action.url : context.url;
        const options = { ...contextOptions, recordHar: undefined, ...(host !== null && isOfApp(url) ? { host } : {}) };

        return [
            ...(page === '$page' ? [] : ['// This page has a browser context of its own, without the cookies of the page before.']),
            `${page} = visit(${listed(pathOf(url), Object.fromEntries(Object.entries(options).filter(([, value]) => value !== undefined))).join(', ')});`,
        ];
    };

    return {
        id: 'pest',
        groupName: 'PHP',
        name: 'Pest',
        highlighter: 'php',
        reset: () => pages.clear(),
        generateHeader: () => "<?php\n\nit('replays the recording', function (): void {",
        generateFooter: () => '});',
        generateAction: (context, { contextOptions, generateExpectSignal }) => {
            const { pageGuid, action, element, signals } = context;

            if (['openPage', 'closePage'].includes(action.name)) {
                return '';
            }

            if (!pages.has(pageGuid)) {
                pages.set(pageGuid, { page: `$page${pages.size || ''}`, first: context });
            }

            const { page, first } = pages.get(pageGuid);
            const lines = first === context ? opened(context, contextOptions) : [];

            if (action.name !== 'navigate') {
                lines.push(...(signals.some(({ name }) => name === 'dialog') ? ['// The package dismisses the dialog that this opens.'] : []), statement(page, action, element));
            } else if (first !== context) {
                lines.push(`${page}->navigate(${quote(pathOf(action.url))});`);
            }

            const expected = generateExpectSignal ? signals.findLast(({ name }) => name === 'expect') : undefined;

            if (expected) {
                lines.push(statement(page, { name: 'assertVisible', selector: expected.selector }));
            }

            return lines.map((line) => `    ${line}`).join('\n');
        },
    };
})
