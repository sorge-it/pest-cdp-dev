// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: JavaScript without types, in one function on the helpers of `locator.js`; see THIRD-PARTY-NOTICES.md.

// The recorder and the picker of a page, from `recorder.ts`, `highlight.ts` and `clipPaths.ts` of Playwright.
(function installRecorder(engine, locators, { binding, property, api, hideToolbar }) {
    if (globalThis[property]) {
        return;
    }
    // The parts of `InjectedScript` of Playwright that the recorder uses. Each call has the caches of
    // the engine for itself.
    const testIdOf = (options) => options?.testIdAttributeName ?? 'data-testid';
    const using = (call, testId = 'data-testid') => {
        let result = null;

        engine(
            [],
            'console',
            {
                testId,
                use: (tools) => {
                    result = { value: call(tools) };
                },
            },
            false,
            true,
            [],
            false,
        );

        return result.value;
    };
    // The timers of the browser, also with the clock of the test.
    const builtins = globalThis.__pwClock?.builtins ?? { setTimeout: globalThis.setTimeout.bind(globalThis), clearTimeout: globalThis.clearTimeout.bind(globalThis) };
    const injectedScript = {
        window: globalThis,
        document,
        createHighlight: () => new Highlight(injectedScript),
        generateSelector: (element, options) =>
            using(({ generateSelector, parseSelector, querySelectorAll }) => {
                const selector = generateSelector(element, options);

                return { selector, elements: querySelectorAll(parseSelector(selector), document) };
            }, testIdOf(options)),
        ariaSnapshot: (element, { mode }) => using(({ ariaSnapshot, toYaml }) => toYaml(ariaSnapshot(element, { mode, prefix: '' }).value, mode === 'codegen')),
        ariaSnapshotForRecorder: () =>
            using(({ takeSnapshot, toYaml }) => {
                const { value, refs } = takeSnapshot(document.body, { mode: 'ai', prefix: '' });

                return { ariaSnapshot: toYaml(value), refs };
            }),
        utils: {
            builtins,
            asLocator: (language, selector) => using((tools) => locators(tools)(language, selector)),
            elementText: (cache, element) => using(({ textOf }) => textOf(element)),
            normalizeWhiteSpace: (text) => using(({ normalize }) => normalize(text)),
            isInsideScope: (scope, element) => {
                for (let node = element; node; node = node.getRootNode().host) {
                    if (scope.contains(node)) {
                        return true;
                    }
                }

                return false;
            },
            generateAriaTree: () => ({ root: using(({ autoexpectTree }) => autoexpectTree()) }),
            findNewElement: (before, after) => using(({ findNewElement }) => findNewElement(before, after)),
        },
    };

    const highlightCSS = `
:host { font-size: 13px; font-family: system-ui, "Ubuntu", "Droid Sans", sans-serif; color: #333; color-scheme: light; }
svg { position: absolute; height: 0; }
x-pw-tooltip { backdrop-filter: blur(5px); background-color: white; border-radius: 6px; box-shadow: 0 0.5rem 1.2rem rgba(0,0,0,.3); display: none; font-size: 12.8px; font-weight: normal; left: 0; line-height: 1.5; max-width: 600px; position: absolute; top: 0; padding: 0; flex-direction: column; overflow: hidden; }
x-pw-tooltip-line { display: flex; max-width: 600px; padding: 6px; user-select: none; cursor: pointer; }
x-pw-dialog { background-color: white; pointer-events: auto; border-radius: 6px; box-shadow: 0 0.5rem 1.2rem rgba(0,0,0,.3); display: flex; flex-direction: column; position: absolute; z-index: 10; font-size: 13px; }
x-pw-dialog:not(.autosize) { width: 400px; height: 150px; }
x-pw-dialog-body { display: flex; flex-direction: column; flex: auto; }
x-pw-dialog-body label { margin: 5px 8px; display: flex; flex-direction: row; align-items: center; }
x-pw-highlight { position: absolute; top: 0; left: 0; width: 0; height: 0; }
x-pw-tool-gripper { height: 28px; width: 24px; margin: 2px 0; cursor: grab; }
x-pw-tool-gripper:active { cursor: grabbing; }
x-pw-tool-gripper > x-div { width: 16px; height: 16px; margin: 6px 4px; clip-path: url(#icon-gripper); background-color: #555555; }
x-pw-tools-list > label { display: flex; align-items: center; margin: 0 10px; user-select: none; }
x-pw-tools-list { display: flex; width: 100%; border-bottom: 1px solid #dddddd; }
x-pw-tool-item { pointer-events: auto; height: 28px; width: 28px; border-radius: 3px; }
x-pw-tool-item:not(.disabled) { cursor: pointer; }
x-pw-tool-item:not(.disabled):hover { background-color: hsl(0, 0%, 86%); }
x-pw-tool-item.toggled { background-color: rgba(138, 202, 228, 0.5); }
x-pw-tool-item.toggled:not(.disabled):hover { background-color: #8acae4c4; }
x-pw-tool-item > x-div { width: 16px; height: 16px; margin: 6px; background-color: #3a3a3a; }
x-pw-tool-item.disabled > x-div { background-color: rgba(97, 97, 97, 0.5); cursor: default; }
x-pw-tool-item.record.toggled { background-color: transparent; }
x-pw-tool-item.record.toggled:not(.disabled):hover { background-color: hsl(0, 0%, 86%); }
x-pw-tool-item.record.toggled > x-div { background-color: #a1260d; }
x-pw-tool-item.record.disabled.toggled > x-div { opacity: 0.8; }
x-pw-tool-item.accept > x-div { background-color: #388a34; }
x-pw-tool-item.record > x-div { clip-path: url(#icon-circle-large-filled); }
x-pw-tool-item.record.toggled > x-div { clip-path: url(#icon-stop-circle); }
x-pw-tool-item.pick-locator > x-div { clip-path: url(#icon-inspect); }
x-pw-tool-item.text > x-div { clip-path: url(#icon-whole-word); }
x-pw-tool-item.visibility > x-div { clip-path: url(#icon-eye); }
x-pw-tool-item.value > x-div { clip-path: url(#icon-symbol-constant); }
x-pw-tool-item.snapshot > x-div { clip-path: url(#icon-gist); }
x-pw-tool-item.accept > x-div { clip-path: url(#icon-check); }
x-pw-tool-item.cancel > x-div { clip-path: url(#icon-close); }
x-pw-tool-item.succeeded > x-div { clip-path: url(#icon-pass); background-color: #388a34 !important; }
x-pw-overlay { position: absolute; top: 0; max-width: min-content; z-index: 2147483647; background: transparent; pointer-events: auto; }
x-pw-overlay x-pw-tools-list { background-color: #ffffffdd; box-shadow: rgba(0, 0, 0, 0.1) 0px 5px 5px; border-radius: 3px; border-bottom: none; }
x-pw-overlay x-pw-tool-item { margin: 2px; }
textarea.text-editor { font-family: system-ui,Ubuntu,Droid Sans,sans-serif; flex: auto; border: none; margin: 6px 10px; color: #333; outline: 1px solid transparent!important; resize: none; padding: 0; font-size: 13px; }
textarea.text-editor.does-not-match { outline: 1px solid red !important; }
x-div { display: block; }
x-spacer { flex: auto; }
* { box-sizing: border-box; }
*[hidden] { display: none !important; }
x-pw-action-list { flex: auto; display: flex; flex-direction: column; user-select: none; }
x-pw-action-item { padding: 6px 10px; cursor: pointer; overflow: hidden; }
x-pw-action-item:hover { background-color: hsl(0, 0%, 95%); }
x-pw-action-item:last-child { border-bottom-left-radius: 6px; border-bottom-right-radius: 6px; }
`;
    class Highlight {
        _glassPaneElement;
        _glassPaneShadow;
        _renderedEntries = [];
        _injectedScript;
        constructor(injectedScript) {
            this._injectedScript = injectedScript;
            const document = injectedScript.document;
            this._glassPaneElement = document.createElement('x-pw-glass');
            this._glassPaneElement.setAttribute('popover', 'manual');
            this._glassPaneElement.style.inset = '0';
            this._glassPaneElement.style.width = '100%';
            this._glassPaneElement.style.height = '100%';
            this._glassPaneElement.style.maxWidth = 'none';
            this._glassPaneElement.style.maxHeight = 'none';
            this._glassPaneElement.style.padding = '0';
            this._glassPaneElement.style.margin = '0';
            this._glassPaneElement.style.border = 'none';
            this._glassPaneElement.style.overflow = 'visible';
            this._glassPaneElement.style.pointerEvents = 'none';
            this._glassPaneElement.style.display = 'flex';
            this._glassPaneElement.style.backgroundColor = 'transparent';
            this._glassPaneShadow = this._glassPaneElement.attachShadow({
                mode: 'closed',
            });

            const sheet = new this._injectedScript.window.CSSStyleSheet();
            sheet.replaceSync(highlightCSS);
            this._glassPaneShadow.adoptedStyleSheets.push(sheet);
        }
        install() {
            if (!this._injectedScript.document.documentElement) return;
            if (!this._injectedScript.document.documentElement.contains(this._glassPaneElement) || this._glassPaneElement.nextElementSibling)
                this._injectedScript.document.documentElement.appendChild(this._glassPaneElement);
            this._bringToFront();
        }
        uninstall() {
            this._glassPaneElement.remove();
        }
        _bringToFront() {
            this._glassPaneElement.hidePopover();
            this._glassPaneElement.showPopover();
        }
        clearHighlight() {
            for (const entry of this._renderedEntries) {
                entry.highlightElement?.remove();
                entry.tooltipElement?.remove();
            }
            this._renderedEntries = [];
        }
        updateHighlight(entries) {
            if (this._highlightIsUpToDate(entries)) return;
            this.clearHighlight();
            for (const entry of entries) {
                const highlightElement = this._createHighlightElement();
                this._glassPaneShadow.appendChild(highlightElement);
                let tooltipElement;
                if (entry.tooltipText) {
                    tooltipElement = this._injectedScript.document.createElement('x-pw-tooltip');
                    this._glassPaneShadow.appendChild(tooltipElement);
                    tooltipElement.style.top = '0';
                    tooltipElement.style.left = '0';
                    tooltipElement.style.display = 'flex';
                    const lineElement = this._injectedScript.document.createElement('x-pw-tooltip-line');
                    lineElement.textContent = entry.tooltipText;
                    tooltipElement.appendChild(lineElement);
                }
                this._renderedEntries.push({
                    targetElement: entry.element,
                    box: toDOMRect(entry.box),
                    color: entry.color,
                    tooltipElement,
                    highlightElement,
                });
            }
            for (const entry of this._renderedEntries) {
                if (!entry.box && !entry.targetElement) continue;
                entry.box = entry.box || entry.targetElement.getBoundingClientRect();
                if (!entry.tooltipElement) continue;
                const { anchorLeft, anchorTop } = this.tooltipPosition(entry.box, entry.tooltipElement);
                entry.tooltipTop = anchorTop;
                entry.tooltipLeft = anchorLeft;
            }
            for (const entry of this._renderedEntries) {
                if (entry.tooltipElement) {
                    entry.tooltipElement.style.top = entry.tooltipTop + 'px';
                    entry.tooltipElement.style.left = entry.tooltipLeft + 'px';
                }
                const box = entry.box;
                entry.highlightElement.style.backgroundColor = entry.color;
                entry.highlightElement.style.left = box.x + 'px';
                entry.highlightElement.style.top = box.y + 'px';
                entry.highlightElement.style.width = box.width + 'px';
                entry.highlightElement.style.height = box.height + 'px';
                entry.highlightElement.style.display = 'block';
            }
        }
        firstBox() {
            return this._renderedEntries[0]?.box;
        }
        firstTooltipBox() {
            const entry = this._renderedEntries[0];
            if (!entry || !entry.tooltipElement || entry.tooltipLeft === undefined || entry.tooltipTop === undefined) return;
            return {
                x: entry.tooltipLeft,
                y: entry.tooltipTop,
                left: entry.tooltipLeft,
                top: entry.tooltipTop,
                width: entry.tooltipElement.offsetWidth,
                height: entry.tooltipElement.offsetHeight,
                bottom: entry.tooltipTop + entry.tooltipElement.offsetHeight,
                right: entry.tooltipLeft + entry.tooltipElement.offsetWidth,
                toJSON: () => {},
            };
        }
        tooltipPosition(box, tooltipElement) {
            const tooltipWidth = tooltipElement.offsetWidth;
            const tooltipHeight = tooltipElement.offsetHeight;
            const totalWidth = this._glassPaneElement.offsetWidth;
            const totalHeight = this._glassPaneElement.offsetHeight;
            let anchorLeft = Math.max(5, box.left);
            if (anchorLeft + tooltipWidth > totalWidth - 5) anchorLeft = totalWidth - tooltipWidth - 5;
            let anchorTop = Math.max(0, box.bottom) + 5;
            if (anchorTop + tooltipHeight > totalHeight - 5) {
                if (Math.max(0, box.top) > tooltipHeight + 5) {
                    anchorTop = Math.max(0, box.top) - tooltipHeight - 5;
                } else {
                    anchorTop = totalHeight - 5 - tooltipHeight;
                }
            }
            return {
                anchorLeft,
                anchorTop,
            };
        }
        _highlightIsUpToDate(entries) {
            if (entries.length !== this._renderedEntries.length) return false;
            for (let i = 0; i < this._renderedEntries.length; ++i) {
                if (entries[i].element !== this._renderedEntries[i].targetElement) return false;
                if (entries[i].color !== this._renderedEntries[i].color) return false;
                const oldBox = this._renderedEntries[i].box;
                if (!oldBox) return false;
                const box = entries[i].box ? toDOMRect(entries[i].box) : entries[i].element.getBoundingClientRect();
                if (box.top !== oldBox.top || box.right !== oldBox.right || box.bottom !== oldBox.bottom || box.left !== oldBox.left) return false;
            }
            return true;
        }
        _createHighlightElement() {
            return this._injectedScript.document.createElement('x-pw-highlight');
        }
        appendChild(element) {
            this._glassPaneShadow.appendChild(element);
        }
        onGlassPaneClick(handler) {
            this._glassPaneElement.style.pointerEvents = 'auto';
            this._glassPaneElement.style.backgroundColor = 'rgba(0, 0, 0, 0.3)';
            this._glassPaneElement.addEventListener('click', handler);
        }
        offGlassPaneClick(handler) {
            this._glassPaneElement.style.pointerEvents = 'none';
            this._glassPaneElement.style.backgroundColor = 'transparent';
            this._glassPaneElement.removeEventListener('click', handler);
        }
    }
    function toDOMRect(box) {
        if (!box) return undefined;
        return new DOMRect(box.x, box.y, box.width, box.height);
    }
    const clipPaths = {
        tagName: 'svg',
        children: [
            {
                tagName: 'defs',
                children: [
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-gripper',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M5 3h2v2H5zm0 4h2v2H5zm0 4h2v2H5zm4-8h2v2H9zm0 4h2v2H9zm0 4h2v2H9z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-circle-large-filled',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M8 1a6.8 6.8 0 0 1 1.86.253 6.899 6.899 0 0 1 3.083 1.805 6.903 6.903 0 0 1 1.804 3.083C14.916 6.738 15 7.357 15 8s-.084 1.262-.253 1.86a6.9 6.9 0 0 1-.704 1.674 7.157 7.157 0 0 1-2.516 2.509 6.966 6.966 0 0 1-1.668.71A6.984 6.984 0 0 1 8 15a6.984 6.984 0 0 1-1.86-.246 7.098 7.098 0 0 1-1.674-.711 7.3 7.3 0 0 1-1.415-1.094 7.295 7.295 0 0 1-1.094-1.415 7.098 7.098 0 0 1-.71-1.675A6.985 6.985 0 0 1 1 8c0-.643.082-1.262.246-1.86a6.968 6.968 0 0 1 .711-1.667 7.156 7.156 0 0 1 2.509-2.516 6.895 6.895 0 0 1 1.675-.704A6.808 6.808 0 0 1 8 1z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-stop-circle',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M6 6h4v4H6z',
                                },
                            },
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M8.6 1c1.6.1 3.1.9 4.2 2 1.3 1.4 2 3.1 2 5.1 0 1.6-.6 3.1-1.6 4.4-1 1.2-2.4 2.1-4 2.4-1.6.3-3.2.1-4.6-.7-1.4-.8-2.5-2-3.1-3.5C.9 9.2.8 7.5 1.3 6c.5-1.6 1.4-2.9 2.8-3.8C5.4 1.3 7 .9 8.6 1zm.5 12.9c1.3-.3 2.5-1 3.4-2.1.8-1.1 1.3-2.4 1.2-3.8 0-1.6-.6-3.2-1.7-4.3-1-1-2.2-1.6-3.6-1.7-1.3-.1-2.7.2-3.8 1-1.1.8-1.9 1.9-2.3 3.3-.4 1.3-.4 2.7.2 4 .6 1.3 1.5 2.3 2.7 3 1.2.7 2.6.9 3.9.6z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-inspect',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M1 3l1-1h12l1 1v6h-1V3H2v8h5v1H2l-1-1V3zm14.707 9.707L9 6v9.414l2.707-2.707h4zM10 13V8.414l3.293 3.293h-2L10 13z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-whole-word',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M0 11H1V13H15V11H16V14H15H1H0V11Z',
                                },
                            },
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M6.84048 11H5.95963V10.1406H5.93814C5.555 10.7995 4.99104 11.1289 4.24625 11.1289C3.69839 11.1289 3.26871 10.9839 2.95718 10.6938C2.64924 10.4038 2.49527 10.0189 2.49527 9.53906C2.49527 8.51139 3.10041 7.91341 4.3107 7.74512L5.95963 7.51416C5.95963 6.57959 5.58186 6.1123 4.82632 6.1123C4.16389 6.1123 3.56591 6.33789 3.03238 6.78906V5.88672C3.57307 5.54297 4.19612 5.37109 4.90152 5.37109C6.19416 5.37109 6.84048 6.05501 6.84048 7.42285V11ZM5.95963 8.21777L4.63297 8.40039C4.22476 8.45768 3.91682 8.55973 3.70914 8.70654C3.50145 8.84977 3.39761 9.10579 3.39761 9.47461C3.39761 9.74316 3.4925 9.96338 3.68228 10.1353C3.87564 10.3035 4.13166 10.3877 4.45035 10.3877C4.8872 10.3877 5.24706 10.2355 5.52994 9.93115C5.8164 9.62321 5.95963 9.2347 5.95963 8.76562V8.21777Z',
                                },
                            },
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M9.3475 10.2051H9.32601V11H8.44515V2.85742H9.32601V6.4668H9.3475C9.78076 5.73633 10.4146 5.37109 11.2489 5.37109C11.9543 5.37109 12.5057 5.61816 12.9032 6.1123C13.3042 6.60286 13.5047 7.26172 13.5047 8.08887C13.5047 9.00911 13.2809 9.74674 12.8333 10.3018C12.3857 10.8532 11.7734 11.1289 10.9964 11.1289C10.2695 11.1289 9.71989 10.821 9.3475 10.2051ZM9.32601 7.98682V8.75488C9.32601 9.20964 9.47282 9.59635 9.76644 9.91504C10.0636 10.2301 10.4396 10.3877 10.8944 10.3877C11.4279 10.3877 11.8451 10.1836 12.1458 9.77539C12.4502 9.36719 12.6024 8.79964 12.6024 8.07275C12.6024 7.46045 12.4609 6.98063 12.1781 6.6333C11.8952 6.28597 11.512 6.1123 11.0286 6.1123C10.5166 6.1123 10.1048 6.29134 9.7933 6.64941C9.48177 7.00391 9.32601 7.44971 9.32601 7.98682Z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-eye',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M7.99993 6.00316C9.47266 6.00316 10.6666 7.19708 10.6666 8.66981C10.6666 10.1426 9.47266 11.3365 7.99993 11.3365C6.52715 11.3365 5.33324 10.1426 5.33324 8.66981C5.33324 7.19708 6.52715 6.00316 7.99993 6.00316ZM7.99993 7.00315C7.07946 7.00315 6.33324 7.74935 6.33324 8.66981C6.33324 9.59028 7.07946 10.3365 7.99993 10.3365C8.9204 10.3365 9.6666 9.59028 9.6666 8.66981C9.6666 7.74935 8.9204 7.00315 7.99993 7.00315ZM7.99993 3.66675C11.0756 3.66675 13.7307 5.76675 14.4673 8.70968C14.5344 8.97755 14.3716 9.24908 14.1037 9.31615C13.8358 9.38315 13.5643 9.22041 13.4973 8.95248C12.8713 6.45205 10.6141 4.66675 7.99993 4.66675C5.38454 4.66675 3.12664 6.45359 2.50182 8.95555C2.43491 9.22341 2.16348 9.38635 1.89557 9.31948C1.62766 9.25255 1.46471 8.98115 1.53162 8.71321C2.26701 5.76856 4.9229 3.66675 7.99993 3.66675Z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-symbol-constant',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M4 6h8v1H4V6zm8 3H4v1h8V9z',
                                },
                            },
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M1 4l1-1h12l1 1v8l-1 1H2l-1-1V4zm1 0v8h12V4H2z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-check',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M14.431 3.323l-8.47 10-.79-.036-3.35-4.77.818-.574 2.978 4.24 8.051-9.506.764.646z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-close',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M8 8.707l3.646 3.647.708-.707L8.707 8l3.647-3.646-.707-.708L8 7.293 4.354 3.646l-.707.708L7.293 8l-3.646 3.646.707.708L8 8.707z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-pass',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    d: 'M6.27 10.87h.71l4.56-4.56-.71-.71-4.2 4.21-1.92-1.92L4 8.6l2.27 2.27z',
                                },
                            },
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M8.6 1c1.6.1 3.1.9 4.2 2 1.3 1.4 2 3.1 2 5.1 0 1.6-.6 3.1-1.6 4.4-1 1.2-2.4 2.1-4 2.4-1.6.3-3.2.1-4.6-.7-1.4-.8-2.5-2-3.1-3.5C.9 9.2.8 7.5 1.3 6c.5-1.6 1.4-2.9 2.8-3.8C5.4 1.3 7 .9 8.6 1zm.5 12.9c1.3-.3 2.5-1 3.4-2.1.8-1.1 1.3-2.4 1.2-3.8 0-1.6-.6-3.2-1.7-4.3-1-1-2.2-1.6-3.6-1.7-1.3-.1-2.7.2-3.8 1-1.1.8-1.9 1.9-2.3 3.3-.4 1.3-.4 2.7.2 4 .6 1.3 1.5 2.3 2.7 3 1.2.7 2.6.9 3.9.6z',
                                },
                            },
                        ],
                    },
                    {
                        tagName: 'clipPath',
                        attrs: {
                            width: '16',
                            height: '16',
                            viewBox: '0 0 16 16',
                            fill: 'currentColor',
                            id: 'icon-gist',
                        },
                        children: [
                            {
                                tagName: 'path',
                                attrs: {
                                    'fill-rule': 'evenodd',
                                    'clip-rule': 'evenodd',
                                    d: 'M10.57 1.14l3.28 3.3.15.36v9.7l-.5.5h-11l-.5-.5v-13l.5-.5h7.72l.35.14zM10 5h3l-3-3v3zM3 2v12h10V6H9.5L9 5.5V2H3zm2.062 7.533l1.817-1.828L6.17 7 4 9.179v.707l2.171 2.174.707-.707-1.816-1.82zM8.8 7.714l.7-.709 2.189 2.175v.709L9.5 12.062l-.705-.709 1.831-1.82L8.8 7.714z',
                                },
                            },
                        ],
                    },
                ],
            },
        ],
    };

    const HighlightColors = {
        multiple: '#f6b26b7f',
        single: '#6fa8dc7f',
        assert: '#8acae480',
        action: '#dc6f6f7f',
    };
    class NoneTool {}
    class InspectTool {
        _recorder;
        _hoveredModel = null;
        _hoveredElement = null;
        _assertVisibility;
        constructor(recorder, assertVisibility) {
            this._recorder = recorder;
            this._assertVisibility = assertVisibility;
        }
        cursor() {
            return 'pointer';
        }
        uninstall() {
            this._hoveredModel = null;
            this._hoveredElement = null;
        }
        onClick(event) {
            consumeEvent(event);
            if (event.button !== 0) return;
            if (this._hoveredModel?.selector) this._commit(this._hoveredModel.selector, this._hoveredModel);
        }
        onPointerDown(event) {
            consumeEvent(event);
        }
        onPointerUp(event) {
            consumeEvent(event);
        }
        onMouseDown(event) {
            consumeEvent(event);
        }
        onMouseUp(event) {
            consumeEvent(event);
        }
        onMouseMove(event) {
            consumeEvent(event);
            let target = this._recorder.deepEventTarget(event);
            if (!target.isConnected) target = null;
            if (this._hoveredElement === target) return;
            this._hoveredElement = target;
            let model = null;
            if (this._hoveredElement) {
                const generated = this._recorder.injectedScript.generateSelector(this._hoveredElement, {
                    testIdAttributeName: this._recorder.state.testIdAttributeName,
                });
                model = {
                    selector: generated.selector,
                    elements: generated.elements,
                    tooltipText: this._recorder.injectedScript.utils.asLocator(this._recorder.state.language, generated.selector),
                    color: this._assertVisibility ? HighlightColors.assert : HighlightColors.single,
                };
            }
            if (this._hoveredModel?.selector === model?.selector) return;
            this._hoveredModel = model;
            this._recorder.updateHighlight(model, true);
        }
        onMouseEnter(event) {
            consumeEvent(event);
        }
        onMouseLeave(event) {
            consumeEvent(event);
            const window = this._recorder.injectedScript.window;
            if (window.top !== window && this._recorder.deepEventTarget(event).nodeType === Node.DOCUMENT_NODE) this._reset(true);
        }
        onKeyDown(event) {
            consumeEvent(event);
            if (event.key === 'Escape') {
                if (this._assertVisibility) this._recorder.setMode('recording');
            }
        }
        onKeyUp(event) {
            consumeEvent(event);
        }
        onScroll() {
            this._reset(false);
        }
        _commit(selector, model) {
            if (this._assertVisibility) {
                void this._recorder.recordAction({
                    name: 'assertVisible',
                    selector,
                });
                this._recorder.setMode('recording');
                this._recorder.overlay?.flashToolSucceeded('assertingVisibility');
            } else {
                this._recorder.elementPicked(selector, model);
            }
        }
        _reset(userGesture) {
            this._hoveredElement = null;
            this._hoveredModel = null;
            this._recorder.updateHighlight(null, userGesture);
        }
    }
    class RecordActionTool {
        _recorder;
        _performingActions;
        _hoveredModel = null;
        _hoveredElement = null;
        _activeModel = null;
        _observer = null;
        _dialog;
        constructor(recorder) {
            this._recorder = recorder;
            this._performingActions = new Set();
            this._dialog = new Dialog(recorder);
        }
        cursor() {
            return 'pointer';
        }
        _installObserverIfNeeded() {
            if (this._observer) return;
            if (!this._recorder.injectedScript.document?.body) return;
            this._observer = new MutationObserver((mutations) => {
                if (!this._hoveredElement) return;
                for (const mutation of mutations) {
                    for (const node of mutation.removedNodes) {
                        if (node === this._hoveredElement || node.contains(this._hoveredElement)) this._resetHoveredModel();
                    }
                }
            });
            this._observer.observe(this._recorder.injectedScript.document.body, {
                childList: true,
                subtree: true,
            });
        }
        uninstall() {
            this._observer?.disconnect();
            this._observer = null;
            this._hoveredModel = null;
            this._hoveredElement = null;
            this._activeModel = null;
            this._dialog.close();
        }
        onClick(event) {
            if (this._dialog.isShowing()) {
                if (event.button === 2 && event.type === 'auxclick') {
                    consumeEvent(event);
                }
                return;
            }
            if (isRangeInput(this._hoveredElement)) return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            if (event.button === 2 && event.type === 'auxclick') {
                if (!this._performingActions.size) this._showActionListDialog(event);
                return;
            }
            if (event.detail === 0) return;
            const target = this._recorder.deepEventTarget(event);
            const checkbox = asCheckbox(target);
            if (checkbox && event.detail === 1) {
                this._recordAction(
                    {
                        name: checkbox.checked ? 'check' : 'uncheck',
                        selector: this._hoveredModel?.selector ?? this._selectorForElement(target),
                    },
                    {
                        autoExpect: true,
                    },
                );
                return;
            }
            this._recordAction(
                {
                    name: 'click',
                    selector: this._hoveredModel?.selector ?? this._selectorForElement(target),
                    position: positionForEvent(event),
                    button: buttonForEvent(event),
                    modifiers: modifiersForEvent(event),
                    clickCount: event.detail,
                },
                {
                    autoExpect: true,
                },
            );
        }
        onContextMenu(event) {
            if (this._dialog.isShowing()) {
                consumeEvent(event);
                return;
            }
            if (this._shouldIgnoreMouseEvent(event)) return;
            if (this._performingActions.size) {
                const target = this._recorder.deepEventTarget(event);
                this._recordAction(
                    {
                        name: 'click',
                        selector: this._hoveredModel?.selector ?? this._selectorForElement(target),
                        position: positionForEvent(event),
                        button: 'right',
                        modifiers: modifiersForEvent(event),
                        clickCount: 1,
                    },
                    {
                        autoExpect: true,
                    },
                );
                return;
            }
            this._showActionListDialog(event);
        }
        onPointerDown(event) {
            if (this._dialog.isShowing()) return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            this._consumeRightButtonEvent(event);
        }
        onPointerUp(event) {
            if (this._dialog.isShowing()) return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            this._consumeRightButtonEvent(event);
        }
        onMouseDown(event) {
            if (this._dialog.isShowing()) return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            this._consumeRightButtonEvent(event);
            this._activeModel = this._hoveredModel;
        }
        onMouseUp(event) {
            if (this._dialog.isShowing()) return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            this._consumeRightButtonEvent(event);
        }
        onMouseMove(event) {
            if (this._dialog.isShowing()) return;
            const target = this._recorder.deepEventTarget(event);
            if (this._hoveredElement === target) return;
            this._hoveredElement = target;
            this._updateModelForHoveredElement();
        }
        onMouseLeave(event) {
            if (this._dialog.isShowing()) return;
            const window = this._recorder.injectedScript.window;
            if (window.top !== window && this._recorder.deepEventTarget(event).nodeType === Node.DOCUMENT_NODE) {
                this._hoveredElement = null;
                this._updateModelForHoveredElement();
            }
        }
        onFocus() {
            if (this._dialog.isShowing()) return;
            this._onFocus(true);
        }
        onInput(event) {
            if (this._dialog.isShowing()) return;
            const target = this._recorder.deepEventTarget(event);
            if (target.nodeName === 'INPUT' && target.type.toLowerCase() === 'file') {
                const selector = target === this._hoveredElement && this._hoveredModel ? this._hoveredModel.selector : this._selectorForElement(target);
                this._recordAction({
                    name: 'setInputFiles',
                    selector,
                    files: [...(target.files || [])].map((file) => file.name),
                });
                return;
            }
            if (isRangeInput(target)) {
                this._recordAction({
                    name: 'fill',
                    selector: this._hoveredModel?.selector ?? this._selectorForElement(target),
                    text: target.value,
                });
                return;
            }
            if (['INPUT', 'TEXTAREA'].includes(target.nodeName) || target.isContentEditable) {
                if (target.nodeName === 'INPUT' && ['checkbox', 'radio'].includes(target.type.toLowerCase())) {
                    return;
                }
                const selector = target.isContentEditable
                    ? this._selectorForElement(target, {
                          noText: true,
                      })
                    : this._activeSelectorForEvent(event);
                this._recordAction({
                    name: 'fill',
                    selector,
                    text: target.isContentEditable ? target.innerText : target.value,
                });
            }
            if (target.nodeName === 'SELECT') {
                const selectElement = target;
                this._recordAction({
                    name: 'select',
                    selector: this._activeSelectorForEvent(event),
                    options: [...selectElement.selectedOptions].map((option) => option.value),
                });
            }
        }
        onKeyDown(event) {
            if (this._dialog.isShowing()) return;
            if (!this._shouldGenerateKeyPressFor(event)) return;
            if (event.key === ' ') {
                const checkbox = asCheckbox(this._recorder.deepEventTarget(event));
                if (checkbox && event.detail === 0) {
                    this._recordAction(
                        {
                            name: checkbox.checked ? 'uncheck' : 'check',
                            selector: this._activeSelectorForEvent(event),
                        },
                        {
                            autoExpect: true,
                        },
                    );
                    return;
                }
            }
            this._recordAction(
                {
                    name: 'press',
                    selector: this._activeSelectorForEvent(event),
                    key: event.key,
                    modifiers: modifiersForEvent(event),
                },
                {
                    autoExpect: true,
                },
            );
        }
        onScroll() {
            if (this._dialog.isShowing()) return;
            this._resetHoveredModel();
        }
        _showActionListDialog(event) {
            consumeEvent(event);
            const model = this._hoveredModel ?? this._modelForElement(this._recorder.deepEventTarget(event));
            if (!model) return;
            const actionPosition = positionForEvent(event);
            const actions = [
                {
                    title: 'Click',
                    cb: () =>
                        this._performAction({
                            name: 'click',
                            selector: model.selector,
                            position: actionPosition,
                            button: 'left',
                            modifiers: 0,
                            clickCount: 1,
                        }),
                },
                {
                    title: 'Right click',
                    cb: () =>
                        this._performAction({
                            name: 'click',
                            selector: model.selector,
                            position: actionPosition,
                            button: 'right',
                            modifiers: 0,
                            clickCount: 1,
                        }),
                },
                {
                    title: 'Double click',
                    cb: () =>
                        this._performAction({
                            name: 'click',
                            selector: model.selector,
                            position: actionPosition,
                            button: 'left',
                            modifiers: 0,
                            clickCount: 2,
                        }),
                },
                {
                    title: 'Hover',
                    cb: () =>
                        this._recordAction({
                            name: 'hover',
                            selector: model.selector,
                            position: actionPosition,
                        }),
                },
                {
                    title: 'Pick locator',
                    cb: () => this._recorder.elementPicked(model.selector, model),
                },
            ];
            const listElement = this._recorder.document.createElement('x-pw-action-list');
            listElement.setAttribute('role', 'list');
            listElement.setAttribute('aria-label', 'Choose action');
            for (const action of actions) {
                const actionElement = this._recorder.document.createElement('x-pw-action-item');
                actionElement.setAttribute('role', 'listitem');
                actionElement.textContent = action.title;
                actionElement.setAttribute('aria-label', action.title);
                actionElement.addEventListener('click', () => {
                    this._dialog.close();
                    action.cb();
                });
                listElement.appendChild(actionElement);
            }
            const dialogElement = this._dialog.show({
                label: 'Choose action',
                body: listElement,
                autosize: true,
            });
            const anchorBox = this._recorder.highlight.firstTooltipBox() || model.elements[0].getBoundingClientRect();
            const dialogPosition = this._recorder.highlight.tooltipPosition(anchorBox, dialogElement);
            this._dialog.moveTo(dialogPosition.anchorTop, dialogPosition.anchorLeft);
        }
        _resetHoveredModel() {
            this._hoveredModel = null;
            this._hoveredElement = null;
            this._updateHighlight(false);
        }
        _onFocus(userGesture) {
            const activeElement = deepActiveElement(this._recorder.document);
            if (userGesture && activeElement === this._recorder.document.body) return;
            const result = activeElement
                ? this._recorder.injectedScript.generateSelector(activeElement, {
                      testIdAttributeName: this._recorder.state.testIdAttributeName,
                  })
                : null;
            this._activeModel =
                result && result.selector
                    ? {
                          ...result,
                          color: HighlightColors.action,
                      }
                    : null;
            if (userGesture) {
                this._hoveredElement = activeElement;
                this._updateModelForHoveredElement();
            }
        }
        _shouldIgnoreMouseEvent(event) {
            return shouldIgnoreMouseEvent(this._recorder.deepEventTarget(event));
        }
        _consumeRightButtonEvent(event) {
            if (event.button === 2 && !this._performingActions.size) consumeEvent(event);
        }
        _selectorForElement(element, options) {
            return this._recorder.injectedScript.generateSelector(element, {
                ...options,
                testIdAttributeName: this._recorder.state.testIdAttributeName,
            }).selector;
        }
        _modelForElement(element) {
            const { selector, elements } = this._recorder.injectedScript.generateSelector(element, {
                testIdAttributeName: this._recorder.state.testIdAttributeName,
            });
            return selector
                ? {
                      selector,
                      elements,
                      color: HighlightColors.action,
                  }
                : null;
        }
        _activeSelectorForEvent(event) {
            const target = this._recorder.deepEventTarget(event);
            if (this._activeModel && this._activeModel.elements[0] === target) return this._activeModel.selector;
            return this._selectorForElement(target);
        }
        _recordAction(action, options) {
            void this._recorder.recordAction(action, options);
        }
        _performAction(action) {
            this._recorder.updateHighlight(null, false);
            this._performingActions.add(action);
            void this._recorder.performAction(action).finally(() => {
                this._performingActions.delete(action);
                this._onFocus(false);
            });
        }
        _shouldGenerateKeyPressFor(event) {
            if (typeof event.key !== 'string') return false;
            if (event.key === 'Enter' && (this._recorder.deepEventTarget(event).nodeName === 'TEXTAREA' || this._recorder.deepEventTarget(event).isContentEditable)) return false;
            if (['Backspace', 'Delete', 'AltGraph'].includes(event.key)) return false;
            if (event.key === '@' && event.code === 'KeyL') return false;
            if (navigator.platform.includes('Mac')) {
                if (event.key === 'v' && event.metaKey) return false;
            } else {
                if (event.key === 'v' && event.ctrlKey) return false;
                if (event.key === 'Insert' && event.shiftKey) return false;
            }
            if (['Shift', 'Control', 'Meta', 'Alt', 'Process'].includes(event.key)) return false;
            const hasModifier = event.ctrlKey || event.altKey || event.metaKey;
            if (event.key.length === 1 && !hasModifier) return !!asCheckbox(this._recorder.deepEventTarget(event));
            return true;
        }
        _updateModelForHoveredElement() {
            this._installObserverIfNeeded();
            if (this._performingActions.size) return;
            if (!this._hoveredElement || !this._hoveredElement.isConnected) {
                this._hoveredModel = null;
                this._hoveredElement = null;
                this._updateHighlight(true);
                return;
            }
            const { selector, elements } = this._recorder.injectedScript.generateSelector(this._hoveredElement, {
                testIdAttributeName: this._recorder.state.testIdAttributeName,
            });
            if (this._hoveredModel && this._hoveredModel.selector === selector) return;
            this._hoveredModel = selector
                ? {
                      selector,
                      elements,
                      color: HighlightColors.action,
                  }
                : null;
            this._updateHighlight(true);
        }
        _updateHighlight(userGesture) {
            this._recorder.updateHighlight(this._hoveredModel, userGesture);
        }
    }
    class JsonRecordActionTool {
        _recorder;
        constructor(recorder) {
            this._recorder = recorder;
        }
        install() {
            this._recorder.highlight.uninstall();
        }
        uninstall() {
            this._recorder.highlight.install();
        }
        onClick(event) {
            const element = this._recorder.deepEventTarget(event);
            if (isRangeInput(element)) return;
            if (event.button === 2 && event.type === 'auxclick') return;
            if (this._shouldIgnoreMouseEvent(event)) return;
            const checkbox = asCheckbox(element);
            const { ariaSnapshot, selector, ref } = this._ariaSnapshot(element);
            if (checkbox && event.detail === 1) {
                void this._recorder.recordAction({
                    name: checkbox.checked ? 'check' : 'uncheck',
                    selector,
                    ref,
                    ariaSnapshot,
                });
                return;
            }
            void this._recorder.recordAction({
                name: 'click',
                selector,
                ref,
                ariaSnapshot,
                position: positionForEvent(event),
                button: buttonForEvent(event),
                modifiers: modifiersForEvent(event),
                clickCount: event.detail,
            });
        }
        onContextMenu(event) {
            const element = this._recorder.deepEventTarget(event);
            const { ariaSnapshot, selector, ref } = this._ariaSnapshot(element);
            void this._recorder.recordAction({
                name: 'click',
                selector,
                ref,
                ariaSnapshot,
                position: positionForEvent(event),
                button: 'right',
                modifiers: modifiersForEvent(event),
                clickCount: 1,
            });
        }
        onInput(event) {
            const element = this._recorder.deepEventTarget(event);
            const { ariaSnapshot, selector, ref } = this._ariaSnapshot(element);
            if (isRangeInput(element)) {
                void this._recorder.recordAction({
                    name: 'fill',
                    selector,
                    ref,
                    ariaSnapshot,
                    text: element.value,
                });
                return;
            }
            if (['INPUT', 'TEXTAREA'].includes(element.nodeName) || element.isContentEditable) {
                if (element.nodeName === 'INPUT' && ['checkbox', 'radio'].includes(element.type.toLowerCase())) {
                    return;
                }
                void this._recorder.recordAction({
                    name: 'fill',
                    ref,
                    selector,
                    ariaSnapshot,
                    text: element.isContentEditable ? element.innerText : element.value,
                });
                return;
            }
            if (element.nodeName === 'SELECT') {
                const selectElement = element;
                void this._recorder.recordAction({
                    name: 'select',
                    selector,
                    ref,
                    ariaSnapshot,
                    options: [...selectElement.selectedOptions].map((option) => option.value),
                });
                return;
            }
        }
        onKeyDown(event) {
            if (!this._shouldGenerateKeyPressFor(event)) return;
            const element = this._recorder.deepEventTarget(event);
            const { ariaSnapshot, selector, ref } = this._ariaSnapshot(element);
            if (event.key === ' ') {
                const checkbox = asCheckbox(element);
                if (checkbox && event.detail === 0) {
                    void this._recorder.recordAction({
                        name: checkbox.checked ? 'uncheck' : 'check',
                        selector,
                        ref,
                        ariaSnapshot,
                    });
                    return;
                }
            }
            void this._recorder.recordAction({
                name: 'press',
                selector,
                ref,
                ariaSnapshot,
                key: event.key,
                modifiers: modifiersForEvent(event),
            });
        }
        _shouldIgnoreMouseEvent(event) {
            return shouldIgnoreMouseEvent(this._recorder.deepEventTarget(event));
        }
        _shouldGenerateKeyPressFor(event) {
            if (typeof event.key !== 'string') return false;
            if (event.key === 'Enter' && (this._recorder.deepEventTarget(event).nodeName === 'TEXTAREA' || this._recorder.deepEventTarget(event).isContentEditable)) return false;
            if (['Backspace', 'Delete', 'AltGraph'].includes(event.key)) return false;
            if (event.key === '@' && event.code === 'KeyL') return false;
            if (navigator.platform.includes('Mac')) {
                if (event.key === 'v' && event.metaKey) return false;
            } else {
                if (event.key === 'v' && event.ctrlKey) return false;
                if (event.key === 'Insert' && event.shiftKey) return false;
            }
            if (['Shift', 'Control', 'Meta', 'Alt', 'Process'].includes(event.key)) return false;
            const hasModifier = event.ctrlKey || event.altKey || event.metaKey;
            if (event.key.length === 1 && !hasModifier) return !this._isEditable(this._recorder.deepEventTarget(event));
            return true;
        }
        _isEditable(element) {
            if (element.nodeName === 'TEXTAREA' || element.nodeName === 'INPUT') return true;
            if (element.isContentEditable) return true;
            return false;
        }
        _ariaSnapshot(element) {
            const { ariaSnapshot, refs } = this._recorder.injectedScript.ariaSnapshotForRecorder();
            const ref = element ? refs.get(element) : undefined;
            const elementInfo = element
                ? this._recorder.injectedScript.generateSelector(element, {
                      testIdAttributeName: this._recorder.state.testIdAttributeName,
                  })
                : undefined;
            return {
                ariaSnapshot,
                selector: elementInfo?.selector,
                ref,
            };
        }
    }
    class TextAssertionTool {
        _recorder;
        _hoverHighlight = null;
        _action = null;
        _dialog;
        _textCache;
        _kind;
        constructor(recorder, kind) {
            this._recorder = recorder;
            this._textCache = new Map();
            this._kind = kind;
            this._dialog = new Dialog(recorder);
        }
        cursor() {
            return 'pointer';
        }
        uninstall() {
            this._dialog.close();
            this._hoverHighlight = null;
        }
        onClick(event) {
            consumeEvent(event);
            if (this._kind === 'value') {
                this._commitAssertValue();
            } else {
                if (!this._dialog.isShowing()) this._showDialog();
            }
        }
        onMouseDown(event) {
            const target = this._recorder.deepEventTarget(event);
            if (this._elementHasValue(target)) event.preventDefault();
        }
        onPointerUp() {
            const target = this._hoverHighlight?.elements[0];
            if (this._kind === 'value' && target && (target.nodeName === 'INPUT' || target.nodeName === 'SELECT') && target.disabled) {
                this._commitAssertValue();
            }
        }
        onMouseMove(event) {
            if (this._dialog.isShowing()) return;
            const target = this._recorder.deepEventTarget(event);
            if (this._hoverHighlight?.elements[0] === target) return;
            if (this._kind === 'text' || this._kind === 'snapshot') {
                this._hoverHighlight = this._recorder.injectedScript.utils.elementText(this._textCache, target).full
                    ? {
                          elements: [target],
                          selector: '',
                          color: HighlightColors.assert,
                      }
                    : null;
            } else if (this._elementHasValue(target)) {
                const generated = this._recorder.injectedScript.generateSelector(target, {
                    testIdAttributeName: this._recorder.state.testIdAttributeName,
                });
                this._hoverHighlight = {
                    selector: generated.selector,
                    elements: generated.elements,
                    color: HighlightColors.assert,
                };
            } else {
                this._hoverHighlight = null;
            }
            this._recorder.updateHighlight(this._hoverHighlight, true);
        }
        onKeyDown(event) {
            if (event.key === 'Escape') this._recorder.setMode('recording');
            consumeEvent(event);
        }
        onScroll() {
            this._recorder.updateHighlight(this._hoverHighlight, false);
        }
        _elementHasValue(element) {
            return (
                element.nodeName === 'TEXTAREA' || element.nodeName === 'SELECT' || (element.nodeName === 'INPUT' && !['button', 'image', 'reset', 'submit'].includes(element.type))
            );
        }
        _generateAction() {
            this._textCache.clear();
            const target = this._hoverHighlight?.elements[0];
            if (!target) return null;
            if (this._kind === 'value') {
                if (!this._elementHasValue(target)) return null;
                const { selector } = this._recorder.injectedScript.generateSelector(target, {
                    testIdAttributeName: this._recorder.state.testIdAttributeName,
                });
                if (target.nodeName === 'INPUT' && ['checkbox', 'radio'].includes(target.type.toLowerCase())) {
                    return {
                        name: 'assertChecked',
                        selector,
                        checked: !target.checked,
                    };
                } else {
                    return {
                        name: 'assertValue',
                        selector,
                        value: target.value,
                    };
                }
            } else if (this._kind === 'snapshot') {
                const generated = this._recorder.injectedScript.generateSelector(target, {
                    testIdAttributeName: this._recorder.state.testIdAttributeName,
                    forTextExpect: true,
                });
                this._hoverHighlight = {
                    selector: generated.selector,
                    elements: generated.elements,
                    color: HighlightColors.assert,
                };
                this._recorder.updateHighlight(this._hoverHighlight, true);
                return {
                    name: 'assertSnapshot',
                    selector: this._hoverHighlight.selector,
                    ariaSnapshot: this._recorder.injectedScript.ariaSnapshot(target, {
                        mode: 'codegen',
                    }),
                };
            } else {
                const generated = this._recorder.injectedScript.generateSelector(target, {
                    testIdAttributeName: this._recorder.state.testIdAttributeName,
                    forTextExpect: true,
                });
                this._hoverHighlight = {
                    selector: generated.selector,
                    elements: generated.elements,
                    color: HighlightColors.assert,
                };
                this._recorder.updateHighlight(this._hoverHighlight, true);
                return {
                    name: 'assertText',
                    selector: this._hoverHighlight.selector,
                    text: this._recorder.injectedScript.utils.elementText(this._textCache, target).normalized,
                    substring: true,
                };
            }
        }
        _renderValue(action) {
            if (action?.name === 'assertText') return this._recorder.injectedScript.utils.normalizeWhiteSpace(action.text);
            if (action?.name === 'assertChecked') return String(action.checked);
            if (action?.name === 'assertValue') return action.value;
            if (action?.name === 'assertSnapshot') return action.ariaSnapshot;
            return '';
        }
        _commit() {
            if (!this._action || !this._dialog.isShowing()) return;
            this._dialog.close();
            void this._recorder.recordAction(this._action);
            this._recorder.setMode('recording');
        }
        _showDialog() {
            if (!this._hoverHighlight?.elements[0]) return;
            this._action = this._generateAction();
            if (this._action?.name === 'assertText') {
                this._showTextDialog(this._action);
            } else if (this._action?.name === 'assertSnapshot') {
                void this._recorder.recordAction(this._action);
                this._recorder.setMode('recording');
                this._recorder.overlay?.flashToolSucceeded('assertingSnapshot');
            }
        }
        _showTextDialog(action) {
            const textElement = this._recorder.document.createElement('textarea');
            textElement.setAttribute('spellcheck', 'false');
            textElement.value = this._renderValue(action);
            textElement.classList.add('text-editor');
            const updateAndValidate = () => {
                const newValue = this._recorder.injectedScript.utils.normalizeWhiteSpace(textElement.value);
                const target = this._hoverHighlight?.elements[0];
                if (!target) return;
                action.text = newValue;
                const targetText = this._recorder.injectedScript.utils.elementText(this._textCache, target).normalized;
                const matches = newValue && targetText.includes(newValue);
                textElement.classList.toggle('does-not-match', !matches);
            };
            textElement.addEventListener('input', updateAndValidate);
            const label = 'Assert that element contains text';
            const dialogElement = this._dialog.show({
                label,
                body: textElement,
                onCommit: () => this._commit(),
            });
            const position = this._recorder.highlight.tooltipPosition(this._recorder.highlight.firstBox(), dialogElement);
            this._dialog.moveTo(position.anchorTop, position.anchorLeft);
            textElement.focus();
        }
        _commitAssertValue() {
            if (this._kind !== 'value') return;
            const action = this._generateAction();
            if (!action) return;
            void this._recorder.recordAction(action);
            this._recorder.setMode('recording');
            this._recorder.overlay?.flashToolSucceeded('assertingValue');
        }
    }
    class Overlay {
        _recorder;
        _listeners = [];
        _overlayElement;
        _dragHandle;
        _recordToggle;
        _pickLocatorToggle;
        _assertVisibilityToggle;
        _assertTextToggle;
        _assertValuesToggle;
        _assertSnapshotToggle;
        _offsetX = 0;
        _dragState;
        _measure = {
            width: 0,
            height: 0,
        };
        constructor(recorder) {
            this._recorder = recorder;
            const document = this._recorder.document;
            this._overlayElement = document.createElement('x-pw-overlay');
            const toolsListElement = document.createElement('x-pw-tools-list');
            this._overlayElement.appendChild(toolsListElement);
            this._dragHandle = document.createElement('x-pw-tool-gripper');
            this._dragHandle.appendChild(document.createElement('x-div'));
            toolsListElement.appendChild(this._dragHandle);
            this._recordToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._recordToggle.title = 'Record';
            this._recordToggle.classList.add('record');
            this._recordToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._recordToggle);
            this._pickLocatorToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._pickLocatorToggle.title = 'Pick locator';
            this._pickLocatorToggle.classList.add('pick-locator');
            this._pickLocatorToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._pickLocatorToggle);
            this._assertVisibilityToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._assertVisibilityToggle.title = 'Assert visibility';
            this._assertVisibilityToggle.classList.add('visibility');
            this._assertVisibilityToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._assertVisibilityToggle);
            this._assertTextToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._assertTextToggle.title = 'Assert text';
            this._assertTextToggle.classList.add('text');
            this._assertTextToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._assertTextToggle);
            this._assertValuesToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._assertValuesToggle.title = 'Assert value';
            this._assertValuesToggle.classList.add('value');
            this._assertValuesToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._assertValuesToggle);
            this._assertSnapshotToggle = this._recorder.document.createElement('x-pw-tool-item');
            this._assertSnapshotToggle.title = 'Assert snapshot';
            this._assertSnapshotToggle.classList.add('snapshot');
            this._assertSnapshotToggle.appendChild(this._recorder.document.createElement('x-div'));
            toolsListElement.appendChild(this._assertSnapshotToggle);
            this._updateVisualPosition();
            this._refreshListeners();
        }
        _refreshListeners() {
            removeEventListeners(this._listeners);
            this._listeners = [
                addEventListener(this._dragHandle, 'mousedown', (event) => {
                    this._dragState = {
                        offsetX: this._offsetX,
                        dragStart: {
                            x: event.clientX,
                            y: 0,
                        },
                    };
                }),
                addEventListener(this._recordToggle, 'click', () => {
                    if (this._recordToggle.classList.contains('disabled')) return;
                    this._recorder.setMode(
                        this._recorder.state.mode === 'none' || this._recorder.state.mode === 'standby' || this._recorder.state.mode === 'inspecting' ? 'recording' : 'standby',
                    );
                }),
                addEventListener(this._pickLocatorToggle, 'click', () => {
                    if (this._pickLocatorToggle.classList.contains('disabled')) return;
                    const newMode = {
                        inspecting: 'standby',
                        none: 'inspecting',
                        standby: 'inspecting',
                        recording: 'recording-inspecting',
                        'recording-inspecting': 'recording',
                        assertingText: 'recording-inspecting',
                        assertingVisibility: 'recording-inspecting',
                        assertingValue: 'recording-inspecting',
                        assertingSnapshot: 'recording-inspecting',
                    };
                    this._recorder.setMode(newMode[this._recorder.state.mode]);
                }),
                addEventListener(this._assertVisibilityToggle, 'click', () => {
                    if (!this._assertVisibilityToggle.classList.contains('disabled'))
                        this._recorder.setMode(this._recorder.state.mode === 'assertingVisibility' ? 'recording' : 'assertingVisibility');
                }),
                addEventListener(this._assertTextToggle, 'click', () => {
                    if (!this._assertTextToggle.classList.contains('disabled'))
                        this._recorder.setMode(this._recorder.state.mode === 'assertingText' ? 'recording' : 'assertingText');
                }),
                addEventListener(this._assertValuesToggle, 'click', () => {
                    if (!this._assertValuesToggle.classList.contains('disabled'))
                        this._recorder.setMode(this._recorder.state.mode === 'assertingValue' ? 'recording' : 'assertingValue');
                }),
                addEventListener(this._assertSnapshotToggle, 'click', () => {
                    if (!this._assertSnapshotToggle.classList.contains('disabled'))
                        this._recorder.setMode(this._recorder.state.mode === 'assertingSnapshot' ? 'recording' : 'assertingSnapshot');
                }),
            ];
        }
        install() {
            this._recorder.highlight.appendChild(this._overlayElement);
            this._refreshListeners();
            this._updateVisualPosition();
        }
        contains(element) {
            return this._recorder.injectedScript.utils.isInsideScope(this._overlayElement, element);
        }
        setUIState(state) {
            const isRecording =
                state.mode === 'recording' ||
                state.mode === 'assertingText' ||
                state.mode === 'assertingVisibility' ||
                state.mode === 'assertingValue' ||
                state.mode === 'assertingSnapshot' ||
                state.mode === 'recording-inspecting';
            this._recordToggle.classList.toggle('toggled', isRecording);
            this._recordToggle.title = isRecording ? 'Stop Recording' : 'Start Recording';
            this._pickLocatorToggle.classList.toggle('toggled', state.mode === 'inspecting' || state.mode === 'recording-inspecting');
            this._assertVisibilityToggle.classList.toggle('toggled', state.mode === 'assertingVisibility');
            this._assertVisibilityToggle.classList.toggle('disabled', state.mode === 'none' || state.mode === 'standby' || state.mode === 'inspecting');
            this._assertTextToggle.classList.toggle('toggled', state.mode === 'assertingText');
            this._assertTextToggle.classList.toggle('disabled', state.mode === 'none' || state.mode === 'standby' || state.mode === 'inspecting');
            this._assertValuesToggle.classList.toggle('toggled', state.mode === 'assertingValue');
            this._assertValuesToggle.classList.toggle('disabled', state.mode === 'none' || state.mode === 'standby' || state.mode === 'inspecting');
            this._assertSnapshotToggle.classList.toggle('toggled', state.mode === 'assertingSnapshot');
            this._assertSnapshotToggle.classList.toggle('disabled', state.mode === 'none' || state.mode === 'standby' || state.mode === 'inspecting');
            if (this._offsetX !== state.overlay.offsetX) {
                this._offsetX = state.overlay.offsetX;
                this._updateVisualPosition();
            }
            if (state.mode === 'none') this._hideOverlay();
            else this._showOverlay();
        }
        flashToolSucceeded(tool) {
            let element;
            if (tool === 'assertingVisibility') element = this._assertVisibilityToggle;
            else if (tool === 'assertingSnapshot') element = this._assertSnapshotToggle;
            else element = this._assertValuesToggle;
            element.classList.add('succeeded');
            this._recorder.injectedScript.utils.builtins.setTimeout(() => element.classList.remove('succeeded'), 2000);
        }
        _hideOverlay() {
            this._overlayElement.setAttribute('hidden', 'true');
        }
        _showOverlay() {
            if (!this._overlayElement.hasAttribute('hidden')) return;
            this._overlayElement.removeAttribute('hidden');
            this._updateVisualPosition();
        }
        // The state comes here before the document has an element, so the toolbar had no size then.
        place() {
            if (this._measure.width === 0) this._updateVisualPosition();
        }
        _updateVisualPosition() {
            this._measure = this._overlayElement.getBoundingClientRect();
            this._overlayElement.style.left = (this._recorder.injectedScript.window.innerWidth - this._measure.width) / 2 + this._offsetX + 'px';
        }
        onMouseMove(event) {
            if (!event.buttons) {
                this._dragState = undefined;
                return false;
            }
            if (this._dragState) {
                this._offsetX = this._dragState.offsetX + event.clientX - this._dragState.dragStart.x;
                const halfGapSize = (this._recorder.injectedScript.window.innerWidth - this._measure.width) / 2 - 10;
                this._offsetX = Math.max(-halfGapSize, Math.min(halfGapSize, this._offsetX));
                this._updateVisualPosition();
                this._recorder.setOverlayState({
                    offsetX: this._offsetX,
                });
                consumeEvent(event);
                return true;
            }
            return false;
        }
        onMouseUp(event) {
            if (this._dragState) {
                consumeEvent(event);
                return true;
            }
            return false;
        }
        onClick(event) {
            if (this._dragState) {
                this._dragState = undefined;
                consumeEvent(event);
                return true;
            }
            return false;
        }
        onDblClick() {
            return false;
        }
    }
    class Recorder {
        injectedScript;
        _listeners = [];
        _currentTool;
        _tools;
        _lastActionAutoexpectSnapshot;
        highlight;
        overlay;
        _stylesheet;
        state = {
            mode: 'none',
            testIdAttributeName: 'data-testid',
            language: 'javascript',
            overlay: {
                offsetX: 0,
            },
        };
        document;
        _delegate = {};
        constructor(injectedScript, options) {
            this.document = injectedScript.document;
            this.injectedScript = injectedScript;
            this.highlight = injectedScript.createHighlight();
            this._tools = {
                none: new NoneTool(),
                standby: new NoneTool(),
                inspecting: new InspectTool(this, false),
                recording: options?.recorderMode === 'api' ? new JsonRecordActionTool(this) : new RecordActionTool(this),
                'recording-inspecting': new InspectTool(this, false),
                assertingText: new TextAssertionTool(this, 'text'),
                assertingVisibility: new InspectTool(this, true),
                assertingValue: new TextAssertionTool(this, 'value'),
                assertingSnapshot: new TextAssertionTool(this, 'snapshot'),
            };
            this._currentTool = this._tools.none;
            this._currentTool.install?.();
            if (injectedScript.window.top === injectedScript.window && !options?.hideToolbar) {
                this.overlay = new Overlay(this);
                this.overlay.setUIState(this.state);
            }
            this._stylesheet = new injectedScript.window.CSSStyleSheet();
            this._stylesheet.replaceSync(`
      body[data-pw-cursor=pointer] *, body[data-pw-cursor=pointer] *::after { cursor: pointer !important; }
      body[data-pw-cursor=text] *, body[data-pw-cursor=text] *::after { cursor: text !important; }
    `);
            this.installListeners();
        }
        installListeners() {
            removeEventListeners(this._listeners);
            this._listeners = [
                addEventListener(this.document, 'click', (event) => this._onClick(event), true),
                addEventListener(this.document, 'auxclick', (event) => this._onClick(event), true),
                addEventListener(this.document, 'dblclick', (event) => this._onDblClick(event), true),
                addEventListener(this.document, 'contextmenu', (event) => this._onContextMenu(event), true),
                addEventListener(this.document, 'dragstart', (event) => this._onDragStart(event), true),
                addEventListener(this.document, 'input', (event) => this._onInput(event), true),
                addEventListener(this.document, 'keydown', (event) => this._onKeyDown(event), true),
                addEventListener(this.document, 'keyup', (event) => this._onKeyUp(event), true),
                addEventListener(this.document, 'pointerdown', (event) => this._onPointerDown(event), true),
                addEventListener(this.document, 'pointerup', (event) => this._onPointerUp(event), true),
                addEventListener(this.document, 'mousedown', (event) => this._onMouseDown(event), true),
                addEventListener(this.document, 'mouseup', (event) => this._onMouseUp(event), true),
                addEventListener(this.document, 'mousemove', (event) => this._onMouseMove(event), true),
                addEventListener(this.document, 'mouseleave', (event) => this._onMouseLeave(event), true),
                addEventListener(this.document, 'mouseenter', (event) => this._onMouseEnter(event), true),
                addEventListener(this.document, 'focus', (event) => this._onFocus(event), true),
                addEventListener(this.document, 'scroll', (event) => this._onScroll(event), true),
            ];
            this.highlight.install();
            let recreationInterval;
            const recreate = () => {
                this.highlight.install();
                this.overlay?.place();
                recreationInterval = this.injectedScript.utils.builtins.setTimeout(recreate, 500);
            };
            recreationInterval = this.injectedScript.utils.builtins.setTimeout(recreate, 500);
            this._listeners.push(() => this.injectedScript.utils.builtins.clearTimeout(recreationInterval));
            this.highlight.appendChild(createSvgElement(this.document, clipPaths));
            this.overlay?.install();
            this._currentTool?.install?.();
            this.document.adoptedStyleSheets.push(this._stylesheet);
        }
        _switchCurrentTool() {
            const newTool = this._tools[this.state.mode];
            if (newTool === this._currentTool) return;
            this._currentTool.uninstall?.();
            this.clearHighlight();
            this._currentTool = newTool;
            this._currentTool.install?.();
            const cursor = newTool.cursor?.();
            if (cursor) this.injectedScript.document.body?.setAttribute('data-pw-cursor', cursor);
        }
        setUIState(state, delegate) {
            this._delegate = delegate;
            this.state = state;
            this._switchCurrentTool();
            this.overlay?.setUIState(state);
        }
        clearHighlight() {
            this.updateHighlight(null, false);
        }
        _onClick(event) {
            if (!event.isTrusted) return;
            if (this.overlay?.onClick(event)) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onClick?.(event);
        }
        _onDblClick(event) {
            if (!event.isTrusted) return;
            if (this.overlay?.onDblClick(event)) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onDblClick?.(event);
        }
        _onContextMenu(event) {
            if (!event.isTrusted) return;
            this._currentTool.onContextMenu?.(event);
        }
        _onDragStart(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onDragStart?.(event);
        }
        _onPointerDown(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onPointerDown?.(event);
        }
        _onPointerUp(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onPointerUp?.(event);
        }
        _onMouseDown(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onMouseDown?.(event);
        }
        _onMouseUp(event) {
            if (!event.isTrusted) return;
            if (this.overlay?.onMouseUp(event)) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onMouseUp?.(event);
        }
        _onMouseMove(event) {
            if (!event.isTrusted) return;
            if (this.overlay?.onMouseMove(event)) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onMouseMove?.(event);
        }
        _onMouseEnter(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onMouseEnter?.(event);
        }
        _onMouseLeave(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onMouseLeave?.(event);
        }
        _onFocus(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onFocus?.(event);
        }
        _onScroll(event) {
            if (!event.isTrusted) return;
            this._currentTool.onScroll?.(event);
        }
        _onInput(event) {
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onInput?.(event);
        }
        _onKeyDown(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onKeyDown?.(event);
        }
        _onKeyUp(event) {
            if (!event.isTrusted) return;
            if (this._ignoreOverlayEvent(event)) return;
            this._currentTool.onKeyUp?.(event);
        }
        updateHighlight(model, userGesture) {
            this._updateHighlight(model, userGesture);
        }
        _updateHighlight(model, userGesture) {
            let tooltipText = model?.tooltipText;
            if (tooltipText === undefined && model?.selector) tooltipText = this.injectedScript.utils.asLocator(this.state.language, model.selector);
            if (model)
                this.highlight.updateHighlight(
                    model.elements.map((element) => ({
                        element,
                        color: model.color,
                        tooltipText,
                    })),
                );
            else this.highlight.clearHighlight();
            if (userGesture) this._delegate.highlightUpdated?.();
        }
        _ignoreOverlayEvent(event) {
            return event.composedPath().some((e) => {
                const nodeName = e.nodeName || '';
                return nodeName.toLowerCase() === 'x-pw-glass';
            });
        }
        deepEventTarget(event) {
            for (const element of event.composedPath()) {
                if (!this.overlay?.contains(element)) return element;
            }
            return event.composedPath()[0];
        }
        setMode(mode) {
            void this._delegate.setMode?.(mode);
        }
        _captureAutoExpectSnapshot() {
            const documentElement = this.injectedScript.document.documentElement;
            return documentElement
                ? this.injectedScript.utils.generateAriaTree(documentElement, {
                      mode: 'autoexpect',
                  })
                : undefined;
        }
        _computeAutoExpectPrecondition(action, autoExpect) {
            const previousSnapshot = this._lastActionAutoexpectSnapshot;
            this._lastActionAutoexpectSnapshot = this._captureAutoExpectSnapshot();
            if (!autoExpect || isAssertAction(action) || !this._lastActionAutoexpectSnapshot) return;
            const element = this.injectedScript.utils.findNewElement(previousSnapshot?.root, this._lastActionAutoexpectSnapshot.root);
            let preconditionSelector = element
                ? this.injectedScript.generateSelector(element, {
                      testIdAttributeName: this.state.testIdAttributeName,
                  }).selector
                : undefined;
            if ('selector' in action && preconditionSelector === action.selector) preconditionSelector = undefined;
            return preconditionSelector;
        }
        async performAction(action) {
            await this._delegate.performAction?.(action).catch(() => {});
        }
        async recordAction(action, options) {
            const preconditionSelector = this._computeAutoExpectPrecondition(action, !!options?.autoExpect);
            await this._delegate.recordAction?.(action, preconditionSelector);
        }
        setOverlayState(state) {
            void this._delegate.setOverlayState?.(state);
        }
        elementPicked(selector, model) {
            const ariaSnapshot = this.injectedScript.ariaSnapshot(model.elements[0], {
                mode: 'default',
            });
            void this._delegate.elementPicked?.({
                selector,
                ariaSnapshot,
            });
        }
    }
    class Dialog {
        _recorder;
        _dialogElement = null;
        _keyboardListener;
        _onGlassPaneClickHandler;
        constructor(recorder) {
            this._recorder = recorder;
        }
        isShowing() {
            return !!this._dialogElement;
        }
        show(options) {
            const acceptButton = this._recorder.document.createElement('x-pw-tool-item');
            acceptButton.title = 'Accept';
            acceptButton.classList.add('accept');
            acceptButton.appendChild(this._recorder.document.createElement('x-div'));
            acceptButton.addEventListener('click', () => options.onCommit?.());
            const cancelButton = this._recorder.document.createElement('x-pw-tool-item');
            cancelButton.title = 'Close';
            cancelButton.classList.add('cancel');
            cancelButton.appendChild(this._recorder.document.createElement('x-div'));
            cancelButton.addEventListener('click', () => {
                this.close();
                options.onCancel?.();
            });
            this._dialogElement = this._recorder.document.createElement('x-pw-dialog');
            if (options.autosize) this._dialogElement.classList.add('autosize');
            this._keyboardListener = (event) => {
                if (event.key === 'Escape') {
                    this.close();
                    options.onCancel?.();
                    return;
                }
                if (options.onCommit && event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                    if (this._dialogElement) options.onCommit();
                    return;
                }
            };
            this._onGlassPaneClickHandler = () => {
                this.close();
                options.onCancel?.();
            };
            this._dialogElement.addEventListener('click', (event) => event.stopPropagation());
            const toolbarElement = this._recorder.document.createElement('x-pw-tools-list');
            const labelElement = this._recorder.document.createElement('label');
            labelElement.textContent = options.label;
            toolbarElement.appendChild(labelElement);
            toolbarElement.appendChild(this._recorder.document.createElement('x-spacer'));
            if (options.onCommit) toolbarElement.appendChild(acceptButton);
            toolbarElement.appendChild(cancelButton);
            this._dialogElement.appendChild(toolbarElement);
            const bodyElement = this._recorder.document.createElement('x-pw-dialog-body');
            bodyElement.appendChild(options.body);
            this._dialogElement.appendChild(bodyElement);
            this._recorder.highlight.appendChild(this._dialogElement);
            this._recorder.highlight.onGlassPaneClick(this._onGlassPaneClickHandler);
            this._recorder.document.addEventListener('keydown', this._keyboardListener, true);
            return this._dialogElement;
        }
        moveTo(top, left) {
            if (!this._dialogElement) return;
            this._dialogElement.style.top = top + 'px';
            this._dialogElement.style.left = left + 'px';
        }
        close() {
            if (!this._dialogElement) return;
            this._dialogElement.remove();
            this._recorder.highlight.offGlassPaneClick(this._onGlassPaneClickHandler);
            this._recorder.document.removeEventListener('keydown', this._keyboardListener);
            this._dialogElement = null;
        }
    }
    function deepActiveElement(document) {
        let activeElement = document.activeElement;
        while (activeElement && activeElement.shadowRoot && activeElement.shadowRoot.activeElement) activeElement = activeElement.shadowRoot.activeElement;
        return activeElement;
    }
    function modifiersForEvent(event) {
        return (event.altKey ? 1 : 0) | (event.ctrlKey ? 2 : 0) | (event.metaKey ? 4 : 0) | (event.shiftKey ? 8 : 0);
    }
    function buttonForEvent(event) {
        switch (event.which) {
            case 1:
                return 'left';
            case 2:
                return 'middle';
            case 3:
                return 'right';
        }
        return 'left';
    }
    function positionForEvent(event) {
        const targetElement = event.target;
        if (targetElement.nodeName !== 'CANVAS') return;
        return {
            x: event.offsetX,
            y: event.offsetY,
        };
    }
    function consumeEvent(e) {
        e.preventDefault();
        e.stopPropagation();
        e.stopImmediatePropagation();
    }
    function asCheckbox(node) {
        if (!node || node.nodeName !== 'INPUT') return null;
        const inputElement = node;
        return ['checkbox', 'radio'].includes(inputElement.type) ? inputElement : null;
    }
    function isRangeInput(node) {
        if (!node || node.nodeName !== 'INPUT') return false;
        const inputElement = node;
        return inputElement.type.toLowerCase() === 'range';
    }
    const kNativePickerInputTypes = new Set(['color', 'date', 'datetime-local', 'file', 'month', 'range', 'time', 'week']);
    function shouldIgnoreMouseEvent(target) {
        const nodeName = target.nodeName;
        if (nodeName === 'SELECT' || nodeName === 'OPTION') return true;
        if (nodeName === 'INPUT' && kNativePickerInputTypes.has(target.type)) return true;
        return false;
    }
    function addEventListener(target, eventName, listener, useCapture) {
        target.addEventListener(eventName, listener, useCapture);
        const remove = () => {
            target.removeEventListener(eventName, listener, useCapture);
        };
        return remove;
    }
    function removeEventListeners(listeners) {
        for (const listener of listeners) listener();
        listeners.splice(0, listeners.length);
    }
    function createSvgElement(doc, { tagName, attrs, children }) {
        const elem = doc.createElementNS('http://www.w3.org/2000/svg', tagName);
        if (attrs) {
            for (const [k, v] of Object.entries(attrs)) elem.setAttribute(k, v);
        }
        if (children) {
            for (const c of children) elem.appendChild(createSvgElement(doc, c));
        }
        return elem;
    }
    function isAssertAction(action) {
        return action.name.startsWith('assert');
    }

    // What a test for Pest can call the element of an action, the best first. As `GuessLocator` of PHP
    // does, each name is read as a test id, an `id`, a `name` and then a text, and its first match
    // must be the element.
    const namesOf = ({ name: action, selector }) =>
        using(({ parseSelector, querySelectorAll, textOf, isRandom }) => {
            const first = (text) => querySelectorAll(parseSelector(text), document)[0];
            const quoted = (text) => `"${text.replace(/["\\]/g, '\\$&')}"`;
            const element = selector === undefined ? undefined : first(selector);

            if (element === undefined) {
                return [];
            }

            const [testId, id, name, value] = ['data-testid', 'id', 'name', 'value'].map((attribute) => element.getAttribute(attribute));
            const isRadio = element.nodeName === 'INPUT' && element.type === 'radio';
            const isChoice = isRadio || (element.nodeName === 'INPUT' && element.type === 'checkbox');
            const isField = ['INPUT', 'SELECT', 'TEXTAREA'].includes(element.nodeName) && !['submit', 'button', 'reset'].includes(element.type);
            // The text of an editor is the one that the user has typed.
            const text = isField || element.isContentEditable || action === 'assertText' ? '' : textOf(element).normalized;
            const isUsable = (each) => each && !each.startsWith('@') && !/\p{Cc}/u.test(each);
            const attributes = [name, id !== null && isRandom(id) ? null : id];
            const alone = [...(isField ? attributes : [text.length > 80 ? null : text, ...attributes])].filter(isUsable);
            // Only these methods take a value.
            const chosen = isChoice && value !== null && isUsable(`=${value}`) && ['check', 'uncheck', 'assertChecked'].includes(action) ? alone.map((each) => ({ name: each, value, isRadio })) : [];
            const plain = alone.map((each) => ({ name: each, value: null, isRadio: false }));
            const read = ({ name: each, value: chosenValue }) => {
                const end = chosenValue === null ? '' : `[value=${quoted(chosenValue)}]`;

                return first(`[id=${quoted(each)}]${end}`) ?? first(`[name=${quoted(each)}]${end}`) ?? (chosenValue === null ? first(`internal:text=${JSON.stringify(each)}s`) : undefined);
            };
            // A click on the text in a button is one on the button. In another element, the match can be
            // a button of its own.
            const isButton = ['click', 'hover'].includes(action) && element.matches('a, button, [role=button], [role=link], [role=menuitem], [role=option], [role=tab]');
            const isElement = (match) => match === element || (isButton && element.contains(match ?? null) && match.checkVisibility());

            return [
                ...(testId && isUsable(testId) && !testId.includes('@') && first(`[data-testid=${quoted(testId)}], [data-test=${quoted(testId)}]`) === element ? [{ name: `@${testId}`, value: null, isRadio: false }] : []),
                ...(isRadio ? [...chosen, ...plain] : [...plain, ...chosen]).filter((each) => isElement(read(each))),
            ];
        });

    const send = globalThis[binding];
    const { stringify } = JSON;
    const waiting = new Map();
    const tell = (method, params = {}) => send(stringify({ method, params }));
    const recorder = new Recorder(injectedScript, { recorderMode: api ? 'api' : 'default', hideToolbar });
    // `document.open()`, as `setContent()` calls it, takes the listeners of the document away. As
    // `_setupGlobalListenersRemovalDetection()` of Playwright.
    const check = `${property}check`;
    let isHeard = false;
    const hear = () => {
        isHeard = true;
    };
    globalThis.addEventListener(check, hear);
    new MutationObserver((changes) => {
        if (changes.some(({ addedNodes }) => [...addedNodes].includes(document.documentElement))) {
            isHeard = false;
            dispatchEvent(new CustomEvent(check));

            if (!isHeard) {
                globalThis.addEventListener(check, hear);
                recorder.installListeners();
            }
        }
    }).observe(document, { childList: true });
    const delegate = {
        // The page gets the click of the user once the test has made it.
        performAction: (action) =>
            new Promise((resolve) => {
                const id = waiting.size + Math.random();
                waiting.set(id, resolve);
                tell('performAction', { id, action });
            }),
        recordAction: async (action, preconditionSelector) => tell('recordAction', { action, preconditionSelector, names: namesOf(action) }),
        elementPicked: (element) => tell('elementPicked', { element }),
        setMode: (mode) => tell('setMode', { mode }),
        setOverlayState: (overlay) => tell('setOverlayState', { overlay }),
    };
    globalThis[property] = {
        refresh: (state) => recorder.setUIState(state, delegate),
        performed: (id) => {
            waiting.get(id)?.();
            waiting.delete(id);
        },
    };
    tell('ready');
})
