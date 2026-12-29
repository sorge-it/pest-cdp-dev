// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript on the helpers of `locator.js`; see THIRD-PARTY-NOTICES.md.

// The ARIA snapshot, the matchers of `expect()` and the selector generator of Playwright. They are
// a file of their own, so a page that needs none of them does not load them.
(async function inspect(tools, operation, argument) {
    const {
        world, element, elements, shown, visible, normalize, textOf, parentOf, roleOf, retarget, disabled, isReadonly, notEditable, checked,
        checkedRoles, disabledRoles, expandedRoles, levelRoles, pressedRoles, selectedRoles, ariaChecked, ariaPressed, ariaSelected, ariaExpanded, ariaLevel,
        hiddenForAria, notRendered, contentOf, prohibitsName, textAlternative, flat, accessibleName, accessibleDescription, idRefs, labelledByElements, labelsOf,
        closestCrossShadow, parseSelector, querySelectorAll, serialize, revive,
    } = tools;
    // The values of the handles in the argument.
    const handles = world.__cdpObjects;

    const invalidRoles = ['application', 'checkbox', 'columnheader', 'combobox', 'gridcell', 'listbox', 'radiogroup', 'rowheader', 'searchbox', 'slider', 'spinbutton', 'switch', 'textbox', 'tree'];
    // As `getAriaInvalid()` of Playwright.
    const invalid = (node) => {
        const value = (node.getAttribute('aria-invalid') ?? '').toLowerCase();

        if (value.trim() === '' || value === 'false') {
            return false;
        }

        return ['grammar', 'spelling'].includes(value) ? value : true;
    };

    // As `computeAccessibleNameComposite()` of Playwright: the name, the elements that give it, and
    // whether it comes from the content of the element.
    const names = new Map();
    const nameOf = (node) => {
        if (!names.has(node)) {
            const sources = [];
            const derived = { value: false };
            const text = prohibitsName.includes(roleOf(node) ?? '') ? '' : flat(textAlternative(node, { includeHidden: false, visited: new Set(), embeddedInTargetElement: 'self', sources, derived }));
            names.set(node, { text, sources, derived: derived.value });
        }

        return names.get(node);
    };

    // As `computeBox()` of Playwright.
    const boxOf = (node) => {
        const { cursor, display, visibility } = getComputedStyle(node);
        const isVisible = visible(node);

        if (display === 'contents') {
            const first = [...node.childNodes].find((child) => [Node.ELEMENT_NODE, Node.TEXT_NODE].includes(child.nodeType) && visible(child));

            return { cursor, visible: isVisible, inline: first?.nodeType === Node.TEXT_NODE };
        }

        return { cursor, visible: isVisible, inline: display === 'inline' && visibility === 'visible' && node.checkVisibility() };
    };

    const isPointer = (node) => node.box.cursor === 'pointer';

    // As `aria-ref=` of Playwright: an element keeps its reference while its role and its name stay.
    const refOf = (node, target, prefix) => {
        world.__cdpAriaRefOf ??= new WeakMap();
        const known = world.__cdpAriaRefOf.get(target);

        if (known?.role === node.role && known.name === node.name) {
            return known.ref;
        }

        world.__cdpLastAriaRef = (world.__cdpLastAriaRef ?? 0) + 1;
        const ref = `${prefix}e${world.__cdpLastAriaRef}`;
        world.__cdpAriaRefOf.set(target, { role: node.role, name: node.name, ref });

        return ref;
    };

    // As `toAriaNode()` of Playwright; null for an element without a role of its own.
    const toAriaNode = (node, ai, prefix) => {
        const box = boxOf(node);
        const active = document.activeElement === node && document.hasFocus();
        const withRef = (result, sources = []) => ({ ...result, sources, ref: ai && box.visible && getComputedStyle(node).pointerEvents !== 'none' ? refOf(result, node, prefix) : undefined });

        if (node.nodeName === 'IFRAME' || node.nodeName === 'FRAME') {
            const result = { role: 'iframe', name: '', children: [], props: {}, element: node, box, active };

            return { ...result, sources: [], ref: ai && box.visible ? refOf(result, node, prefix) : undefined };
        }

        const role = roleOf(node) ?? (ai ? 'generic' : null);

        if (!role || role === 'presentation' || role === 'none' || (role === 'generic' && box.inline && node.childNodes.length === 1 && node.childNodes[0].nodeType === Node.TEXT_NODE)) {
            return null;
        }

        const { text, sources } = nameOf(node);
        const valued = (node instanceof HTMLInputElement || node instanceof HTMLTextAreaElement) && !['checkbox', 'radio', 'file'].includes(node.type);

        return withRef({
            role,
            name: normalize(text),
            children: valued ? [node.value] : [],
            props: {},
            element: node,
            box,
            active,
            checked: checkedRoles.includes(role) && ariaChecked(node),
            disabled: disabledRoles.includes(role) && disabled(node),
            expanded: expandedRoles.includes(role) && ariaExpanded(node),
            invalid: invalidRoles.includes(role) && invalid(node),
            level: levelRoles.includes(role) ? ariaLevel(node) : undefined,
            pressed: pressedRoles.includes(role) && ariaPressed(node),
            selected: selectedRoles.includes(role) && ariaSelected(node),
        }, sources);
    };

    // As `generateAriaTree()` of Playwright: `default` has the elements for ARIA, `ai` also those
    // that are only visible, with a reference to each that takes the mouse, `autoexpect` only the
    // visible ones.
    const ariaTree = (root, { ai, prefix, maxDepth, onlyVisible = false }) => {
        const visited = new Set();
        const snapshot = { root: { role: 'fragment', name: '', children: [], props: {}, element: root, box: boxOf(root) }, nameRefs: new Map(), refs: new Map(), iframes: [] };

        const fill = (parent, node, owned, isShown) => {
            const block = getComputedStyle(node).display !== 'inline' || node.nodeName === 'BR' ? ' ' : '';
            parent.children.push(block, contentOf(node, '::before') || '');
            const assigned = node.nodeName === 'SLOT' ? node.assignedNodes() : [];

            if (assigned.length > 0) {
                assigned.forEach((child) => visit(parent, child, isShown));
            } else {
                [...node.childNodes].filter((child) => !child.assignedSlot).forEach((child) => visit(parent, child, isShown));
                [...(node.shadowRoot?.childNodes ?? [])].forEach((child) => visit(parent, child, isShown));
            }

            owned.forEach((child) => visit(parent, child, isShown));
            parent.children.push(contentOf(node, '::after') || '', block);
            parent.children = parent.children.filter((child) => child !== '');

            if (parent.children.length === 1 && parent.children[0] === parent.name) {
                parent.children = [];
            }

            if (parent.role === 'link' && node.hasAttribute('href')) {
                const url = node.getAttribute('href');
                parent.props.url = url.startsWith('data:') && url.includes(',') ? `${url.slice(0, url.indexOf(',') + 1)}…` : url;
            }

            if (parent.role === 'textbox' && node.hasAttribute('placeholder') && node.getAttribute('placeholder') !== parent.name) {
                parent.props.placeholder = node.getAttribute('placeholder');
            }
        };

        const visit = (parent, node, isShown) => {
            if (visited.has(node)) {
                return;
            }

            visited.add(node);

            if (node.nodeType === Node.TEXT_NODE) {
                if (isShown && node.nodeValue && !notRendered(node) && parent.role !== 'textbox') {
                    parent.children.push(node.nodeValue);
                }

                return;
            }

            if (node.nodeType !== Node.ELEMENT_NODE) {
                return;
            }

            const counts = onlyVisible ? !hiddenForAria(node) && visible(node) : !hiddenForAria(node) || (ai && visible(node));

            if (!counts && !ai && !onlyVisible) {
                return;
            }

            const owned = (node.getAttribute('aria-owns') ?? '').split(/\s+/).map((id) => document.getElementById(id)).filter((each) => each !== null);
            const child = counts ? toAriaNode(node, ai, prefix) : null;

            if (child === null) {
                fill(parent, node, owned, counts);

                return;
            }

            if (node.getAttribute('aria-hidden')?.toLowerCase() === 'true') {
                child.props['aria-hidden'] = 'true';
            }

            if (child.ref !== undefined) {
                snapshot.refs.set(node, child.ref);

                if (child.role === 'iframe') {
                    snapshot.iframes.push(child.ref);
                }
            }

            parent.children.push(child);
            fill(child, node, owned, counts);

            if (child.ref !== undefined) {
                snapshot.nameRefs.set(child.ref, child.sources.map((source) => snapshot.refs.get(source)).filter((ref) => ref !== undefined && ref !== child.ref));
            }
        };

        visit(snapshot.root, root, true);
        distill(snapshot, ai, maxDepth);

        return snapshot;
    };

    // As `ariaSnapshotDistiller.ts` of Playwright: each step sees a node before and after its
    // children, and can remove it or put its children in its place.
    const distill = (snapshot, ai, maxDepth) => {
        const context = { depth: -1, ancestors: [], pending: new Set() };
        const isClickRoot = (node) => Boolean(node.ref) && isPointer(node) && !context.ancestors.some((ancestor) => ancestor.ref && isPointer(ancestor));
        const hasProps = (node) => Object.keys(node.props).length > 0;
        const keepsName = ['alertdialog', 'dialog', 'banner', 'complementary', 'contentinfo', 'form', 'main', 'navigation', 'region', 'search', 'application', 'document', 'figure', 'group',
            'grid', 'listbox', 'menu', 'menubar', 'radiogroup', 'tablist', 'tabpanel', 'toolbar', 'tree', 'treegrid', 'table', 'columnheader', 'rowheader'];

        const mergeStrings = {
            exit: (node) => {
                const children = [];
                let text = '';
                const flush = () => {
                    children.push(...[normalize(text)].filter(Boolean));
                    text = '';
                };

                for (const child of node.children) {
                    if (typeof child === 'string') {
                        text += child;
                    } else {
                        flush();
                        children.push(child);
                    }
                }

                flush();
                node.children = children.length === 1 && children[0] === node.name ? [] : children;
            },
        };
        const unwrapGenerics = {
            exit: (node) => {
                if (node.role !== 'generic' || node.name || node.children.length > 1 || !node.children.every((child) => typeof child !== 'string' && child.ref) || (node.children.length === 0 && isClickRoot(node))) {
                    return undefined;
                }

                return 'unwrap';
            },
        };
        const removeImages = {
            exit: (node) => (node.role === 'img' && !node.name && node.children.length === 0 && !isClickRoot(node) ? 'remove' : undefined),
        };
        // A name from the content goes when each element that gives it is still in the snapshot.
        const removeNames = {
            enter: (node) => {
                if (!node.ref) {
                    return;
                }

                (snapshot.nameRefs.get(node.ref) ?? []).forEach((ref) => context.pending.add(ref));
                const isLeaf = node.role === 'generic' && node.children.every((child) => typeof child === 'string');

                if (!(maxDepth && context.depth > maxDepth) && !isLeaf) {
                    context.pending.delete(node.ref);
                }
            },
            exit: (node) => {
                const refs = snapshot.nameRefs.get(node.ref) ?? [];

                if (refs.length > 0 && !keepsName.includes(node.role) && refs.every((ref) => !context.pending.has(ref))) {
                    node.name = '';
                } else {
                    refs.forEach((ref) => context.pending.delete(ref));
                }
            },
        };
        const inlineText = {
            exit: (node) => {
                const [child] = node.children;

                if (node.role === 'generic' && !hasProps(node) && node.children.length === 1 && typeof child !== 'string' && child.role === 'generic' && !child.name && !child.active && !hasProps(child)
                    && child.children.length === 1 && typeof child.children[0] === 'string') {
                    node.children = [child.children[0]];
                }
            },
        };
        const removeRepeats = {
            exit: (node) => {
                const parent = context.ancestors.at(-1);

                if (!parent?.name || node.role !== 'generic' || node.active || hasProps(node)) {
                    return undefined;
                }

                const single = node.children.length === 1 && typeof node.children[0] === 'string' ? node.children[0] : undefined;
                const text = node.name ? (node.children.length > 0 ? undefined : node.name) : single;

                if (!text || text !== parent.name) {
                    return undefined;
                }

                if (node.ref) {
                    context.pending.add(node.ref);
                }

                return 'remove';
            },
        };
        const steps = ai ? [mergeStrings, removeImages, removeNames, inlineText, removeRepeats, unwrapGenerics] : [mergeStrings, unwrapGenerics];

        const walk = (node, depth) => {
            const children = [];
            context.ancestors.push(node);

            for (const child of node.children) {
                if (typeof child === 'string') {
                    children.push(child);

                    continue;
                }

                context.depth = depth + 1;
                steps.forEach((step) => step.enter?.(child));
                walk(child, depth + 1);
                context.depth = depth + 1;
                let result;

                for (const step of steps) {
                    result = step.exit(child);

                    if (result !== undefined) {
                        break;
                    }
                }

                children.push(...(result === 'remove' ? [] : result === 'unwrap' ? child.children : [child]));
            }

            context.ancestors.pop();
            node.children = children;
        };

        walk(snapshot.root, -1);
        steps.forEach((step) => step.exit(snapshot.root));
    };

    // As `renderAriaTreeAsJSON()` of Playwright, with the depth of each `iframe` in it.
    const toJson = (snapshot, { ai, depth: limit, boxes }) => {
        const depths = {};
        const visit = (node, depth, pointer) => {
            if (typeof node === 'string') {
                return node;
            }

            if (node.role === 'iframe' && node.ref) {
                depths[node.ref] = depth;
            }

            const isClick = Boolean(node.ref) && pointer && isPointer(node);
            const rect = boxes ? node.element.getBoundingClientRect() : null;
            const text = node.children.length === 1 && typeof node.children[0] === 'string' ? node.children[0] : undefined;
            const json = {
                role: node.role,
                name: node.name || undefined,
                checked: node.checked || undefined,
                disabled: node.disabled || undefined,
                expanded: node.expanded || undefined,
                active: (ai && node.active) || undefined,
                invalid: node.invalid || undefined,
                level: node.level || undefined,
                pressed: node.pressed || undefined,
                selected: node.selected || undefined,
                ref: node.ref,
                cursor: isClick ? 'pointer' : undefined,
                box: rect === null ? undefined : { x: Math.round(rect.x), y: Math.round(rect.y), width: Math.round(rect.width), height: Math.round(rect.height) },
                url: node.props.url,
                placeholder: node.props.placeholder,
                ariaHidden: node.props['aria-hidden'] === undefined ? undefined : true,
                text,
                children: text === undefined && !(limit && depth === limit) && node.children.length > 0 ? node.children.map((child) => visit(child, depth + 1, pointer && !isClick)) : undefined,
            };

            return Object.fromEntries(Object.entries(json).filter(([, value]) => value !== undefined));
        };

        return { value: snapshot.root.children.map((node) => (typeof node === 'string' ? { role: 'text', text: node } : visit(node, 0, ai))), depths };
    };

    const takeSnapshot = (root, { mode, depth, boxes, prefix }) => {
        const ai = mode === 'ai';
        const snapshot = ariaTree(root, { ai, prefix, maxDepth: depth });
        const { value, depths } = toJson(snapshot, { ai, depth, boxes });

        return { value, frames: snapshot.iframes.filter((ref) => ref in depths).map((ref) => [ref, depths[ref]]), refs: snapshot.refs };
    };

    // As `matchesNode()` of Playwright: whether a node of the tree, or its text, is as the template
    // of `ariaTemplate.js` says. A text of the template can be a regular expression.
    const matchesText = (text, template) => {
        if (!template?.normalized || [template.normalized, template.raw].includes(text)) {
            return true;
        }

        const [, pattern] = /^\/([^]*)\/$/.exec(template.raw) ?? [];

        try {
            return Boolean(text) && pattern !== undefined && new RegExp(pattern).test(text);
        } catch {
            return false;
        }
    };
    const matchesName = (name, template) => !template || (typeof template === 'string' ? name === template : name !== '' && new RegExp(template.pattern).test(name));
    const matchesNode = (node, template, isDeep = false) => {
        if (typeof node === 'string' || template.kind === 'text') {
            return typeof node === 'string' && template.kind === 'text' && matchesText(node, template.text);
        }

        if (!['fragment', node.role].includes(template.role)
            || ['checked', 'disabled', 'expanded', 'invalid', 'level', 'pressed', 'selected'].some((state) => template[state] !== undefined && template[state] !== node[state])
            || !matchesName(node.name, template.name) || !matchesText(node.props.url, template.props?.url)) {
            return false;
        }

        const mode = template.containerMode ?? (isDeep ? 'deep-equal' : 'contain');
        const children = template.children ?? [];

        if (mode !== 'contain') {
            return children.length === node.children.length && children.every((child, index) => matchesNode(node.children[index], child, mode === 'deep-equal'));
        }

        // The children of the template in their order, with others between them.
        let next = 0;

        return children.every((child) => {
            const found = node.children.findIndex((each, index) => index >= next && matchesNode(each, child));
            next = found + 1;

            return found !== -1;
        });
    };
    // The nodes in the tree that match, the outermost ones; the parent stands for a text.
    const nodesOfTemplate = (node, template, parent = null) => {
        if (matchesNode(node, template)) {
            return [typeof node === 'string' ? parent : node];
        }

        return typeof node === 'string' ? [] : node.children.flatMap((child) => nodesOfTemplate(child, template, node));
    };
    const elementsOfTemplate = (root, template) => nodesOfTemplate(ariaTree(root, { ai: false, prefix: '' }).root, template).map((node) => node.element);

    // Only the snapshot of a test changes what `aria-ref=` finds, not that of the recorder.
    const ariaSnapshot = (root, options) => {
        const { refs, ...answer } = takeSnapshot(root, options);
        world.__cdpAriaRefs = new Map([...refs].map(([node, ref]) => [ref, node]));

        return answer;
    };

    // As `yamlStringNeedsQuotes()`, `yamlEscapeKeyIfNeeded()` and `yamlEscapeValueIfNeeded()` of Playwright.
    const needsQuotes = (text) => text.length === 0 || /^\s|\s$/.test(text)
        // eslint-disable-next-line no-control-regex
        || /[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f]/.test(text)
        || /^-/.test(text) || /[\n:](\s|$)/.test(text) || /\s#/.test(text) || /[\n\r]/.test(text) || /^[&*\],?!>|@"'#%]/.test(text) || /[{}`]/.test(text) || /^\[/.test(text)
        || !Number.isNaN(Number(text)) || ['y', 'n', 'yes', 'no', 'true', 'false', 'on', 'off', 'null', '~'].includes(text.toLowerCase()) || /^[-+]?\.(inf|nan)$/i.test(text);
    const yamlKey = (text) => (needsQuotes(text) ? `'${text.replaceAll("'", "''")}'` : text);
    const yamlValue = (text) => {
        const named = { '\\': '\\\\', '"': '\\"', '\b': '\\b', '\f': '\\f', '\n': '\\n', '\r': '\\r', '\t': '\\t' };

        // eslint-disable-next-line no-control-regex
        return needsQuotes(text) ? `"${text.replace(/[\\"\x00-\x1f\x7f-\x9f]/g, (char) => named[char] ?? `\\x${char.charCodeAt(0).toString(16).padStart(2, '0')}`)}"` : text;
    };

    // As `convertToBestGuessRegex()` of Playwright: a text with parts that change, such as an id, a
    // size or a number, becomes a regular expression.
    const changing = [
        [/\b[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\b/, '[0-9a-fA-F-]+'],
        [/\b[\d,.]+[bkmBKM]+\b/, '[\\d,.]+[bkmBKM]+'],
        [/\b\d+[hmsp]+\b/, '\\d+[hmsp]+'],
        [/\b[\d,.]+[hmsp]+\b/, '[\\d,.]+[hmsp]+'],
        [/\b\d+,\d+\b/, '\\d+,\\d+'],
        [/\b\d+\.\d{2,}\b/, '\\d+\\.\\d+'],
        [/\b\d{2,}\.\d+\b/, '\\d+\\.\\d+'],
        [/\b\d{2,}\b/, '\\d+'],
    ];
    const escaped = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const toRegex = (text) => {
        let pattern = '';
        let last = 0;

        for (const match of text.matchAll(new RegExp(changing.map(([{ source }]) => `(${source})`).join('|'), 'g'))) {
            pattern += escaped(text.slice(last, match.index)) + changing[match.slice(1).findIndex(Boolean)][1];
            last = match.index + match[0].length;
        }

        return pattern === '' ? text : String(new RegExp(pattern + escaped(text.slice(last))));
    };

    // As `textContributesInfo()` of Playwright: whether the text says more than the name.
    const longestCommon = (first, second) => {
        let best = '';

        for (let start = 0; start < first.length; start++) {
            while (start + best.length < first.length && second.includes(first.slice(start, start + best.length + 1))) {
                best = first.slice(start, start + best.length + 1);
            }
        }

        return best;
    };
    const saysMore = (name, text) => {
        if (text === '' || !name) {
            return text !== '';
        }

        const common = text.length <= 200 && name.length <= 200 ? longestCommon(text, name) : '';
        const rest = common === '' ? text : text.replaceAll(common, '');

        return rest.trim().length / text.length > 0.1;
    };

    // As `renderAriaSnapshotAsYaml()` of Playwright; `regexes` is its `convertStringsToRegex`.
    const toYaml = (nodes, regexes = false) => {
        const lines = [];
        const written = (text) => (regexes ? toRegex(text) : text);
        const counts = (node, text) => !regexes || saysMore(node.name, text);
        const indent = (depth) => '  '.repeat(depth);
        const state = (name, value) => {
            if (!value) {
                return '';
            }

            return value === true ? ` [${name}]` : ` [${name}=${value}]`;
        };
        const pushText = (text, depth) => lines.push(`${indent(depth)}- text: ${yamlValue(written(text))}`);
        const visit = (node, depth) => {
            if (typeof node === 'string' || node.role === 'text') {
                pushText(typeof node === 'string' ? node : (node.text ?? ''), depth);

                return;
            }

            const given = node.name && node.name.length <= 900 ? written(node.name) : '';
            const name = given && ` ${given === node.name ? JSON.stringify(given) : given}`;
            const box = node.box ? ` [box=${node.box.x},${node.box.y},${node.box.width},${node.box.height}]` : '';
            const key = indent(depth) + '- ' + yamlKey(node.role + name + state('checked', node.checked) + state('disabled', node.disabled) + state('expanded', node.expanded)
                + state('active', node.active) + state('invalid', node.invalid) + state('level', node.level) + state('pressed', node.pressed) + state('selected', node.selected)
                + state('aria-hidden', node.ariaHidden) + state('ref', node.ref) + state('cursor', node.cursor) + box);
            const props = ['url', 'placeholder'].filter((prop) => node[prop] !== undefined);
            const children = node.children ?? [];

            if (props.length === 0 && (node.text !== undefined || children.length === 0)) {
                lines.push(node.text === undefined || !counts(node, node.text) ? key : `${key}: ${yamlValue(written(node.text))}`);

                return;
            }

            lines.push(`${key}:`);
            props.forEach((prop) => lines.push(`${indent(depth + 1)}- /${prop}: ${yamlValue(node[prop])}`));

            if (node.text !== undefined) {
                pushText(counts(node, node.text) ? node.text : '', depth + 1);
            } else {
                children.forEach((child) => (typeof child === 'string' ? pushText(counts(node, child) ? child : '', depth + 1) : visit(child, depth + 1)));
            }
        };

        nodes.forEach((node) => visit(node, 0));

        return lines.join('\n');
    };

    // A value for the message: the answer goes through JSON, which cannot carry each value of the page.
    const printed = (value) => {
        if (!['object', 'function', 'symbol', 'bigint'].includes(typeof value) || value === null) {
            return value;
        }

        try {
            return String(value);
        } catch {
            return Object.prototype.toString.call(value);
        }
    };

    // As `WebMCPScript` of Playwright, for Chromium. `getTools()` has the tools of the frames of the
    // same origin in the document, too. Chrome before 160 names the window of a tool `window`.
    const modelContext = document.modelContext;
    const registeredTools = async () => ((await modelContext?.getTools()) ?? []).filter((tool) => (tool.source ?? tool.window) === window);
    const parsed = (text, fallback) => {
        try {
            return JSON.parse(text);
        } catch {
            return fallback;
        }
    };
    const describeTool = ({ name, description, inputSchema, annotations }) => {
        // Chrome before 155 gives the schema as a text of JSON.
        const schema = typeof inputSchema === 'string' ? parsed(inputSchema, undefined) : (inputSchema ?? undefined);
        const hints = ['readOnly', 'untrustedContent', 'consequential'].filter((hint) => annotations?.[`${hint}Hint`]);

        return { name, description, inputSchema: schema, ...(hints.length > 0 ? { annotations: Object.fromEntries(hints.map((hint) => [hint, true])) } : {}) };
    };
    const callTool = async ({ name, input }) => {
        const tool = (await registeredTools()).find((one) => one.name === name);
        const given = revive(input, handles) ?? {};
        const result = await modelContext.executeTool(tool, given).catch((error) => {
            // Chrome before 155 takes the input as a text of JSON.
            if (!String(error?.message).includes('Failed to parse input')) {
                throw error;
            }

            return modelContext.executeTool(tool, JSON.stringify(given));
        });

        // Chromium gives the result as a text.
        return result === 'undefined' ? undefined : parsed(result, result);
    };

    // As `deepEquals()` of Playwright.
    const equals = (a, b) => {
        if (a === b) {
            return true;
        }

        if (!a || !b || typeof a !== 'object' || typeof b !== 'object') {
            return Number.isNaN(a) && Number.isNaN(b);
        }

        if (a.constructor !== b.constructor) {
            return false;
        }

        if (Array.isArray(a)) {
            return a.length === b.length && a.every((item, index) => equals(item, b[index]));
        }

        if (a instanceof RegExp) {
            return a.source === b.source && a.flags === b.flags;
        }

        if (a.valueOf !== Object.prototype.valueOf) {
            return a.valueOf() === b.valueOf();
        }

        if (a.toString !== Object.prototype.toString) {
            return a.toString() === b.toString();
        }

        const keys = Object.keys(a);

        return keys.length === Object.keys(b).length && keys.every((key) => Object.hasOwn(b, key) && equals(a[key], b[key]));
    };

    // An error of a matcher, with the message of Playwright.
    class MatcherError extends Error {}

    // As `ExpectedTextMatcher` of Playwright.
    const textMatcher = ({ string, regexSource, regexFlags, matchSubstring, ignoreCase, normalizeWhiteSpace }) => {
        const prepare = (text) => {
            const spaced = text && normalizeWhiteSpace ? normalize(text) : text;

            return spaced && ignoreCase ? spaced.toLocaleLowerCase() : spaced;
        };
        const expected = prepare(string);
        const flags = new Set(regexFlags ?? '');

        if (ignoreCase !== undefined) {
            flags[ignoreCase ? 'add' : 'delete']('i');
        }

        const regex = regexSource ? new RegExp(regexSource, [...flags].join('')) : null;
        const matches = (text) => {
            if (expected === undefined) {
                return regex !== null && regex.test(text);
            }

            const received = regex === null ? prepare(text) : text;

            return matchSubstring ? received.includes(expected) : received === expected;
        };

        return {
            matches,
            matchesClasses: (classes, partial) => {
                if (!partial) {
                    return matches(classes.toString());
                }

                if (regex !== null) {
                    throw new MatcherError('Partial matching does not support regular expressions. Please provide a string value.');
                }

                return expected.split(/\s+/g).filter(Boolean).every((name) => classes.contains(name));
            },
        };
    };

    // As `_matchSequentially()` of Playwright: the texts in their order, others may be between them.
    const inOrder = (expected, received, matches) => {
        const matchers = expected.map(textMatcher);
        let index = 0;

        for (const value of received) {
            if (index < matchers.length && matches(matchers[index], value)) {
                index++;
            }
        }

        return index === matchers.length;
    };

    const expectAll = ({ expression, expectedNumber, expectedText, useInnerText }) => {
        if (expression === 'to.have.count') {
            return { received: elements.length, matches: elements.length === expectedNumber };
        }

        if (!expectedText) {
            throw new MatcherError(`Expected text is not provided for ${expression}`);
        }

        if (['to.have.class.array', 'to.contain.class.array'].includes(expression)) {
            const lists = elements.map((node) => node.classList);

            return {
                received: lists.map(String),
                matches: lists.length === expectedText.length && inOrder(expectedText, lists, (matcher, classes) => matcher.matchesClasses(classes, expression === 'to.contain.class.array')),
            };
        }

        if (!['to.contain.text.array', 'to.have.text.array'].includes(expression)) {
            throw new MatcherError(`Unknown expect matcher: ${expression}`);
        }

        const received = elements.map((node) => (useInnerText ? node.innerText : textOf(node).full));

        return { received, matches: (expression === 'to.contain.text.array' || received.length === expectedText.length) && inOrder(expectedText, received, (matcher, text) => matcher.matches(text)) };
    };

    // As `getElementAccessibleErrorMessage()` of Playwright.
    const errorMessage = () => {
        if (!invalid(element) && element.validity?.valid !== false) {
            return '';
        }

        return idRefs(element, element.getAttribute('aria-errormessage')).map((ref) => flat(textAlternative(ref, { visited: new Set(), embeddedInDescribedBy: { hidden: hiddenForAria(ref) } }))).join(' ').trim();
    };

    const boxState = (indeterminate, wanted) => {
        const box = checked();

        if (box.error !== undefined) {
            throw new MatcherError(box.error);
        }

        const state = indeterminate ? ariaChecked(retarget()) : box.checked;

        return { received: state === 'mixed' ? 'mixed' : state ? 'checked' : 'unchecked', matches: indeterminate ? state === 'mixed' : state === wanted };
    };
    const states = {
        'to.have.attribute': ({ expressionArg }) => {
            const has = element.hasAttribute(expressionArg);

            return { received: has ? 'attribute present' : 'attribute not present', matches: has };
        },
        'to.be.checked': ({ expectedValue }) => {
            const { checked: wanted, indeterminate } = revive(expectedValue, handles);

            if (indeterminate && wanted !== undefined) {
                throw new MatcherError("Can't assert indeterminate and checked at the same time");
            }

            return boxState(indeterminate, wanted !== false);
        },
        'to.be.disabled': () => ({ received: disabled(retarget()) ? 'disabled' : 'enabled', matches: disabled(retarget()) }),
        'to.be.enabled': () => ({ received: disabled(retarget()) ? 'disabled' : 'enabled', matches: !disabled(retarget()) }),
        'to.be.editable': () => {
            const readonly = isReadonly(retarget());

            if (readonly === null) {
                throw new MatcherError(notEditable.error);
            }

            return { received: disabled(retarget()) ? 'disabled' : readonly ? 'readOnly' : 'editable', matches: !disabled(retarget()) && !readonly };
        },
        'to.be.readonly': () => {
            const { received, matches } = states['to.be.editable']();

            return { received, matches: !matches };
        },
        'to.be.empty': () => {
            const text = ['INPUT', 'TEXTAREA'].includes(element.nodeName) ? element.value : element.textContent.trim();

            return { received: text ? 'notEmpty' : 'empty', matches: !text };
        },
        'to.be.focused': () => {
            const focused = element.getRootNode().activeElement === element && document.hasFocus();

            return { received: focused ? 'focused' : 'inactive', matches: focused };
        },
        'to.be.hidden': () => ({ received: shown(element) ? 'visible' : 'hidden', matches: !shown(element) }),
        'to.be.visible': () => ({ received: shown(element) ? 'visible' : 'hidden', matches: shown(element) }),
        'to.be.attached': () => ({ received: 'attached', matches: true }),
        'to.be.detached': () => ({ received: 'attached', matches: false }),
        'to.have.property': ({ expressionArg, expectedValue }) => {
            const path = expressionArg.split('.');
            const last = path.pop();
            let target = element;

            for (const key of path) {
                if (typeof target !== 'object' || !(key in target)) {
                    return { matches: false };
                }

                target = target[key];
            }

            const received = target[last];

            return { received: printed(received), matches: equals(received, revive(expectedValue, handles)) };
        },
        'to.match.aria': ({ expectedValue }) => {
            const snapshot = ariaTree(element, { ai: false, prefix: '' });

            return { received: toYaml(toJson(snapshot, { ai: false }).value), matches: nodesOfTemplate(snapshot.root, expectedValue).length > 0 };
        },
        'to.be.in.viewport': async ({ expectedNumber }) => {
            const ratio = await new Promise((resolve) => {
                const observer = new IntersectionObserver((entries) => {
                    resolve(entries[0].intersectionRatio);
                    observer.disconnect();
                });
                observer.observe(element);
                // As Playwright: the frame makes the observer report without a change of the page.
                world.requestAnimationFrame(() => {});
            });

            return { received: `viewport ratio ${ratio}`, matches: ratio > 0 && ratio > (expectedNumber ?? 0) - 1e-9 };
        },
        'to.have.values': ({ expectedText }) => {
            const select = retarget();

            if (select.nodeName !== 'SELECT' || !select.multiple) {
                throw new MatcherError('Not a select element with a multiple attribute');
            }

            const received = [...select.selectedOptions].map((option) => option.value);

            return { received, matches: received.length === expectedText.length && received.every((value, index) => textMatcher(expectedText[index]).matches(value)) };
        },
    };
    const classes = (partial) => ({ expression, expectedText }) => {
        if (!expectedText) {
            throw new MatcherError(`Expected text is not provided for ${expression}`);
        }

        return { received: element.classList.toString(), matches: textMatcher(expectedText[0]).matchesClasses(element.classList, partial) };
    };
    states['to.have.class'] = classes(false);
    states['to.contain.class'] = classes(true);

    const values = {
        'to.have.title': () => document.title,
        'to.have.url': () => document.location.href,
        'to.have.attribute.value': ({ expressionArg }) => element.getAttribute(expressionArg),
        'to.have.css': ({ expressionArg, pseudo }) => getComputedStyle(element, pseudo ? `::${pseudo}` : undefined).getPropertyValue(expressionArg),
        'to.have.id': () => element.id,
        'to.have.text': ({ useInnerText }) => (useInnerText ? element.innerText : textOf(element).full),
        'to.have.accessible.name': () => accessibleName(element, false),
        'to.have.accessible.description': () => accessibleDescription(element, false),
        'to.have.accessible.error.message': errorMessage,
        'to.have.role': () => roleOf(element) || '',
        'to.have.value': () => {
            const field = retarget();

            if (!['INPUT', 'TEXTAREA', 'SELECT'].includes(field.nodeName)) {
                throw new MatcherError('Not an input element');
            }

            return field.value;
        },
    };

    // As `expect()` of `injectedScript.ts` of Playwright.
    const expect = async (options) => {
        const { expression, expectedText } = options;

        if (Object.hasOwn(states, expression)) {
            return states[expression](options);
        }

        if (!Object.hasOwn(values, expression) || !expectedText) {
            throw new MatcherError(`Unknown expect matcher: ${expression}`);
        }

        const received = values[expression](options);

        return { received, matches: received !== null && textMatcher(expectedText[0]).matches(received) };
    };
    const expectAnswer = async () => {
        const list = argument.expression === 'to.have.count' || argument.expression.endsWith('.array');

        try {
            return await (list ? expectAll(argument) : expect(argument));
        } catch (error) {
            if (error instanceof MatcherError) {
                return { error: error.message };
            }

            throw error;
        }
    };

    // The scores of `selectorGenerator.ts` of Playwright: the lowest wins, and an exact text costs
    // `exact` more.
    const score = {
        testId: 1, otherTestId: 2, iframe: 10, role: 100, placeholder: 120, label: 140, alt: 160, text: 180, title: 200, regex: 250, exact: 5,
        id: 500, bareRole: 510, input: 520, tag: 530, nth: 10_000, fallback: 10_000_000,
    };
    const total = (tokens) => tokens.reduce((sum, token, index) => sum + token.score * (tokens.length - index), 0);
    const joined = (tokens) => tokens.map(({ engine, selector }, index) => {
        const separator = index === 0 ? '' : (tokens[index - 1].engine === 'css' && engine === 'css' ? ' ' : ' >> ');

        return `${separator}${engine === 'css' ? '' : `${engine}=`}${selector}`;
    }).join('');
    const find = (selector) => querySelectorAll(parseSelector(selector), document);
    const inAttribute = (text, exact) => `"${text.replaceAll('\\', '\\\\').replaceAll('"', '\\"')}"${exact ? 's' : 'i'}`;
    const inText = (text, exact) => `${JSON.stringify(text)}${exact ? 's' : 'i'}`;
    const inCss = (text) => `"${text.replace(/["\\]/g, '\\$&')}"`;
    const wholeText = (text) => String(new RegExp(`^${text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}$`)).replace(/(^|[^\\])(\\\\)*(["'`])/g, '$1$2\\$3').replaceAll('>>', '\\>\\>');
    const tagSelector = (node) => node.nodeName.toLocaleLowerCase().replace(/[:.]/g, '\\$&');
    const idSelector = (id) => (/^[a-zA-Z][a-zA-Z0-9\-_]+$/.test(id) ? `#${id}` : `[id=${inCss(id)}]`);

    // As `isGuidLike()` of Playwright: an id that changes often between letters and digits is random.
    const isRandom = (id) => {
        const kinds = [...id].filter((char) => char !== '-' && char !== '_').map((char) => [['lower', /[a-z]/], ['upper', /[A-Z]/], ['digit', /\d/]].find(([, pattern]) => pattern.test(char))?.[0] ?? 'other');
        const changes = kinds.filter((kind, index) => index > 0 && kind !== kinds[index - 1] && !(kind === 'lower' && kinds[index - 1] === 'upper'));

        return changes.length >= id.length / 4;
    };

    // As `suitableTextAlternatives()` of Playwright: the text without a number at its start or its
    // end, and its first words.
    const alternatives = (text) => {
        const trim = (value, length) => (value.length <= length ? value : (/^(.*)\b(.+?)$/.exec(value.slice(0, length))?.[1] ?? '').trimEnd());
        const leading = /^([\d.,]+)[^.,\w]/.exec(text)?.[1].length ?? 0;
        const trailing = /[^.,\w]([\d.,]+)$/.exec(text)?.[1].length ?? 0;
        const result = [];

        for (const part of [leading > 0 ? trim(text.slice(leading).trimStart(), 80) : '', trailing > 0 ? trim(text.slice(0, text.length - trailing).trimEnd(), 80) : '']) {
            result.push({ text: part, bonus: part.length <= 30 ? 2 : 1 });
        }

        if (text.length <= 30) {
            result.push({ text, bonus: 0 });
        } else {
            result.push({ text: trim(text, 80), bonus: 0 }, { text: trim(text, 30), bonus: 1 });
        }

        const usable = result.filter((each) => each.text !== '');

        return usable.length > 0 ? usable : [{ text: text.slice(0, 80), bonus: 0 }];
    };
    // One token for the whole text, and one for each alternative of it.
    const variants = (text, base, token) => [token(text, true, base + score.exact), ...alternatives(text).map((each) => token(each.text, false, base - each.bonus))];
    // As `penalizeScoreForLength()` of Playwright.
    const penalize = (candidates) => {
        candidates.flat().filter((token) => token.score > 50 && token.score < 300).forEach((token) => {
            token.score += Math.min(10, Math.trunc(token.selector.length / 10));
        });

        return candidates;
    };

    // As `buildNoTextCandidates()` of Playwright.
    const plainCandidates = (node, noText) => {
        const ids = argument.testId.split(',');
        const tokens = [];
        const add = (engine, selector, points) => tokens.push({ engine, selector, score: points });
        const attribute = (name) => node.getAttribute(name);
        const css = (name) => `${tagSelector(node)}[${name}=${inCss(attribute(name))}]`;

        ['data-testid', 'data-test-id', 'data-test'].filter((name) => !ids.includes(name) && attribute(name)).forEach((name) => add('css', `[${name}=${inCss(attribute(name))}]`, score.otherTestId));

        if (attribute('id') && !isRandom(attribute('id'))) {
            add('css', idSelector(attribute('id')), score.id);
        }

        add('css', tagSelector(node), score.tag);
        const testIds = ids.filter((name) => attribute(name));

        if (node.nodeName === 'IFRAME' || node.nodeName === 'FRAME') {
            ['name', 'title'].filter((name) => attribute(name)).forEach((name) => add('css', css(name), score.iframe));
            testIds.forEach((name) => add('css', `[${name}=${inCss(attribute(name))}]`, score.testId));

            return penalize(tokens.map((token) => [token]));
        }

        testIds.forEach((name) => add('internal:testid', `[${name}=${inAttribute(attribute(name), true)}]`, score.testId));

        if (['INPUT', 'TEXTAREA'].includes(node.nodeName) && node.placeholder) {
            tokens.push(...variants(node.placeholder, score.placeholder, (text, exact, points) => ({ engine: 'internal:attr', selector: `[placeholder=${inAttribute(text, exact)}]`, score: points })));
        }

        const refs = labelledByElements(node);
        const labels = noText && refs !== null ? refs.filter((label) => !node.contains(label)).map(textOf) : labelsOf(node);
        labels.forEach(({ normalized }) => tokens.push(...variants(normalized, score.label, (text, exact, points) => ({ engine: 'internal:label', selector: inText(text, exact), score: points }))));
        const role = roleOf(node);

        if (role && role !== 'none' && role !== 'presentation') {
            add('internal:role', role, score.bareRole);
        }

        if (attribute('name') && ['BUTTON', 'FORM', 'FIELDSET', 'FRAME', 'IFRAME', 'INPUT', 'KEYGEN', 'OBJECT', 'OUTPUT', 'SELECT', 'TEXTAREA', 'MAP', 'META', 'PARAM'].includes(node.nodeName)) {
            add('css', css('name'), score.input);
        }

        if (['INPUT', 'TEXTAREA'].includes(node.nodeName) && attribute('type') && attribute('type') !== 'hidden') {
            add('css', css('type'), score.input);
        }

        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(node.nodeName) && attribute('type') !== 'hidden') {
            add('css', tagSelector(node), score.input + 1);
        }

        return penalize(tokens.map((token) => [token]));
    };

    // As `buildTextCandidates()` of Playwright.
    const textCandidates = (node, isTarget, noText) => {
        if (node.nodeName === 'SELECT') {
            return [];
        }

        const candidates = [];
        const attribute = (name, base) => candidates.push(...variants(node.getAttribute(name), base, (text, exact, points) => [{ engine: 'internal:attr', selector: `[${name}=${inAttribute(text, exact)}]`, score: points }]));

        if (!noText && node.getAttribute('title')) {
            attribute('title', score.title);
        }

        if (!noText && node.getAttribute('alt') && ['APPLET', 'AREA', 'IMG', 'INPUT'].includes(node.nodeName)) {
            attribute('alt', score.alt);
        }

        const text = noText ? '' : textOf(node).normalized;
        const parts = text ? alternatives(text) : [];
        const hasText = (first) => {
            parts.forEach((part) => candidates.push([{ ...first }, { engine: 'internal:has-text', selector: inText(part.text, false), score: score.text - part.bonus }]));

            if (text && isTarget && text.length <= 80) {
                candidates.push([{ ...first }, { engine: 'internal:has-text', selector: wholeText(text), score: score.regex }]);
            }
        };

        if (text && isTarget) {
            candidates.push(...variants(text, score.text, (value, exact, points) => [{ engine: 'internal:text', selector: inText(value, exact), score: points }]).slice(text.length <= 80 ? 0 : 1));
        }

        hasText({ engine: 'css', selector: tagSelector(node), score: score.tag });
        const role = roleOf(node);

        if (!role || role === 'none' || role === 'presentation') {
            return penalize(candidates);
        }

        const { text: ownName, derived } = nameOf(node);
        const describedBy = node.hasAttribute('aria-describedby') && idRefs(node, node.getAttribute('aria-describedby')).some((ref) => node.contains(ref));
        const name = noText && derived ? '' : ownName;
        const description = noText && describedBy ? '' : accessibleDescription(node, false);

        if (name && !/^\p{Co}+$/u.test(name)) {
            const token = (suffix, more) => (value, exact, points) => [{ engine: 'internal:role', selector: `${role}[name=${inAttribute(value, exact)}]${suffix(exact)}`, score: points + more }];
            candidates.push(...variants(name, score.role, token(() => '', 0)));

            if (description) {
                candidates.push(...variants(name, score.role, token((exact) => `[description=${inAttribute(description, exact)}]`, 1)));
            }

            return penalize(candidates);
        }

        if (description) {
            candidates.push([{ engine: 'internal:role', selector: `${role}[description=${inAttribute(description, true)}]`, score: score.bareRole + 1 }]);
        }

        hasText({ engine: 'internal:role', selector: role, score: score.bareRole });

        return penalize(candidates);
    };

    // As `cssFallback()` of Playwright: the shortest path of ids, classes and positions.
    const cssPath = (target) => {
        const tokens = [];
        const unique = (prefix) => {
            const selector = [prefix, ...tokens].join(' > ');

            return find(selector)[0] === target ? selector : undefined;
        };
        const strict = (selector) => {
            const found = find(selector);
            const token = { engine: 'css', selector, score: score.fallback };

            return found.length === 1 ? [token] : [token, { engine: 'nth', selector: String(found.indexOf(target)), score: score.nth }];
        };

        for (let node = target; node; node = parentOf(node)) {
            const parent = node.parentNode;
            const siblings = [...(parent?.children ?? [node])];
            const isFirst = siblings.find((sibling) => sibling.nodeName === node.nodeName) === node;
            const names = [...node.classList].map((name) => CSS.escape(name));
            const classPaths = names.map((_, index) => `.${names.slice(0, index + 1).join('.')}`);
            const position = isFirst ? tagSelector(node) : `${tagSelector(node)}:nth-child(${1 + siblings.indexOf(node)})`;

            for (const token of [...(node.id ? [idSelector(node.id)] : []), ...classPaths, position]) {
                const selector = unique(token);

                if (selector !== undefined) {
                    return strict(selector);
                }
            }

            tokens.unshift(node.id ? idSelector(node.id) : (classPaths.find((token) => parent?.querySelectorAll(token).length === 1) ?? position));
        }

        return strict(tokens.join(' > '));
    };

    // As `generateSelectorFor()` of Playwright.
    const parents = { text: new Map(), plain: new Map() };
    const contains = (scope, node) => {
        for (let each = node; each; each = parentOf(each)) {
            if (each === scope) {
                return true;
            }
        }

        return false;
    };
    const tokensFor = (target, noText = false, recursive = false) => {
        if (document.documentElement === target) {
            return [{ engine: 'css', selector: 'html', score: 1 }];
        }

        let best = null;
        const offer = (candidate) => {
            if (best === null || total(candidate) < total(best)) {
                best = candidate;
            }
        };
        const candidates = [
            ...textCandidates(target, !recursive, noText).map((tokens) => ({ tokens, isText: true })),
            ...plainCandidates(target, noText).map((tokens) => ({ tokens, isText: false })),
        ].sort((a, b) => total(a.tokens) - total(b.tokens));

        for (const { tokens, isText } of candidates) {
            const found = find(joined(tokens));
            const index = found.indexOf(target);

            if (index === -1 || (found.length > 1 && index > 5)) {
                continue;
            }

            if (found.length === 1) {
                offer(tokens);

                break;
            }

            offer([...tokens, { engine: 'nth', selector: String(index), score: score.nth }]);

            if (recursive) {
                continue;
            }

            for (let parent = parentOf(target); parent; parent = parentOf(parent)) {
                const inside = found.filter((node) => node !== parent && contains(parent, node));
                const position = inside.indexOf(target);

                if (inside.length > 5 || position === -1 || (position === index && inside.length > 1)) {
                    continue;
                }

                const inParent = inside.length === 1 ? tokens : [...tokens, { engine: 'nth', selector: String(position), score: score.nth }];

                if (total([{ score: 1 }, ...inParent]) >= total(best)) {
                    continue;
                }

                const cache = noText || isText ? parents.plain : parents.text;

                if (!cache.has(parent)) {
                    cache.set(parent, tokensFor(parent, noText || isText, true) ?? cssPath(parent));
                }

                offer([...cache.get(parent), ...inParent]);
            }
        }

        return best;
    };

    // As `generateSelector()` of Playwright. With `noText`, the selector does not name the text of
    // the element; with `forTextExpect`, it has no text at all, so a check of the text can use it.
    const generateSelector = (given, { noText = false, forTextExpect = false } = {}) => {
        if (forTextExpect) {
            for (let node = given; node; node = parentOf(node)) {
                const tokens = tokensFor(node, true);

                if (tokens && total(tokens) <= 1_000) {
                    return joined(tokens);
                }
            }

            return joined(cssPath(document.documentElement));
        }

        const around = given.matches('input, textarea, select') || given.isContentEditable ? null : closestCrossShadow(given, 'button, select, input, [role=button], [role=checkbox], [role=radio], a, [role=link]');
        const target = around && visible(around) ? around : given;

        return joined(tokensFor(target, noText) ?? cssPath(target));
    };

    // As `findNewElement()` of Playwright: the largest element with a name that the tree before does
    // not have, rather at the top of the page.
    const autoexpectTree = () => ariaTree(document.documentElement, { ai: false, prefix: '', onlyVisible: true }).root;
    const findNewElement = (before, after) => {
        const named = (tree) => {
            const found = new Map();
            const visit = (node, position) => {
                let size = 1;
                let next = position + 1;

                for (const child of node.children) {
                    if (typeof child === 'string') {
                        size += 1;
                        next += 1;
                    } else {
                        size += visit(child, next);
                        next += size;
                    }
                }

                const key = JSON.stringify([node.role, node.name]);
                const weight = size * 100 - position;

                if (!['none', 'presentation', 'fragment', 'iframe', 'generic'].includes(node.role) && node.name && !(found.get(key)?.weight >= weight)) {
                    found.set(key, { node, weight });
                }

                return size;
            };

            if (tree) {
                visit(tree, 0);
            }

            return found;
        };
        const known = named(before);

        return [...named(after)].filter(([key]) => !known.has(key)).sort(([, a], [, b]) => b.weight - a.weight)[0]?.[1].node.element;
    };

    // As `_eventTypes` of Playwright, by the class of the event.
    const eventTypes = {
        MouseEvent: ['auxclick', 'click', 'dblclick', 'mousedown', 'mouseleave', 'mousemove', 'mouseout', 'mouseover', 'mouseup', 'mousewheel'],
        KeyboardEvent: ['keydown', 'keyup', 'keypress', 'textInput'],
        TouchEvent: ['touchstart', 'touchmove', 'touchend', 'touchcancel'],
        PointerEvent: [
            'pointerover', 'pointerout', 'pointerenter', 'pointerleave', 'pointerdown', 'pointerup', 'pointermove', 'pointercancel', 'gotpointercapture', 'lostpointercapture',
        ],
        FocusEvent: ['focus', 'blur'],
        DragEvent: ['drag', 'dragstart', 'dragend', 'dragover', 'dragenter', 'dragleave', 'dragexit', 'drop'],
        WheelEvent: ['wheel'],
        DeviceOrientationEvent: ['deviceorientation', 'deviceorientationabsolute'],
        DeviceMotionEvent: ['devicemotion'],
    };

    // As `dispatchEvent()` of Playwright.
    const dispatchEvent = ({ type, init }) => {
        const name = Object.keys(eventTypes).find((each) => eventTypes[each].includes(type)) ?? 'Event';
        const options = { bubbles: true, cancelable: true, composed: true, ...revive(init, handles) };

        if (name === 'TouchEvent') {
            options.target ??= element;

            for (const list of ['touches', 'targetTouches', 'changedTouches']) {
                options[list] = options[list]?.map((touch) => (touch instanceof Touch ? touch : new Touch({ ...touch, target: touch.target ?? element })));
            }
        }

        element.dispatchEvent(new globalThis[name](type, options));

        return {};
    };

    switch (operation) {
        case 'dispatch event':
            return dispatchEvent(argument);
        case 'aria snapshot':
            return ariaSnapshot(element, argument);
        case 'aria yaml':
            return { value: toYaml(argument) };
        case 'webmcp tools':
            return { value: (await registeredTools()).map(describeTool) };
        case 'webmcp call':
            return { value: serialize(await callTool(argument)) };
        case 'expect':
            return expectAnswer();
        case 'console':
            // For `console.js`, whose functions give their result at once.
            return argument.use({ ...tools, ariaSnapshot, takeSnapshot, toYaml, generateSelector, isRandom, autoexpectTree, findNewElement, elementsOfTemplate });
        case 'selector':
            // The match, or the `iframe` that PHP kept.
            return { value: generateSelector(argument.owner ? world.__cdpOwner : element) };
        default:
            // One of `locator.js` that adds nothing to its answer, for a selector with `aria-template=`.
            return {};
    }
})
