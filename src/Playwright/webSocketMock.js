// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript; see THIRD-PARTY-NOTICES.md.

// `inject()` of `webSocketMock.ts`: each `WebSocket` of the document asks `WebSocketRoutes` of PHP,
// through the binding, whether the test takes it.
(world) => {
    if (world.__pwWebSocketDispatch) {
        return;
    }

    const NativeWebSocket = world.WebSocket;
    const send = world.__pwWebSocketBinding;
    const stringify = JSON.stringify;
    const tell = (payload) => send(stringify(payload));
    const sockets = new Map();

    const generateId = () => [...world.crypto.getRandomValues(new Uint8Array(32))].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    const toBase64 = (bytes) => {
        let binary = '';

        for (const byte of bytes) {
            binary += String.fromCharCode(byte);
        }

        return { data: world.btoa(binary), isBase64: true };
    };

    // At once where it can: the page can send some messages and then close.
    const toData = (message, use) => {
        if (message instanceof world.Blob) {
            message.arrayBuffer().then((buffer) => use(toBase64(new Uint8Array(buffer))));
        } else if (typeof message === 'string') {
            use({ data: message, isBase64: false });
        } else if (ArrayBuffer.isView(message)) {
            use(toBase64(new Uint8Array(message.buffer, message.byteOffset, message.byteLength)));
        } else {
            use(toBase64(new Uint8Array(message)));
        }
    };

    const toMessage = ({ data, isBase64 }, binaryType) => {
        if (!isBase64) {
            return data;
        }

        const { buffer } = Uint8Array.from(world.atob(data), (character) => character.charCodeAt(0));

        return binaryType === 'arraybuffer' ? buffer : new Blob([buffer]);
    };

    const states = { CONNECTING: 0, OPEN: 1, CLOSING: 2, CLOSED: 3 };

    class WebSocketMock extends EventTarget {
        bufferedAmount = 0;
        extensions = '';
        protocol = '';
        readyState = states.CONNECTING;
        #listeners = {};
        #id = generateId();
        #origin;
        #protocols;
        #server = null;
        #passesThrough = false;
        #buffered = [];
        #binaryType = 'blob';

        constructor(url, protocols) {
            super();
            this.url = new URL(url, world.document.baseURI).href.replace(/^http/, 'ws');
            this.#origin = new URL(this.url).origin;
            this.#protocols = protocols;
            sockets.set(this.#id, {
                connect: () => this.#connect(),
                passthrough: () => this.#passThrough(),
                ensureOpened: () => this.#server || this.#open(),
                sendToPage: ({ data }) => this.#sendToPage(toMessage(data, this.#binaryType)),
                sendToServer: ({ data }) => this.#sendToServer(toMessage(data, this.#binaryType)),
                closePage: (request) => this.#closePage(request),
                closeServer: (request) => this.#closeServer(request),
            });
            tell({ type: 'onCreate', id: this.#id, url: this.url, protocols: Array.isArray(protocols) ? protocols : protocols ? [protocols] : [] });
        }

        get binaryType() {
            return this.#binaryType;
        }

        set binaryType(type) {
            this.#binaryType = type;

            if (this.#server) {
                this.#server.binaryType = type;
            }
        }

        get onclose() {
            return this.#listeners.close ?? null;
        }

        set onclose(listener) {
            this.#listen('close', listener);
        }

        get onerror() {
            return this.#listeners.error ?? null;
        }

        set onerror(listener) {
            this.#listen('error', listener);
        }

        get onmessage() {
            return this.#listeners.message ?? null;
        }

        set onmessage(listener) {
            this.#listen('message', listener);
        }

        get onopen() {
            return this.#listeners.open ?? null;
        }

        set onopen(listener) {
            this.#listen('open', listener);
        }

        send(message) {
            if (this.readyState === states.CONNECTING) {
                throw new DOMException("Failed to execute 'send' on 'WebSocket': Still in CONNECTING state.");
            }

            if (this.readyState !== states.OPEN) {
                throw new DOMException('WebSocket is already in CLOSING or CLOSED state.');
            }

            if (!this.#passesThrough) {
                toData(message, (data) => tell({ type: 'onMessageFromPage', id: this.#id, data }));
            } else if (this.#server) {
                this.#sendToServer(message);
            }
        }

        close(code, reason) {
            if (code !== undefined && code !== 1000 && (code < 3000 || code > 4999)) {
                throw new DOMException(`Failed to execute 'close' on 'WebSocket': The close code must be either 1000, or between 3000 and 4999. ${code} is neither.`);
            }

            if (this.readyState < states.CLOSING) {
                this.readyState = states.CLOSING;
            }

            if (this.#passesThrough) {
                this.#closeServer({ code, reason, wasClean: true });
            } else {
                tell({ type: 'onClosePage', id: this.#id, code, reason, wasClean: true });
            }
        }

        #listen(type, listener) {
            if (this.#listeners[type]) {
                this.removeEventListener(type, this.#listeners[type]);
            }

            this.#listeners[type] = listener;

            if (listener) {
                this.addEventListener(type, listener);
            }
        }

        #sendToPage(message) {
            this.#open();

            if (this.readyState !== states.OPEN) {
                throw new DOMException('WebSocket is already in CLOSING or CLOSED state.');
            }

            this.dispatchEvent(new MessageEvent('message', { data: message, origin: this.#origin, cancelable: true }));
        }

        #sendToServer(message) {
            if (!this.#server) {
                throw new Error('Cannot send a message before connecting to the server');
            }

            if (this.#server.readyState === states.CONNECTING) {
                this.#buffered.push(message);
            } else {
                this.#server.send(message);
            }
        }

        #connect() {
            if (this.#server) {
                throw new Error('Can only connect to the server once');
            }

            const server = new NativeWebSocket(this.url, this.#protocols);
            this.#server = server;
            server.binaryType = this.#binaryType;
            server.onopen = () => {
                this.#buffered.forEach((message) => server.send(message));
                this.#buffered = [];
                this.#open();
            };
            server.onclose = ({ code, reason, wasClean }) => this.#onServerClose({ code, reason, wasClean });
            server.onmessage = ({ data }) => {
                if (this.#passesThrough) {
                    this.#sendToPage(data);
                } else {
                    toData(data, (message) => tell({ type: 'onMessageFromServer', id: this.#id, data: message }));
                }
            };
            server.onerror = () => this.dispatchEvent(new Event('error', { cancelable: true }));
        }

        // As if the page had the real one.
        #passThrough() {
            this.#passesThrough = true;
            this.#connect();
        }

        #closeServer({ code, reason, wasClean }) {
            if (!this.#server) {
                this.#onServerClose({ code, reason, wasClean });
            } else if (this.#server.readyState < states.CLOSING) {
                this.#server.close(code, reason);
            }
        }

        #closePage({ code, reason, wasClean }) {
            if (this.readyState === states.CLOSED) {
                return;
            }

            this.readyState = states.CLOSED;
            this.dispatchEvent(new CloseEvent('close', { code, reason, wasClean, cancelable: true }));
            this.#forget();

            if (this.#passesThrough) {
                this.#closeServer({ code, reason, wasClean });
            } else {
                tell({ type: 'onClosePage', id: this.#id, code, reason, wasClean });
            }
        }

        #open() {
            if (this.readyState !== states.CONNECTING) {
                return;
            }

            this.extensions = this.#server?.extensions || '';
            this.protocol = this.#server ? this.#server.protocol : [this.#protocols].flat()[0] || '';
            this.readyState = states.OPEN;
            this.dispatchEvent(new Event('open', { cancelable: true }));
        }

        #onServerClose({ code, reason, wasClean }) {
            if (this.#passesThrough) {
                this.#closePage({ code, reason, wasClean });
            } else {
                tell({ type: 'onCloseServer', id: this.#id, code, reason, wasClean });
            }

            if (this.#server) {
                Object.assign(this.#server, { onopen: null, onclose: null, onmessage: null, onerror: null });
                this.#server = null;
                this.#buffered = [];
            }

            this.#forget();
        }

        #forget() {
            if (this.readyState === states.CLOSED && !this.#server) {
                sockets.delete(this.#id);
            }
        }
    }

    for (const target of [WebSocketMock, WebSocketMock.prototype]) {
        for (const [name, value] of Object.entries(states)) {
            Object.defineProperty(target, name, { value, enumerable: true });
        }
    }

    world.__pwWebSocketDispatch = (request) => sockets.get(request.id)?.[request.type](request);
    world.WebSocket = class WebSocket extends WebSocketMock {};
}
