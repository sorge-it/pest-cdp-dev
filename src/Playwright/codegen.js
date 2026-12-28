// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: JavaScript without types, in one function; see THIRD-PARTY-NOTICES.md.

// The code of a language for the actions of the recorder, from `codegen/` of Playwright.
(function codegen(asLocator, deviceDescriptors) {
    function escapeWithQuotes(text, char = "'") {
        const stringified = JSON.stringify(text);
        const escapedText = stringified.substring(1, stringified.length - 1).replace(/\\"/g, '"');
        if (char === "'") return char + escapedText.replace(/[']/g, "\\'") + char;
        if (char === '"') return char + escapedText.replace(/["]/g, '\\"') + char;
        if (char === '`') return char + escapedText.replace(/[`]/g, '\\`') + char;
        throw new Error('Invalid escape char');
    }

    function toSnakeCase(name) {
        return name
            .replace(/([a-z0-9])([A-Z])/g, '$1_$2')
            .replace(/([A-Z])([A-Z][a-z])/g, '$1_$2')
            .toLowerCase();
    }

    function formatObject(value, indent = '  ', mode = 'multiline') {
        if (value === null) return 'null';
        if (typeof value === 'string') return escapeWithQuotes(value, "'");
        if (Array.isArray(value)) return `[${value.map((o) => formatObject(o)).join(', ')}]`;
        if (typeof value === 'object') {
            const keys = Object.keys(value)
                .filter((key) => key !== 'timeout' && value[key] !== undefined)
                .sort();
            if (!keys.length) return '{}';
            const tokens = [];
            for (const key of keys) tokens.push(`${key}: ${formatObject(value[key])}`);
            if (mode === 'multiline') return `{\n${tokens.map((t) => indent + t).join(`,\n`)}\n}`;
            return `{ ${tokens.join(', ')} }`;
        }
        return String(value);
    }

    function formatObjectOrVoid(value, indent = '  ') {
        const result = formatObject(value, indent);
        return result === '{}' ? '' : result;
    }

    function generateCode(actions, languageGenerator, options) {
        languageGenerator.reset();
        const header = languageGenerator.generateHeader(options);
        const footer = languageGenerator.generateFooter(options.saveStorage);
        const actionTexts = actions.map((a) => languageGenerator.generateAction(a, options)).filter(Boolean);
        const text = [header, ...actionTexts, footer].join('\n');
        return {
            header,
            footer,
            actionTexts,
            text,
        };
    }
    function expectSignalAction(actionInContext, signal) {
        return {
            pageGuid: actionInContext.pageGuid,
            signals: [],
            action: {
                name: 'assertVisible',
                selector: signal.selector,
            },
        };
    }
    function sanitizeDeviceOptions(device, options) {
        const cleanedOptions = {};
        for (const property in options) {
            if (JSON.stringify(device[property]) !== JSON.stringify(options[property])) cleanedOptions[property] = options[property];
        }
        return cleanedOptions;
    }
    function toSignalMap(actionInContext) {
        let popup;
        let download;
        let dialog;
        let expect;
        for (const signal of actionInContext.signals) {
            if (signal.name === 'popup') popup = signal;
            else if (signal.name === 'download') download = signal;
            else if (signal.name === 'dialog') dialog = signal;
            else if (signal.name === 'expect') expect = signal;
        }
        return {
            popup,
            download,
            dialog,
            expect,
        };
    }
    function toKeyboardModifiers(modifiers) {
        const result = [];
        if (modifiers & 1) result.push('Alt');
        if (modifiers & 2) result.push('ControlOrMeta');
        if (modifiers & 4) result.push('ControlOrMeta');
        if (modifiers & 8) result.push('Shift');
        return result;
    }
    function toClickOptionsForSourceCode(action) {
        const modifiers = toKeyboardModifiers(action.modifiers);
        const options = {};
        if (action.button !== 'left') options.button = action.button;
        if (modifiers.length) options.modifiers = modifiers;
        if (action.clickCount > 2) options.clickCount = action.clickCount;
        if (action.position) options.position = action.position;
        return options;
    }

    const { JavaScriptLanguageGenerator, JavaScriptFormatter } = (() => {
        class JavaScriptLanguageGenerator {
            id;
            groupName = 'Node.js';
            name;
            highlighter = 'javascript';
            _isTest;
            _pageAliases = new Map();
            constructor(isTest) {
                this.id = isTest ? 'playwright-test' : 'javascript';
                this.name = isTest ? 'Test Runner' : 'Library';
                this._isTest = isTest;
            }
            reset() {
                this._pageAliases.clear();
            }
            _pageAlias(pageGuid) {
                let alias = this._pageAliases.get(pageGuid);
                if (!alias) {
                    alias = 'page' + (this._pageAliases.size || '');
                    this._pageAliases.set(pageGuid, alias);
                }
                return alias;
            }
            generateAction(actionInContext, options) {
                const action = actionInContext.action;
                const pageAlias = this._pageAlias(actionInContext.pageGuid);
                if (this._isTest && (action.name === 'openPage' || action.name === 'closePage')) return '';
                const formatter = new JavaScriptFormatter(2);
                if (action.name === 'openPage') {
                    formatter.add(`const ${pageAlias} = await context.newPage();`);
                    if (action.url && action.url !== 'about:blank' && action.url !== 'chrome://newtab/') formatter.add(`await ${pageAlias}.goto(${quote(action.url)});`);
                    return formatter.format();
                }
                const subject = pageAlias;
                const signals = toSignalMap(actionInContext);
                if (signals.dialog) {
                    formatter.add(`  ${pageAlias}.once('dialog', dialog => {
    console.log(\`Dialog message: $\{dialog.message()}\`);
    dialog.dismiss().catch(() => {});
  });`);
                }
                const popupAlias = signals.popup ? this._pageAlias(signals.popup.popupPageGuid) : undefined;
                if (popupAlias) formatter.add(`const ${popupAlias}Promise = ${pageAlias}.waitForEvent('popup');`);
                if (signals.download) formatter.add(`const download${signals.download.downloadAlias}Promise = ${pageAlias}.waitForEvent('download');`);
                formatter.add(this._generateActionCall(subject, actionInContext));
                if (popupAlias) formatter.add(`const ${popupAlias} = await ${popupAlias}Promise;`);
                if (signals.download) formatter.add(`const download${signals.download.downloadAlias} = await download${signals.download.downloadAlias}Promise;`);
                if (options.generateExpectSignal && signals.expect) formatter.add(this.generateAction(expectSignalAction(actionInContext, signals.expect), options));
                return formatter.format();
            }
            _generateActionCall(subject, actionInContext) {
                const action = actionInContext.action;
                switch (action.name) {
                    case 'openPage':
                        throw Error('Not reached');
                    case 'closePage':
                        return `await ${subject}.close();`;
                    case 'click': {
                        let method = 'click';
                        if (action.clickCount === 2) method = 'dblclick';
                        const options = toClickOptionsForSourceCode(action);
                        const optionsString = formatOptions(options, false);
                        return `await ${subject}.${this._asLocator(action.selector)}.${method}(${optionsString});`;
                    }
                    case 'hover':
                        return `await ${subject}.${this._asLocator(action.selector)}.hover(${formatOptions(
                            {
                                position: action.position,
                            },
                            false,
                        )});`;
                    case 'check':
                        return `await ${subject}.${this._asLocator(action.selector)}.check();`;
                    case 'uncheck':
                        return `await ${subject}.${this._asLocator(action.selector)}.uncheck();`;
                    case 'fill':
                        return `await ${subject}.${this._asLocator(action.selector)}.fill(${quote(action.text)});`;
                    case 'setInputFiles':
                        return `await ${subject}.${this._asLocator(action.selector)}.setInputFiles(${formatObject(action.files.length === 1 ? action.files[0] : action.files)});`;
                    case 'press': {
                        const modifiers = toKeyboardModifiers(action.modifiers);
                        const shortcut = [...modifiers, action.key].join('+');
                        return `await ${subject}.${this._asLocator(action.selector)}.press(${quote(shortcut)});`;
                    }
                    case 'navigate':
                        return `await ${subject}.goto(${quote(action.url)});`;
                    case 'select':
                        return `await ${subject}.${this._asLocator(action.selector)}.selectOption(${formatObject(action.options.length === 1 ? action.options[0] : action.options)});`;
                    case 'assertText':
                        return `${this._isTest ? '' : '// '}await expect(${subject}.${this._asLocator(action.selector)}).${action.substring ? 'toContainText' : 'toHaveText'}(${quote(action.text)});`;
                    case 'assertChecked':
                        return `${this._isTest ? '' : '// '}await expect(${subject}.${this._asLocator(action.selector)})${action.checked ? '' : '.not'}.toBeChecked();`;
                    case 'assertVisible':
                        return `${this._isTest ? '' : '// '}await expect(${subject}.${this._asLocator(action.selector)}).toBeVisible();`;
                    case 'assertValue': {
                        const assertion = action.value ? `toHaveValue(${quote(action.value)})` : `toBeEmpty()`;
                        return `${this._isTest ? '' : '// '}await expect(${subject}.${this._asLocator(action.selector)}).${assertion};`;
                    }
                    case 'assertSnapshot': {
                        const commentIfNeeded = this._isTest ? '' : '// ';
                        return `${commentIfNeeded}await expect(${subject}.${this._asLocator(action.selector)}).toMatchAriaSnapshot(${quoteMultiline(action.ariaSnapshot, `${commentIfNeeded}  `)});`;
                    }
                }
            }
            _asLocator(selector) {
                return asLocator('javascript', selector);
            }
            generateHeader(options) {
                if (this._isTest) return this.generateTestHeader(options);
                return this.generateStandaloneHeader(options);
            }
            generateFooter(saveStorage) {
                if (this._isTest) return this.generateTestFooter();
                return this.generateStandaloneFooter(saveStorage);
            }
            generateTestHeader(options) {
                const formatter = new JavaScriptFormatter();
                const useText = formatContextOptions(options.contextOptions, options.deviceName);
                formatter.add(`
      import { test, expect${options.deviceName ? ', devices' : ''} } from '@playwright/test';
${useText ? '\ntest.use(' + useText + ');\n' : ''}
      test('test', async ({ page }) => {`);
                if (options.contextOptions.recordHar) {
                    const url = options.contextOptions.recordHar.urlFilter;
                    formatter.add(
                        `  await page.routeFromHAR(${quote(options.contextOptions.recordHar.path)}${
                            url
                                ? `, ${formatOptions(
                                      {
                                          url,
                                      },
                                      false,
                                  )}`
                                : ''
                        });`,
                    );
                }
                return formatter.format();
            }
            generateTestFooter() {
                return `});`;
            }
            generateStandaloneHeader(options) {
                const formatter = new JavaScriptFormatter();
                formatter.add(`
      const { ${options.browserName}${options.deviceName ? ', devices' : ''} } = require('playwright');

      (async () => {
        const browser = await ${options.browserName}.launch(${formatObjectOrVoid(options.launchOptions)});
        const context = await browser.newContext(${formatContextOptions(options.contextOptions, options.deviceName)});`);
                if (options.contextOptions.recordHar) formatter.add(`        await context.routeFromHAR(${quote(options.contextOptions.recordHar.path)});`);
                return formatter.format();
            }
            generateStandaloneFooter(saveStorage) {
                const storageStateLine = saveStorage ? `\n  await context.storageState({ path: ${quote(saveStorage)} });` : '';
                return `\n  // ---------------------${storageStateLine}
  await context.close();
  await browser.close();
})();`;
            }
        }
        function formatOptions(value, hasArguments) {
            const keys = Object.keys(value).filter((key) => value[key] !== undefined);
            if (!keys.length) return '';
            return (hasArguments ? ', ' : '') + formatObject(value);
        }
        function formatContextOptions(options, deviceName) {
            const device = deviceName && deviceDescriptors[deviceName];
            options = {
                ...options,
                recordHar: undefined,
            };
            if (!device) return formatObjectOrVoid(options);
            let serializedObject = formatObjectOrVoid(sanitizeDeviceOptions(device, options));
            if (!serializedObject) serializedObject = '{\n}';
            const lines = serializedObject.split('\n');
            lines.splice(1, 0, `...devices[${quote(deviceName)}],`);
            return lines.join('\n');
        }
        class JavaScriptFormatter {
            _baseIndent;
            _baseOffset;
            _lines = [];
            constructor(offset = 0) {
                this._baseIndent = ' '.repeat(2);
                this._baseOffset = ' '.repeat(offset);
            }
            prepend(text) {
                const trim = isMultilineString(text) ? (line) => line : (line) => line.trim();
                this._lines = text.trim().split('\n').map(trim).concat(this._lines);
            }
            add(text) {
                const trim = isMultilineString(text) ? (line) => line : (line) => line.trim();
                this._lines.push(...text.trim().split('\n').map(trim));
            }
            newLine() {
                this._lines.push('');
            }
            format() {
                let spaces = '';
                let previousLine = '';
                return this._lines
                    .map((line) => {
                        if (line === '') return line;
                        if (line.startsWith('}') || line.startsWith(']')) spaces = spaces.substring(this._baseIndent.length);
                        const extraSpaces = /^(for|while|if|try).*\(.*\)$/.test(previousLine) ? this._baseIndent : '';
                        previousLine = line;
                        const callCarryOver = line.startsWith('.set');
                        line = spaces + extraSpaces + (callCarryOver ? this._baseIndent : '') + line;
                        if (line.endsWith('{') || line.endsWith('[')) spaces += this._baseIndent;
                        return this._baseOffset + line;
                    })
                    .join('\n');
            }
        }
        function quote(text) {
            return escapeWithQuotes(text, "'");
        }
        function quoteMultiline(text, indent = '  ') {
            const escape = (text) => text.replace(/\\/g, '\\\\').replace(/`/g, '\\`').replace(/\$\{/g, '\\${');
            const lines = text.split('\n');
            if (lines.length === 1) return '`' + escape(text) + '`';
            return '`\n' + lines.map((line) => indent + escape(line)).join('\n') + `\n${indent}\``;
        }
        function isMultilineString(text) {
            return text.match(/`[\S\s]*`/)?.[0].includes('\n');
        }

        return { JavaScriptLanguageGenerator, JavaScriptFormatter };
    })();

    const { PythonLanguageGenerator } = (() => {
        class PythonLanguageGenerator {
            id;
            groupName = 'Python';
            name;
            highlighter = 'python';
            _awaitPrefix;
            _asyncPrefix;
            _isAsync;
            _isPyTest;
            _pageAliases = new Map();
            constructor(isAsync, isPyTest) {
                this.id = isPyTest ? 'python-pytest' : isAsync ? 'python-async' : 'python';
                this.name = isPyTest ? 'Pytest' : isAsync ? 'Library Async' : 'Library';
                this._isAsync = isAsync;
                this._isPyTest = isPyTest;
                this._awaitPrefix = isAsync ? 'await ' : '';
                this._asyncPrefix = isAsync ? 'async ' : '';
            }
            reset() {
                this._pageAliases.clear();
            }
            _pageAlias(pageGuid) {
                let alias = this._pageAliases.get(pageGuid);
                if (!alias) {
                    alias = 'page' + (this._pageAliases.size || '');
                    this._pageAliases.set(pageGuid, alias);
                }
                return alias;
            }
            generateAction(actionInContext, options) {
                const action = actionInContext.action;
                const pageAlias = this._pageAlias(actionInContext.pageGuid);
                if (this._isPyTest && (action.name === 'openPage' || action.name === 'closePage')) return '';
                const formatter = new PythonFormatter(4);
                if (action.name === 'openPage') {
                    formatter.add(`${pageAlias} = ${this._awaitPrefix}context.new_page()`);
                    if (action.url && action.url !== 'about:blank' && action.url !== 'chrome://newtab/')
                        formatter.add(`${this._awaitPrefix}${pageAlias}.goto(${quote(action.url)})`);
                    return formatter.format();
                }
                const subject = pageAlias;
                const signals = toSignalMap(actionInContext);
                if (signals.dialog) formatter.add(`  ${pageAlias}.once("dialog", lambda dialog: dialog.dismiss())`);
                let code = `${this._awaitPrefix}${this._generateActionCall(subject, actionInContext)}`;
                if (signals.popup) {
                    const popupAlias = this._pageAlias(signals.popup.popupPageGuid);
                    code = `${this._asyncPrefix}with ${pageAlias}.expect_popup() as ${popupAlias}_info {
        ${code}
      }
      ${popupAlias} = ${this._awaitPrefix}${popupAlias}_info.value`;
                }
                if (signals.download) {
                    code = `${this._asyncPrefix}with ${pageAlias}.expect_download() as download${signals.download.downloadAlias}_info {
        ${code}
      }
      download${signals.download.downloadAlias} = ${this._awaitPrefix}download${signals.download.downloadAlias}_info.value`;
                }
                formatter.add(code);
                if (options.generateExpectSignal && signals.expect) formatter.add(this.generateAction(expectSignalAction(actionInContext, signals.expect), options));
                return formatter.format();
            }
            _generateActionCall(subject, actionInContext) {
                const action = actionInContext.action;
                switch (action.name) {
                    case 'openPage':
                        throw Error('Not reached');
                    case 'closePage':
                        return `${subject}.close()`;
                    case 'click': {
                        let method = 'click';
                        if (action.clickCount === 2) method = 'dblclick';
                        const options = toClickOptionsForSourceCode(action);
                        const optionsString = formatOptions(options, false);
                        return `${subject}.${this._asLocator(action.selector)}.${method}(${optionsString})`;
                    }
                    case 'hover':
                        return `${subject}.${this._asLocator(action.selector)}.hover(${formatOptions(
                            {
                                position: action.position,
                            },
                            false,
                        )})`;
                    case 'check':
                        return `${subject}.${this._asLocator(action.selector)}.check()`;
                    case 'uncheck':
                        return `${subject}.${this._asLocator(action.selector)}.uncheck()`;
                    case 'fill':
                        return `${subject}.${this._asLocator(action.selector)}.fill(${quote(action.text)})`;
                    case 'setInputFiles':
                        return `${subject}.${this._asLocator(action.selector)}.set_input_files(${formatValue(action.files.length === 1 ? action.files[0] : action.files)})`;
                    case 'press': {
                        const modifiers = toKeyboardModifiers(action.modifiers);
                        const shortcut = [...modifiers, action.key].join('+');
                        return `${subject}.${this._asLocator(action.selector)}.press(${quote(shortcut)})`;
                    }
                    case 'navigate':
                        return `${subject}.goto(${quote(action.url)})`;
                    case 'select':
                        return `${subject}.${this._asLocator(action.selector)}.select_option(${formatValue(action.options.length === 1 ? action.options[0] : action.options)})`;
                    case 'assertText':
                        return `expect(${subject}.${this._asLocator(action.selector)}).${action.substring ? 'to_contain_text' : 'to_have_text'}(${quote(action.text)})`;
                    case 'assertChecked':
                        return `expect(${subject}.${this._asLocator(action.selector)}).${action.checked ? 'to_be_checked()' : 'not_to_be_checked()'}`;
                    case 'assertVisible':
                        return `expect(${subject}.${this._asLocator(action.selector)}).to_be_visible()`;
                    case 'assertValue': {
                        const assertion = action.value ? `to_have_value(${quote(action.value)})` : `to_be_empty()`;
                        return `expect(${subject}.${this._asLocator(action.selector)}).${assertion}`;
                    }
                    case 'assertSnapshot':
                        return `expect(${subject}.${this._asLocator(action.selector)}).to_match_aria_snapshot(${quote(action.ariaSnapshot)})`;
                }
            }
            _asLocator(selector) {
                return asLocator('python', selector);
            }
            generateHeader(options) {
                const formatter = new PythonFormatter();
                const recordHar = options.contextOptions.recordHar;
                if (this._isPyTest) {
                    const contextOptions = formatContextOptions(options.contextOptions, options.deviceName, true);
                    const fixture = contextOptions
                        ? `

@pytest.fixture(scope="session")
def browser_context_args(browser_context_args, playwright) {
    return {${contextOptions}}
}
`
                        : '';
                    formatter.add(`${options.deviceName || contextOptions ? 'import pytest\n' : ''}import re
from playwright.sync_api import Page, expect
${fixture}

def test_example(page: Page) -> None {`);
                    if (recordHar)
                        formatter.add(`    page.route_from_har(${quote(recordHar.path)}${typeof recordHar.urlFilter === 'string' ? `, url=${quote(recordHar.urlFilter)}` : ''})`);
                } else if (this._isAsync) {
                    formatter.add(`
import asyncio
import re
from playwright.async_api import Playwright, async_playwright, expect


async def run(playwright: Playwright) -> None {
    browser = await playwright.${options.browserName}.launch(${formatOptions(options.launchOptions, false)})
    context = await browser.new_context(${formatContextOptions(options.contextOptions, options.deviceName)})`);
                    if (recordHar)
                        formatter.add(
                            `    await context.route_from_har(${quote(recordHar.path)}${typeof recordHar.urlFilter === 'string' ? `, url=${quote(recordHar.urlFilter)}` : ''})`,
                        );
                } else {
                    formatter.add(`
import re
from playwright.sync_api import Playwright, sync_playwright, expect


def run(playwright: Playwright) -> None {
    browser = playwright.${options.browserName}.launch(${formatOptions(options.launchOptions, false)})
    context = browser.new_context(${formatContextOptions(options.contextOptions, options.deviceName)})`);
                    if (recordHar)
                        formatter.add(
                            `    context.route_from_har(${quote(recordHar.path)}${typeof recordHar.urlFilter === 'string' ? `, url=${quote(recordHar.urlFilter)}` : ''})`,
                        );
                }
                return formatter.format();
            }
            generateFooter(saveStorage) {
                if (this._isPyTest) {
                    return '';
                } else if (this._isAsync) {
                    const storageStateLine = saveStorage ? `\n    await context.storage_state(path=${quote(saveStorage)})` : '';
                    return `\n    # ---------------------${storageStateLine}
    await context.close()
    await browser.close()


async def main() -> None:
    async with async_playwright() as playwright:
        await run(playwright)


asyncio.run(main())
`;
                } else {
                    const storageStateLine = saveStorage ? `\n    context.storage_state(path=${quote(saveStorage)})` : '';
                    return `\n    # ---------------------${storageStateLine}
    context.close()
    browser.close()


with sync_playwright() as playwright:
    run(playwright)
`;
                }
            }
        }
        function formatValue(value) {
            if (value === false) return 'False';
            if (value === true) return 'True';
            if (value === undefined) return 'None';
            if (Array.isArray(value)) return `[${value.map(formatValue).join(', ')}]`;
            if (typeof value === 'string') return quote(value);
            if (typeof value === 'object') return JSON.stringify(value);
            return String(value);
        }
        function formatOptions(value, hasArguments, asDict) {
            const keys = Object.keys(value)
                .filter((key) => value[key] !== undefined)
                .sort();
            if (!keys.length) return '';
            return (
                (hasArguments ? ', ' : '') +
                keys
                    .map((key) => {
                        if (asDict) return `"${toSnakeCase(key)}": ${formatValue(value[key])}`;
                        return `${toSnakeCase(key)}=${formatValue(value[key])}`;
                    })
                    .join(', ')
            );
        }
        function formatContextOptions(options, deviceName, asDict) {
            options = {
                ...options,
                recordHar: undefined,
            };
            const device = deviceName && deviceDescriptors[deviceName];
            if (!device) return formatOptions(options, false, asDict);
            return `**playwright.devices[${quote(deviceName)}]` + formatOptions(sanitizeDeviceOptions(device, options), true, asDict);
        }
        class PythonFormatter {
            _baseIndent;
            _baseOffset;
            _lines = [];
            constructor(offset = 0) {
                this._baseIndent = ' '.repeat(4);
                this._baseOffset = ' '.repeat(offset);
            }
            prepend(text) {
                this._lines = text
                    .trim()
                    .split('\n')
                    .map((line) => line.trim())
                    .concat(this._lines);
            }
            add(text) {
                this._lines.push(
                    ...text
                        .trim()
                        .split('\n')
                        .map((line) => line.trim()),
                );
            }
            newLine() {
                this._lines.push('');
            }
            format() {
                let spaces = '';
                const lines = [];
                this._lines.forEach((line) => {
                    if (line === '') return lines.push(line);
                    if (line === '}') {
                        spaces = spaces.substring(this._baseIndent.length);
                        return;
                    }
                    line = spaces + line;
                    if (line.endsWith('{')) {
                        spaces += this._baseIndent;
                        line = line.substring(0, line.length - 1).trimEnd() + ':';
                    }
                    return lines.push(this._baseOffset + line);
                });
                return lines.join('\n');
            }
        }
        function quote(text) {
            return escapeWithQuotes(text, '"');
        }

        return { PythonLanguageGenerator };
    })();

    const { JavaLanguageGenerator } = (() => {
        class JavaLanguageGenerator {
            id;
            groupName = 'Java';
            name;
            highlighter = 'java';
            _mode;
            _pageAliases = new Map();
            constructor(mode) {
                if (mode === 'library') {
                    this.name = 'Library';
                    this.id = 'java';
                } else if (mode === 'junit') {
                    this.name = 'JUnit';
                    this.id = 'java-junit';
                } else {
                    throw new Error(`Unknown Java language mode: ${mode}`);
                }
                this._mode = mode;
            }
            reset() {
                this._pageAliases.clear();
            }
            _pageAlias(pageGuid) {
                let alias = this._pageAliases.get(pageGuid);
                if (!alias) {
                    alias = 'page' + (this._pageAliases.size || '');
                    this._pageAliases.set(pageGuid, alias);
                }
                return alias;
            }
            generateAction(actionInContext, options) {
                const action = actionInContext.action;
                const pageAlias = this._pageAlias(actionInContext.pageGuid);
                const offset = this._mode === 'junit' ? 4 : 6;
                const formatter = new JavaScriptFormatter(offset);
                if (this._mode !== 'library' && (action.name === 'openPage' || action.name === 'closePage')) return '';
                if (action.name === 'openPage') {
                    formatter.add(`Page ${pageAlias} = context.newPage();`);
                    if (action.url && action.url !== 'about:blank' && action.url !== 'chrome://newtab/') formatter.add(`${pageAlias}.navigate(${quote(action.url)});`);
                    return formatter.format();
                }
                const subject = pageAlias;
                const signals = toSignalMap(actionInContext);
                if (signals.dialog) {
                    formatter.add(`  ${pageAlias}.onceDialog(dialog -> {
        System.out.println(String.format("Dialog message: %s", dialog.message()));
        dialog.dismiss();
      });`);
                }
                let code = this._generateActionCall(subject, actionInContext);
                if (signals.popup) {
                    const popupAlias = this._pageAlias(signals.popup.popupPageGuid);
                    code = `Page ${popupAlias} = ${pageAlias}.waitForPopup(() -> {
        ${code}
      });`;
                }
                if (signals.download) {
                    code = `Download download${signals.download.downloadAlias} = ${pageAlias}.waitForDownload(() -> {
        ${code}
      });`;
                }
                formatter.add(code);
                if (options.generateExpectSignal && signals.expect) formatter.add(this.generateAction(expectSignalAction(actionInContext, signals.expect), options));
                return formatter.format();
            }
            _generateActionCall(subject, actionInContext) {
                const action = actionInContext.action;
                switch (action.name) {
                    case 'openPage':
                        throw Error('Not reached');
                    case 'closePage':
                        return `${subject}.close();`;
                    case 'click': {
                        let method = 'click';
                        if (action.clickCount === 2) method = 'dblclick';
                        const options = toClickOptionsForSourceCode(action);
                        const optionsText = formatClickOptions(options);
                        return `${subject}.${this._asLocator(action.selector)}.${method}(${optionsText});`;
                    }
                    case 'hover': {
                        const optionsText = action.position ? `new Locator.HoverOptions().setPosition(${action.position.x}, ${action.position.y})` : '';
                        return `${subject}.${this._asLocator(action.selector)}.hover(${optionsText});`;
                    }
                    case 'check':
                        return `${subject}.${this._asLocator(action.selector)}.check();`;
                    case 'uncheck':
                        return `${subject}.${this._asLocator(action.selector)}.uncheck();`;
                    case 'fill':
                        return `${subject}.${this._asLocator(action.selector)}.fill(${quote(action.text)});`;
                    case 'setInputFiles':
                        return `${subject}.${this._asLocator(action.selector)}.setInputFiles(${formatPath(action.files.length === 1 ? action.files[0] : action.files)});`;
                    case 'press': {
                        const modifiers = toKeyboardModifiers(action.modifiers);
                        const shortcut = [...modifiers, action.key].join('+');
                        return `${subject}.${this._asLocator(action.selector)}.press(${quote(shortcut)});`;
                    }
                    case 'navigate':
                        return `${subject}.navigate(${quote(action.url)});`;
                    case 'select':
                        return `${subject}.${this._asLocator(action.selector)}.selectOption(${formatSelectOption(action.options.length === 1 ? action.options[0] : action.options)});`;
                    case 'assertText':
                        return `assertThat(${subject}.${this._asLocator(action.selector)}).${action.substring ? 'containsText' : 'hasText'}(${quote(action.text)});`;
                    case 'assertChecked':
                        return `assertThat(${subject}.${this._asLocator(action.selector)})${action.checked ? '' : '.not()'}.isChecked();`;
                    case 'assertVisible':
                        return `assertThat(${subject}.${this._asLocator(action.selector)}).isVisible();`;
                    case 'assertValue': {
                        const assertion = action.value ? `hasValue(${quote(action.value)})` : `isEmpty()`;
                        return `assertThat(${subject}.${this._asLocator(action.selector)}).${assertion};`;
                    }
                    case 'assertSnapshot':
                        return `assertThat(${subject}.${this._asLocator(action.selector)}).matchesAriaSnapshot(${quote(action.ariaSnapshot)});`;
                }
            }
            _asLocator(selector) {
                return asLocator('java', selector);
            }
            generateHeader(options) {
                const formatter = new JavaScriptFormatter();
                if (this._mode === 'junit') {
                    formatter.add(`
      import com.microsoft.playwright.junit.UsePlaywright;
      import com.microsoft.playwright.Page;
      import com.microsoft.playwright.options.*;

      ${options.contextOptions.recordHar ? `import java.nio.file.Paths;\n` : ''}import org.junit.jupiter.api.*;
      import static com.microsoft.playwright.assertions.PlaywrightAssertions.*;

      @UsePlaywright
      public class TestExample {
        @Test
        void test(Page page) {`);
                    if (options.contextOptions.recordHar) {
                        const url = options.contextOptions.recordHar.urlFilter;
                        const recordHarOptions =
                            typeof url === 'string'
                                ? `, new Page.RouteFromHAROptions()
            .setUrl(${quote(url)})`
                                : '';
                        formatter.add(`          page.routeFromHAR(Paths.get(${quote(options.contextOptions.recordHar.path)})${recordHarOptions});`);
                    }
                    return formatter.format();
                }
                formatter.add(`
    import com.microsoft.playwright.*;
    import com.microsoft.playwright.options.*;
    import static com.microsoft.playwright.assertions.PlaywrightAssertions.assertThat;
    ${options.contextOptions.recordHar ? `import java.nio.file.Paths;\n` : ''}import java.util.*;

    public class Example {
      public static void main(String[] args) {
        try (Playwright playwright = Playwright.create()) {
          Browser browser = playwright.${options.browserName}().launch(${formatLaunchOptions(options.launchOptions)});
          BrowserContext context = browser.newContext(${formatContextOptions(options.contextOptions, options.deviceName)});`);
                if (options.contextOptions.recordHar) {
                    const url = options.contextOptions.recordHar.urlFilter;
                    const recordHarOptions =
                        typeof url === 'string'
                            ? `, new BrowserContext.RouteFromHAROptions()
          .setUrl(${quote(url)})`
                            : '';
                    formatter.add(`          context.routeFromHAR(Paths.get(${quote(options.contextOptions.recordHar.path)})${recordHarOptions});`);
                }
                return formatter.format();
            }
            generateFooter(saveStorage) {
                const storageStateLine = saveStorage ? `\n      context.storageState(new BrowserContext.StorageStateOptions().setPath(${quote(saveStorage)}));\n` : '';
                if (this._mode === 'junit') {
                    return `${storageStateLine}  }
}`;
                }
                return `${storageStateLine}    }
  }
}`;
            }
        }
        function formatPath(files) {
            if (Array.isArray(files)) {
                if (files.length === 0) return 'new Path[0]';
                return `new Path[] {${files.map((s) => 'Paths.get(' + quote(s) + ')').join(', ')}}`;
            }
            return `Paths.get(${quote(files)})`;
        }
        function formatSelectOption(options) {
            if (Array.isArray(options)) {
                if (options.length === 0) return 'new String[0]';
                return `new String[] {${options.map((s) => quote(s)).join(', ')}}`;
            }
            return quote(options);
        }
        function formatLaunchOptions(options) {
            const lines = [];
            if (!Object.keys(options).filter((key) => options[key] !== undefined).length) return '';
            lines.push('new BrowserType.LaunchOptions()');
            if (options.channel) lines.push(`  .setChannel(${quote(options.channel)})`);
            if (typeof options.headless === 'boolean') lines.push(`  .setHeadless(false)`);
            return lines.join('\n');
        }
        function formatContextOptions(contextOptions, deviceName) {
            const lines = [];
            if (!Object.keys(contextOptions).length && !deviceName) return '';
            const device = deviceName ? deviceDescriptors[deviceName] : {};
            const options = {
                ...device,
                ...contextOptions,
            };
            lines.push('new Browser.NewContextOptions()');
            if (options.acceptDownloads) lines.push(`  .setAcceptDownloads(true)`);
            if (options.bypassCSP) lines.push(`  .setBypassCSP(true)`);
            if (options.colorScheme) lines.push(`  .setColorScheme(ColorScheme.${options.colorScheme.toUpperCase()})`);
            if (options.deviceScaleFactor) lines.push(`  .setDeviceScaleFactor(${options.deviceScaleFactor})`);
            if (options.geolocation) lines.push(`  .setGeolocation(${options.geolocation.latitude}, ${options.geolocation.longitude})`);
            if (options.hasTouch) lines.push(`  .setHasTouch(${options.hasTouch})`);
            if (options.isMobile) lines.push(`  .setIsMobile(${options.isMobile})`);
            if (options.locale) lines.push(`  .setLocale(${quote(options.locale)})`);
            if (options.proxy) lines.push(`  .setProxy(new Proxy(${quote(options.proxy.server)}))`);
            if (options.serviceWorkers) lines.push(`  .setServiceWorkers(ServiceWorkerPolicy.${options.serviceWorkers.toUpperCase()})`);
            if (options.storageState) lines.push(`  .setStorageStatePath(Paths.get(${quote(options.storageState)}))`);
            if (options.timezoneId) lines.push(`  .setTimezoneId(${quote(options.timezoneId)})`);
            if (options.userAgent) lines.push(`  .setUserAgent(${quote(options.userAgent)})`);
            if (options.viewport) lines.push(`  .setViewportSize(${options.viewport.width}, ${options.viewport.height})`);
            return lines.join('\n');
        }
        function formatClickOptions(options) {
            const lines = [];
            if (options.button) lines.push(`  .setButton(MouseButton.${options.button.toUpperCase()})`);
            if (options.modifiers) lines.push(`  .setModifiers(Arrays.asList(${options.modifiers.map((m) => `KeyboardModifier.${m.toUpperCase()}`).join(', ')}))`);
            if (options.clickCount) lines.push(`  .setClickCount(${options.clickCount})`);
            if (options.position) lines.push(`  .setPosition(${options.position.x}, ${options.position.y})`);
            if (!lines.length) return '';
            lines.unshift(`new Locator.ClickOptions()`);
            return lines.join('\n');
        }
        function quote(text) {
            return escapeWithQuotes(text, '"');
        }

        return { JavaLanguageGenerator };
    })();

    const { CSharpLanguageGenerator } = (() => {
        class CSharpLanguageGenerator {
            id;
            groupName = '.NET C#';
            name;
            highlighter = 'csharp';
            _mode;
            _pageAliases = new Map();
            constructor(mode) {
                if (mode === 'library') {
                    this.name = 'Library';
                    this.id = 'csharp';
                } else if (mode === 'mstest') {
                    this.name = 'MSTest';
                    this.id = 'csharp-mstest';
                } else if (mode === 'nunit') {
                    this.name = 'NUnit';
                    this.id = 'csharp-nunit';
                } else if (mode === 'xunit') {
                    this.name = 'xUnit';
                    this.id = 'csharp-xunit';
                } else {
                    throw new Error(`Unknown C# language mode: ${mode}`);
                }
                this._mode = mode;
            }
            reset() {
                this._pageAliases.clear();
            }
            _pageAlias(pageGuid) {
                let alias = this._pageAliases.get(pageGuid);
                if (!alias) {
                    alias = 'page' + (this._pageAliases.size || '');
                    if (this._mode !== 'library' && alias === 'page') alias = 'Page';
                    this._pageAliases.set(pageGuid, alias);
                }
                return alias;
            }
            generateAction(actionInContext, options) {
                const action = this._generateActionInner(actionInContext, options);
                if (action) return action;
                return '';
            }
            _generateActionInner(actionInContext, options) {
                const action = actionInContext.action;
                const pageAlias = this._pageAlias(actionInContext.pageGuid);
                if (this._mode !== 'library' && (action.name === 'openPage' || action.name === 'closePage')) return '';
                const formatter = new CSharpFormatter(this._mode === 'library' ? 0 : 8);
                if (action.name === 'openPage') {
                    formatter.add(`var ${pageAlias} = await context.NewPageAsync();`);
                    if (action.url && action.url !== 'about:blank' && action.url !== 'chrome://newtab/') formatter.add(`await ${pageAlias}.GotoAsync(${quote(action.url)});`);
                    return formatter.format();
                }
                const subject = pageAlias;
                const signals = toSignalMap(actionInContext);
                if (signals.dialog) {
                    formatter.add(`    void ${pageAlias}_Dialog${signals.dialog.dialogAlias}_EventHandler(object sender, IDialog dialog)
      {
          Console.WriteLine($"Dialog message: {dialog.Message}");
          dialog.DismissAsync();
          ${pageAlias}.Dialog -= ${pageAlias}_Dialog${signals.dialog.dialogAlias}_EventHandler;
      }
      ${pageAlias}.Dialog += ${pageAlias}_Dialog${signals.dialog.dialogAlias}_EventHandler;`);
                }
                const lines = [];
                lines.push(this._generateActionCall(subject, actionInContext));
                if (signals.download) {
                    lines.unshift(`var download${signals.download.downloadAlias} = await ${pageAlias}.RunAndWaitForDownloadAsync(async () =>\n{`);
                    lines.push(`});`);
                }
                if (signals.popup) {
                    const popupAlias = this._pageAlias(signals.popup.popupPageGuid);
                    lines.unshift(`var ${popupAlias} = await ${pageAlias}.RunAndWaitForPopupAsync(async () =>\n{`);
                    lines.push(`});`);
                }
                for (const line of lines) formatter.add(line);
                if (options.generateExpectSignal && signals.expect) formatter.add(this.generateAction(expectSignalAction(actionInContext, signals.expect), options));
                return formatter.format();
            }
            _generateActionCall(subject, actionInContext) {
                const action = actionInContext.action;
                switch (action.name) {
                    case 'openPage':
                        throw Error('Not reached');
                    case 'closePage':
                        return `await ${subject}.CloseAsync();`;
                    case 'click': {
                        let method = 'Click';
                        if (action.clickCount === 2) method = 'DblClick';
                        const options = toClickOptionsForSourceCode(action);
                        if (!Object.entries(options).length) return `await ${subject}.${this._asLocator(action.selector)}.${method}Async();`;
                        const optionsString = formatObject(options, '    ');
                        return `await ${subject}.${this._asLocator(action.selector)}.${method}Async(${optionsString});`;
                    }
                    case 'hover': {
                        const optionsString = action.position
                            ? formatObject(
                                  {
                                      position: action.position,
                                  },
                                  '    ',
                              )
                            : '';
                        return `await ${subject}.${this._asLocator(action.selector)}.HoverAsync(${optionsString});`;
                    }
                    case 'check':
                        return `await ${subject}.${this._asLocator(action.selector)}.CheckAsync();`;
                    case 'uncheck':
                        return `await ${subject}.${this._asLocator(action.selector)}.UncheckAsync();`;
                    case 'fill':
                        return `await ${subject}.${this._asLocator(action.selector)}.FillAsync(${quote(action.text)});`;
                    case 'setInputFiles':
                        return `await ${subject}.${this._asLocator(action.selector)}.SetInputFilesAsync(${formatObject(action.files)});`;
                    case 'press': {
                        const modifiers = toKeyboardModifiers(action.modifiers);
                        const shortcut = [...modifiers, action.key].join('+');
                        return `await ${subject}.${this._asLocator(action.selector)}.PressAsync(${quote(shortcut)});`;
                    }
                    case 'navigate':
                        return `await ${subject}.GotoAsync(${quote(action.url)});`;
                    case 'select':
                        return `await ${subject}.${this._asLocator(action.selector)}.SelectOptionAsync(${formatObject(action.options)});`;
                    case 'assertText':
                        return `await Expect(${subject}.${this._asLocator(action.selector)}).${action.substring ? 'ToContainTextAsync' : 'ToHaveTextAsync'}(${quote(action.text)});`;
                    case 'assertChecked':
                        return `await Expect(${subject}.${this._asLocator(action.selector)})${action.checked ? '' : '.Not'}.ToBeCheckedAsync();`;
                    case 'assertVisible':
                        return `await Expect(${subject}.${this._asLocator(action.selector)}).ToBeVisibleAsync();`;
                    case 'assertValue': {
                        const assertion = action.value ? `ToHaveValueAsync(${quote(action.value)})` : `ToBeEmptyAsync()`;
                        return `await Expect(${subject}.${this._asLocator(action.selector)}).${assertion};`;
                    }
                    case 'assertSnapshot':
                        return `await Expect(${subject}.${this._asLocator(action.selector)}).ToMatchAriaSnapshotAsync(${quote(action.ariaSnapshot)});`;
                }
            }
            _asLocator(selector) {
                return asLocator('csharp', selector);
            }
            generateHeader(options) {
                if (this._mode === 'library') return this.generateStandaloneHeader(options);
                return this.generateTestRunnerHeader(options);
            }
            generateStandaloneHeader(options) {
                const formatter = new CSharpFormatter(0);
                formatter.add(`
      using Microsoft.Playwright;
      using System;
      using System.Threading.Tasks;

      using var playwright = await Playwright.CreateAsync();
      await using var browser = await playwright.${toPascal(options.browserName)}.LaunchAsync(${formatObject(options.launchOptions, '    ')});
      var context = await browser.NewContextAsync(${formatContextOptions(options.contextOptions, options.deviceName)});`);
                if (options.contextOptions.recordHar) {
                    const url = options.contextOptions.recordHar.urlFilter;
                    formatter.add(
                        `      await context.RouteFromHARAsync(${quote(options.contextOptions.recordHar.path)}${
                            url
                                ? `, ${formatObject(
                                      {
                                          url,
                                      },
                                      '    ',
                                  )}`
                                : ''
                        });`,
                    );
                }
                formatter.newLine();
                return formatter.format();
            }
            generateTestRunnerHeader(options) {
                const formatter = new CSharpFormatter(0);
                const playwrightNamespace = this._mode === 'nunit' ? 'NUnit' : this._mode === 'xunit' ? 'Xunit' : 'MSTest';
                const classAttributes =
                    this._mode === 'nunit'
                        ? `[Parallelizable(ParallelScope.Self)]
      [TestFixture]
      `
                        : this._mode === 'mstest'
                          ? `[TestClass]
      `
                          : '';
                formatter.add(`
      using Microsoft.Playwright.${playwrightNamespace};
      using Microsoft.Playwright;${this._mode === 'xunit' ? `\n      using Xunit;` : ''}

      ${classAttributes}public class Tests : PageTest
      {`);
                const formattedContextOptions = formatContextOptions(options.contextOptions, options.deviceName);
                if (formattedContextOptions) {
                    formatter.add(`public override BrowserNewContextOptions ContextOptions()
      {
          return ${formattedContextOptions};
      }`);
                    formatter.newLine();
                }
                const testAttribute = this._mode === 'nunit' ? 'Test' : this._mode === 'xunit' ? 'Fact' : 'TestMethod';
                formatter.add(`    [${testAttribute}]
    public async Task MyTest()
    {`);
                if (options.contextOptions.recordHar) {
                    const url = options.contextOptions.recordHar.urlFilter;
                    formatter.add(
                        `    await Context.RouteFromHARAsync(${quote(options.contextOptions.recordHar.path)}${
                            url
                                ? `, ${formatObject(
                                      {
                                          url,
                                      },
                                      '    ',
                                  )}`
                                : ''
                        });`,
                    );
                }
                return formatter.format();
            }
            generateFooter(saveStorage) {
                const offset = this._mode === 'library' ? '' : '        ';
                let storageStateLine = saveStorage ? `\n${offset}await context.StorageStateAsync(new()\n${offset}{\n${offset}    Path = ${quote(saveStorage)}\n${offset}});\n` : '';
                if (this._mode !== 'library') storageStateLine += `    }\n}\n`;
                return storageStateLine;
            }
        }
        function formatObject(value, indent = '    ', name = '') {
            if (typeof value === 'string') {
                if (['colorScheme', 'modifiers', 'button', 'recordHarContent', 'recordHarMode', 'serviceWorkers'].includes(name)) return `${getEnumName(name)}.${toPascal(value)}`;
                return quote(value);
            }
            if (Array.isArray(value)) return `new[] { ${value.map((o) => formatObject(o, indent, name)).join(', ')} }`;
            if (typeof value === 'object') {
                const keys = Object.keys(value)
                    .filter((key) => value[key] !== undefined)
                    .sort();
                if (!keys.length) return `new()`;
                const tokens = [];
                for (const key of keys) {
                    const property = getPropertyName(key);
                    tokens.push(`${property} = ${formatObject(value[key], indent, key)},`);
                }
                return `new()\n{\n${indent}${tokens.join(`\n${indent}`)}\n${indent}}`;
            }
            if (name === 'latitude' || name === 'longitude') return String(value) + 'm';
            return String(value);
        }
        function getEnumName(value) {
            switch (value) {
                case 'modifiers':
                    return 'KeyboardModifier';
                case 'button':
                    return 'MouseButton';
                case 'recordHarMode':
                    return 'HarMode';
                case 'recordHarContent':
                    return 'HarContentPolicy';
                case 'serviceWorkers':
                    return 'ServiceWorkerPolicy';
                default:
                    return toPascal(value);
            }
        }
        function getPropertyName(key) {
            switch (key) {
                case 'storageState':
                    return 'StorageStatePath';
                case 'viewport':
                    return 'ViewportSize';
                default:
                    return toPascal(key);
            }
        }
        function toPascal(value) {
            return value[0].toUpperCase() + value.slice(1);
        }
        function formatContextOptions(contextOptions, deviceName) {
            const options = {
                ...contextOptions,
            };
            delete options.recordHar;
            const device = deviceName && deviceDescriptors[deviceName];
            if (!device) {
                if (!Object.entries(options).length) return '';
                return formatObject(options, '    ');
            }
            if (!Object.entries(sanitizeDeviceOptions(device, options)).length) return `playwright.Devices[${quote(deviceName)}]`;
            delete options['defaultBrowserType'];
            return formatObject(options, '    ');
        }
        class CSharpFormatter {
            _baseIndent;
            _baseOffset;
            _lines = [];
            constructor(offset = 0) {
                this._baseIndent = ' '.repeat(4);
                this._baseOffset = ' '.repeat(offset);
            }
            prepend(text) {
                this._lines = text
                    .trim()
                    .split('\n')
                    .map((line) => line.trim())
                    .concat(this._lines);
            }
            add(text) {
                this._lines.push(
                    ...text
                        .trim()
                        .split('\n')
                        .map((line) => line.trim()),
                );
            }
            newLine() {
                this._lines.push('');
            }
            format() {
                let spaces = '';
                let previousLine = '';
                return this._lines
                    .map((line) => {
                        if (line === '') return line;
                        if (line.startsWith('}') || line.startsWith(']') || line.includes('});') || line === ');') spaces = spaces.substring(this._baseIndent.length);
                        const extraSpaces = /^(for|while|if).*\(.*\)$/.test(previousLine) ? this._baseIndent : '';
                        previousLine = line;
                        line = spaces + extraSpaces + line;
                        if (line.endsWith('{') || line.endsWith('[') || line.endsWith('(')) spaces += this._baseIndent;
                        if (line.endsWith('));')) spaces = spaces.substring(this._baseIndent.length);
                        return this._baseOffset + line;
                    })
                    .join('\n');
            }
        }
        function quote(text) {
            return escapeWithQuotes(text, '"');
        }

        return { CSharpLanguageGenerator };
    })();

    const { JsonlLanguageGenerator } = (() => {
        class JsonlLanguageGenerator {
            id = 'jsonl';
            groupName = '';
            name = 'JSONL';
            highlighter = 'javascript';
            reset() {}
            generateAction(actionInContext, options) {
                const locator = actionInContext.action.selector ? JSON.parse(asLocator('jsonl', actionInContext.action.selector)) : undefined;
                const entry = {
                    ...actionInContext.action,
                    signals: actionInContext.signals,
                    pageGuid: actionInContext.pageGuid,
                    locator,
                    ariaSnapshot: undefined,
                };
                const lines = [JSON.stringify(entry)];
                const expect = toSignalMap(actionInContext).expect;
                if (options.generateExpectSignal && expect) lines.push(this.generateAction(expectSignalAction(actionInContext, expect), options));
                return lines.join('\n');
            }
            generateHeader(options) {
                return JSON.stringify(options);
            }
            generateFooter() {
                return '';
            }
        }

        return { JsonlLanguageGenerator };
    })();

    function languageSet() {
        return new Set([
            new JavaScriptLanguageGenerator(true),
            new JavaScriptLanguageGenerator(false),
            new PythonLanguageGenerator(false, true),
            new PythonLanguageGenerator(false, false),
            new PythonLanguageGenerator(true, false),
            new CSharpLanguageGenerator('mstest'),
            new CSharpLanguageGenerator('nunit'),
            new CSharpLanguageGenerator('xunit'),
            new CSharpLanguageGenerator('library'),
            new JavaLanguageGenerator('junit'),
            new JavaLanguageGenerator('library'),
            new JsonlLanguageGenerator(),
        ]);
    }

    return { languageSet, generateCode };
})
