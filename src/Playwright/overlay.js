// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript, without the boxes of a locator; see THIRD-PARTY-NOTICES.md.

// The glass pane of `highlight.ts` over the page, for `Overlay` of PHP: the HTML of a test and the
// action that runs. It lives in the isolated world, and in a shadow root that the page cannot read.
(operation, ...values) => {
    const css = `
        :host { font-size: 13px; font-family: system-ui, "Ubuntu", "Droid Sans", sans-serif; color: #333; color-scheme: light; }
        x-pw-screencast-highlight, x-pw-screencast-point, x-pw-title {
            animation: pw-fade-out var(--pw-fade-duration) ease-out var(--pw-fade-delay, 0ms) forwards;
        }
        x-pw-screencast-highlight, x-pw-screencast-point { position: absolute; pointer-events: none; }
        x-pw-screencast-highlight { z-index: 1; }
        x-pw-screencast-point { width: 0; height: 0; overflow: visible; translate: -50% -50%; z-index: 2; }
        x-pw-action-cursor {
            position: absolute; width: 14px; height: 21px; pointer-events: none; z-index: 4; filter: drop-shadow(0 1px 1.5px rgba(0, 0, 0, 0.35));
        }
        x-pw-action-cursor svg { width: 100%; height: 100%; position: static; overflow: visible; }
        x-pw-title {
            position: absolute; backdrop-filter: blur(5px); background-color: rgba(0, 0, 0, 0.5); color: white; border-radius: 6px; padding: 6px;
            font-size: 24px; line-height: 1.4; white-space: nowrap; user-select: none; z-index: 3;
        }
        x-pw-user-overlays { position: absolute; inset: 0; }
        @keyframes pw-fade-out { from { opacity: 1; } to { opacity: 0; } }
        * { box-sizing: border-box; }
        *[hidden] { display: none !important; }
    `;
    // The tip of the arrow is at its origin. Not `innerHTML`, which a policy for trusted types refuses.
    const arrow = () => {
        const [svg, shape] = ['svg', 'path'].map((name) => document.createElementNS('http://www.w3.org/2000/svg', name));
        svg.setAttribute('viewBox', '0 0 12 18');
        Object.entries({
            d: 'M0 0 L0 15.8 L3.9 12.4 L6.6 18.6 L8.9 17.6 L6.2 11.4 L11.2 11.4 Z',
            fill: 'black', stroke: 'white', 'stroke-width': '1.6', 'stroke-linejoin': 'round', 'paint-order': 'stroke',
        }).forEach(([key, value]) => shape.setAttribute(key, value));
        svg.append(shape);

        return svg;
    };

    // As `cursorPathKeyframes()`: the way of a hand, with a bow to one side, more at its start.
    const path = (dx, dy, seed) => {
        const random = (salt) => {
            const value = Math.sin(seed * 12.9898 + salt * 78.233) * 43758.5453;

            return value - Math.floor(value);
        };
        const side = random(1) < 0.5 ? -1 : 1;
        const [start, end] = [side * (0.03 + 0.03 * random(2)), side * (0.01 + 0.02 * random(3))];
        const [x1, y1] = [(dx * 2) / 3 - dy * start, (dy * 2) / 3 + dx * start];
        const [x2, y2] = [dx / 3 - dy * end, dy / 3 + dx * end];

        return Array.from({ length: 31 }, (_, index) => {
            const t = index / 30;
            const u = 1 - t;
            const at = (from, first, second) => u ** 3 * from + 3 * u * u * t * first + 3 * u * t * t * second;

            return { transform: `translate(${at(dx, x1, x2)}px, ${at(dy, y1, y2)}px)` };
        });
    };

    const make = () => {
        const pane = document.createElement('x-pw-glass');
        pane.setAttribute('popover', 'manual');
        Object.assign(pane.style, {
            inset: '0', width: '100%', height: '100%', maxWidth: 'none', maxHeight: 'none', padding: '0', margin: '0', border: 'none',
            overflow: 'visible', pointerEvents: 'none', display: 'flex', backgroundColor: 'transparent',
        });
        const shadow = pane.attachShadow({ mode: 'closed' });
        const sheet = new CSSStyleSheet();
        sheet.replaceSync(css);
        shadow.adoptedStyleSheets.push(sheet);
        const [cursor, title, container] = ['x-pw-action-cursor', 'x-pw-title', 'x-pw-user-overlays'].map((name) => shadow.appendChild(document.createElement(name)));
        cursor.style.visibility = 'hidden';
        cursor.append(arrow());
        title.hidden = true;
        container.hidden = true;

        const overlays = new Map();
        let decorations = [];
        let animation = null;
        let isHidden = false;
        let timer = null;
        let ending = null;

        const install = () => {
            const root = document.documentElement;

            // A document can have no root yet: the timer tries again.
            if (!root) {
                return;
            }

            if (!root.contains(pane) || pane.nextElementSibling) {
                root.append(pane);
            }

            // An element that came to the top layer later is in front.
            pane.hidePopover();
            pane.showPopover();
        };

        const tick = () => {
            install();
            timer = setTimeout(tick, 500);
        };

        const decorate = (name, style, duration, geometry) => {
            const element = document.createElement(name);
            element.style.cssText = style;
            element.style.setProperty('--pw-fade-duration', `${duration}ms`);
            Object.entries(geometry).forEach(([key, value]) => element.style.setProperty(key, `${value}px`));
            shadow.append(element);
            decorations.push(element);
        };

        const moveCursor = ({ x, y }, duration) => {
            // In the middle of the way before, it starts from there.
            const from = cursor.getBoundingClientRect();
            const wasVisible = cursor.style.visibility === 'visible';
            animation?.cancel();
            Object.assign(cursor.style, { left: `${x}px`, top: `${y}px`, visibility: 'visible' });
            const [dx, dy] = [from.left - x, from.top - y];

            if (wasVisible && duration && Math.hypot(dx, dy) >= 1) {
                animation = cursor.animate(path(dx, dy, x + y + dx + dy), { duration: Math.max(80, Math.min(duration * 0.6, 400)), easing: 'cubic-bezier(0.5, 0, 0.3, 1)' });
            }
        };

        const clear = () => {
            clearTimeout(ending);
            decorations.forEach((element) => element.remove());
            decorations = [];
            title.hidden = true;
        };

        const showTitle = (text, duration, position, style) => {
            title.textContent = text;
            title.hidden = false;
            title.style.cssText = style ?? '';
            title.style.setProperty('--pw-fade-duration', `${duration / 4}ms`);
            title.style.setProperty('--pw-fade-delay', `${duration - duration / 4}ms`);
            const [vertical, horizontal] = position.split('-');
            title.style.setProperty(vertical, '6px');

            if (horizontal) {
                title.style.setProperty(horizontal, '6px');
            } else {
                Object.assign(title.style, { left: '50%', transform: 'translateX(-50%)' });
            }
        };

        return {
            add(id, html) {
                const element = document.createElement('div');
                element.className = 'x-pw-user-overlay';
                // As Playwright: scripts and handlers go, for convenience and not for safety.
                element.innerHTML = html;
                element.querySelectorAll('script').forEach((script) => script.remove());
                element.querySelectorAll('*').forEach((each) => [...each.attributes].filter(({ name }) => name.startsWith('on')).forEach(({ name }) => each.removeAttribute(name)));
                overlays.get(id)?.remove();
                overlays.set(id, element);
                container.append(element);
                container.hidden = isHidden;
                install();
                timer ??= setTimeout(tick, 500);
            },

            remove(id) {
                overlays.get(id)?.remove();
                overlays.delete(id);

                if (overlays.size === 0) {
                    container.hidden = true;
                    clearTimeout(timer);
                    timer = null;
                }
            },

            fadeOut(id) {
                overlays.get(id)?.querySelector('#background')?.classList.add('fade-out');
            },

            setVisible(isVisible) {
                isHidden = !isVisible;
                container.hidden = isHidden || overlays.size === 0;
            },

            annotate({ title: text, duration, position, cursor: pointer, style, point, box, lastPoint }) {
                install();
                clear();

                if (box && style.highlight) {
                    decorate('x-pw-screencast-highlight', style.highlight, duration, { left: box.x, top: box.y, width: box.width, height: box.height });
                }

                if (point && pointer !== 'none') {
                    // In a new document, it comes from where it was in the one before.
                    if (lastPoint && cursor.style.visibility !== 'visible') {
                        moveCursor(lastPoint, 0);
                    }

                    moveCursor(point, duration);
                }

                if (point && style.point) {
                    decorate('x-pw-screencast-point', style.point, duration, { left: point.x, top: point.y });
                }

                showTitle(text, duration, position, style.title);
                ending = setTimeout(clear, duration);
            },

            restoreCursor(point) {
                install();

                if (cursor.style.visibility !== 'visible') {
                    moveCursor(point, 0);
                }
            },

            hideCursor() {
                cursor.style.visibility = 'hidden';
            },
        };
    };

    globalThis.__cdpOverlay ??= make();

    return globalThis.__cdpOverlay[operation](...values);
}
