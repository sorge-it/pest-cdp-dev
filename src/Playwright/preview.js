// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

// The node in one line, as `previewNode()` of Playwright, for the text of a message of the console.
(function () {
    const oneLine = (text) => text.replace(/\n/g, '↵').replace(/\t/g, '⇆');
    const trimmed = (text, limit) => ([...text].length > limit ? `${[...text].slice(0, limit - 1).join('')}\u2026` : text);
    const tag = this.nodeName.toLowerCase();

    if (this.nodeType === Node.TEXT_NODE) {
        return oneLine(`#text=${this.nodeValue}`);
    }

    if (this.nodeType !== Node.ELEMENT_NODE) {
        return oneLine(`<${tag} />`);
    }

    const attributes = [...this.attributes].filter(({ name }) => name !== 'style')
        .map(({ name, value }) => (value === '' && ['checked', 'selected', 'disabled', 'readonly', 'multiple'].includes(name) ? ` ${name}` : ` ${name}="${value}"`))
        .sort((a, b) => a.length - b.length);
    const start = `<${tag}${trimmed(attributes.join(''), 500)}`;

    if (['area', 'base', 'br', 'col', 'command', 'embed', 'hr', 'img', 'input', 'keygen', 'link', 'menuitem', 'meta', 'param', 'source', 'track', 'wbr'].includes(tag)) {
        return oneLine(`${start}/>`);
    }

    const children = [...this.childNodes];
    const onlyText = children.length <= 5 && children.every((child) => child.nodeType === Node.TEXT_NODE);

    return oneLine(`${start}>${onlyText ? trimmed(this.textContent, 50) : '\u2026'}</${tag}>`);
})
