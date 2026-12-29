// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript for a tab of the browser; see THIRD-PARTY-NOTICES.md.

// The code of a recording, as `RecorderSignalProcessor` and `RecorderApp` of Playwright, for
// `Recorder` of PHP. It has a tab of its own: an open dialog stops the page of the test, but not
// this, and PHP has no timers.
(function startRecorderApp({ languageSet, generateCode }, pest, asLocator, { binding, shows, language, options, urls }) {
    // The milliseconds in which another action can take the place of a click or of a navigation.
    const BUFFER = 500;
    // The milliseconds after an action in which a navigation is its result.
    const CAUSE = 5_000;

    const languages = [...languageSet(), pest];
    const tell = (method, params) => globalThis[binding](JSON.stringify({ method, params }));

    const shouldMerge = (next, last) => last?.action.name === 'fill' && next.action.name === 'fill' && next.pageGuid === last.pageGuid && next.action.selector === last.action.selector;

    // As `ProgrammaticRecorderApp`: an event for each action and for each signal.
    const events = () => {
        const closed = new Set();
        const generator = languages.find(({ id }) => id === language) ?? languages.find(({ id }) => id === 'playwright-test');
        const codeOf = (action) => generator.generateAction(action, options);
        let last;

        return {
            // As Playwright, a page that has closed has no more events, also not of a click that waits.
            close: (pageGuid) => closed.add(pageGuid),
            addAction: (context) => {
                const { pageGuid, action } = context;

                if (closed.has(pageGuid)) {
                    return;
                }

                const isUpdate = shouldMerge(context, last);
                last = isUpdate ? Object.assign(last, context, { url: last.url }) : { ...context, signals: [] };
                tell('event', { event: isUpdate ? 'actionUpdated' : 'actionAdded', data: action, page: pageGuid, code: codeOf(last) });
            },
            // The signal belongs to the last action, whose code then waits for it.
            addSignal: ({ pageGuid, signal }) => {
                if (closed.has(pageGuid)) {
                    return;
                }

                const isOfLast = last?.pageGuid === pageGuid;

                if (isOfLast) {
                    last.signals.push(signal);
                }

                tell('event', { event: 'signalAdded', data: signal, page: pageGuid, code: isOfLast ? codeOf(last) : '' });
            },
        };
    };

    // The whole code in each language, for the window and for the file.
    const sources = (show) => {
        let actions = [];
        const update = () => {
            const collapsed = actions.reduce((all, action) => {
                const last = all.at(-1);

                return shouldMerge(action, last) ? [...all.slice(0, -1), { ...action, url: last.url, signals: [...last.signals, ...action.signals] }] : [...all, action];
            }, []);
            const texts = new Map(languages.map((generator) => [generator.id, generateCode(collapsed, generator, options).text]));

            if (texts.has(language)) {
                tell('output', { text: texts.get(language) });
            }

            show(texts);
        };

        return {
            addAction: (context) => {
                actions.push({ ...context, signals: [] });
                update();
            },
            addSignal: ({ pageGuid, signal }) => {
                actions.findLast((action) => action.pageGuid === pageGuid)?.signals.push(signal);
                update();
            },
            clear: () => {
                actions = [];
                update();
            },
            update,
        };
    };

    // The window of `showRecorder`: the modes, the code and the element that the user picked.
    const openWindow = () => {
        const make = (name, properties = {}, ...children) => {
            const element = Object.assign(document.createElement(name), properties);
            element.append(...children);

            return element;
        };
        let mode = 'none';
        let texts = new Map();
        let picked = null;
        const isIdle = () => ['none', 'standby', 'inspecting'].includes(mode);
        const toggle = (title, isOn, next, needsRecording = false) => {
            const button = make('button', { type: 'button', textContent: title, onclick: () => tell('setMode', { mode: next() }) });

            return { button, refresh: () => Object.assign(button, { ariaPressed: String(isOn()), disabled: needsRecording && isIdle() }) };
        };
        const assertion = (title, name) => toggle(title, () => mode === name, () => (mode === name ? 'recording' : name), true);
        const afterPick = { none: 'inspecting', standby: 'inspecting', inspecting: 'standby', 'recording-inspecting': 'recording' };
        const toggles = [
            toggle('Record', () => !isIdle(), () => (isIdle() ? 'recording' : 'standby')),
            toggle('Pick locator', () => mode.endsWith('inspecting'), () => afterPick[mode] ?? 'recording-inspecting'),
            assertion('Assert visibility', 'assertingVisibility'),
            assertion('Assert text', 'assertingText'),
            assertion('Assert value', 'assertingValue'),
            assertion('Assert snapshot', 'assertingSnapshot'),
        ];
        const url = make('div', { id: 'url' });
        const code = make('pre', { id: 'code', tabIndex: 0 });
        const locator = make('pre', { id: 'locator' });
        const snapshot = make('pre', { id: 'snapshot' });
        const select = make('select', { id: 'language', ariaLabel: 'Language' }, ...languages.map(({ id, name, groupName }) => make('option', { value: id, textContent: `${groupName} ${name}` })));
        select.value = languages.some(({ id }) => id === language) ? language : 'playwright-test';
        const chosen = () => languages.find(({ id }) => id === select.value);
        const highlighter = () => chosen().highlighter;
        const locate = (selector) => chosen().locate?.(selector) ?? asLocator(highlighter(), selector);
        const refresh = () => {
            code.textContent = texts.get(select.value) ?? '';
            locator.textContent = picked === null ? '' : locate(picked.selector);
            snapshot.textContent = picked?.ariaSnapshot ?? '';
        };
        select.onchange = () => {
            tell('setLanguage', { language: highlighter() });
            refresh();
        };
        const expects = make('input', { type: 'checkbox', id: 'expects' });
        expects.onchange = () => {
            options.generateExpectSignal = expects.checked;
            target.update();
        };
        const selectAll = make('button', { type: 'button', textContent: 'Select all', onclick: () => getSelection().selectAllChildren(code) });
        const clear = make('button', { type: 'button', textContent: 'Clear' });
        clear.onclick = () => {
            target.clear();
            tell('clear', {});
        };

        document.title = 'Recorder';
        document.head.append(make('style', { textContent: `
            :root { color-scheme: light dark; font: 13px system-ui, sans-serif; }
            body { display: flex; flex-direction: column; gap: 8px; height: 100vh; margin: 0; padding: 8px; box-sizing: border-box; }
            nav { display: flex; flex-wrap: wrap; gap: 4px; align-items: center; }
            button[aria-pressed=true] { background: #a1260d; color: white; }
            pre { margin: 0; overflow: auto; font: 12px ui-monospace, monospace; white-space: pre-wrap; }
            #code { flex: 1; border: 1px solid #8888; padding: 8px; }
            #snapshot { max-height: 25vh; }
        ` }));
        document.body.append(
            make('nav', {}, ...toggles.map(({ button }) => button)),
            make('nav', {}, select, selectAll, clear, make('label', {}, expects, ' Expect the result of each action')),
            url, code, locator, snapshot,
        );
        tell('setLanguage', { language: highlighter() });

        return {
            show: (next) => {
                texts = next;
                refresh();
                code.scrollTop = code.scrollHeight;
            },
            setMode: (next) => {
                mode = next;
                toggles.forEach((each) => each.refresh());
            },
            pick: (element) => {
                picked = element;
                refresh();
                // As the window of Playwright: one pick ends the mode.
                tell('setMode', { mode: mode === 'inspecting' ? 'standby' : 'recording' });
            },
            navigate: (next) => {
                url.textContent = next;
            },
        };
    };

    const view = shows ? openWindow() : null;
    const target = view === null ? events() : sources(view.show);

    let isEnabled = false;
    let last = null;
    let lastAt = 0;
    let pending = null;

    const emitAction = (action, at) => {
        last = action;
        lastAt = at;

        if (isEnabled) {
            target.addAction(action);
        }
    };
    const flush = () => {
        if (pending !== null) {
            const { action, at, signals, timer } = pending;
            clearTimeout(timer);
            pending = null;
            emitAction(action, at);
            // The signals keep their time, so each one belongs to the action.
            signals.forEach((signal) => handle(...signal));
        }
    };
    const wait = () => {
        clearTimeout(pending.timer);
        pending.timer = setTimeout(flush, BUFFER);
    };
    const supersedes = ({ pageGuid, action }, other) => pageGuid === other.pageGuid && action.name === other.action.name
        && (action.name === 'navigate' || (action.name === 'click' && action.selector === other.action.selector && action.clickCount > other.action.clickCount));

    const addAction = (recorded) => {
        const at = performance.now();

        if (recorded.action.name === 'openPage') {
            urls[recorded.pageGuid] = recorded.action.url;
        }

        // Where the page was before the action: a test for Pest opens it there.
        const action = { ...recorded, url: urls[recorded.pageGuid] };

        if (action.action.name === 'closePage') {
            target.close?.(action.pageGuid);
        }

        if (pending !== null && supersedes(action, pending.action)) {
            Object.assign(pending, { action, at });
            wait();

            return;
        }

        flush();

        if ((action.action.name === 'click' && action.action.button === 'left') || action.action.name === 'navigate') {
            pending = { action, at, signals: [], timer: null };
            wait();
        } else {
            emitAction(action, at);
        }
    };

    // A navigation is an action of its own, unless the action before it can be its cause.
    const handle = ({ pageGuid, signal }, at) => {
        if (signal.name === 'navigation') {
            const isKnown = last?.action.name === 'navigate' && last.pageGuid === pageGuid && last.action.url === signal.url;

            if (!isKnown && (last === null || !['click', 'press', 'fill'].includes(last.action.name) || at - lastAt > CAUSE)) {
                addAction({ pageGuid, action: { name: 'navigate', url: signal.url } });
            }
        } else if (isEnabled) {
            target.addSignal({ pageGuid, signal });
        }
    };

    globalThis.helper = {
        addAction,
        addSignal: (signal) => {
            if (pending?.action.action.name === 'navigate' && signal.signal.name === 'navigation' && pending.action.pageGuid === signal.pageGuid) {
                pending.action.action.url = signal.signal.url;
                wait();
            } else if (pending !== null) {
                pending.signals.push([signal, performance.now()]);
            } else {
                handle(signal, performance.now());
            }

            if (signal.signal.name === 'navigation') {
                urls[signal.pageGuid] = signal.signal.url;
            }
        },
        flush,
        setMode: ({ mode, isRecording }) => {
            if (!isRecording) {
                flush();
            }

            isEnabled = isRecording;
            view?.setMode(mode);
        },
        pick: ({ element }) => view?.pick(element),
        navigate: ({ url }) => view?.navigate(url),
    };
    view?.setMode('none');
    target.update?.();
})
