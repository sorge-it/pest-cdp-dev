// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported to JavaScript, with an answer that PHP sends; see THIRD-PARTY-NOTICES.md.

// `inject()` of `webAuthn.ts`: `navigator.credentials` of the document asks `Credentials` of PHP for
// each public key, through the binding.
(world) => {
    if (world.__pwWebAuthnInstalled) {
        return;
    }

    world.__pwWebAuthnInstalled = true;
    const send = world.__pwWebAuthnBinding;

    if (!send || !world.navigator) {
        return;
    }

    if (!world.navigator.credentials) {
        Object.defineProperty(world.navigator, 'credentials', {
            value: { create: async () => null, get: async () => null },
            writable: true,
            configurable: true,
        });
    }

    // A binding of CDP takes a string and gives nothing back, so PHP calls `__pwWebAuthnAnswer`.
    const calls = new Map();
    let last = 0;
    const binding = (request) =>
        new Promise((resolve) => {
            calls.set(++last, resolve);
            send(JSON.stringify({ id: last, request }));
        });
    Object.defineProperty(world, '__pwWebAuthnAnswer', {
        value: (id, result) => {
            calls.get(id)?.(result);
            calls.delete(id);
        },
    });

    const toBuffer = (source) => {
        if (!source) {
            return new ArrayBuffer(0);
        }

        if (source instanceof ArrayBuffer) {
            return source;
        }

        const bytes = new Uint8Array(source.byteLength);
        bytes.set(new Uint8Array(source.buffer, source.byteOffset, source.byteLength));

        return bytes.buffer;
    };

    const toBase64Url = (source) => {
        let binary = '';

        for (const byte of new Uint8Array(toBuffer(source))) {
            binary += String.fromCharCode(byte);
        }

        return world.btoa(binary).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
    };

    const fromBase64Url = (text) =>
        Uint8Array.from(world.atob(text.replaceAll('-', '+').replaceAll('_', '/')), (character) => character.charCodeAt(0)).buffer;

    const defineReadonly = (target, properties) => {
        for (const [name, value] of Object.entries(properties)) {
            Object.defineProperty(target, name, { value, enumerable: true, configurable: true });
        }
    };

    // The classes exist on a secure origin only.
    const instance = (name) => Object.create(world[name]?.prototype || Object.prototype);

    const publicKeyCredential = (id, response, responseToJSON) => {
        const credential = instance('PublicKeyCredential');
        defineReadonly(credential, { id, rawId: fromBase64Url(id), type: 'public-key', authenticatorAttachment: 'platform', response });
        credential.getClientExtensionResults = () => ({});
        credential.toJSON = () => ({
            id,
            rawId: id,
            response: responseToJSON(),
            authenticatorAttachment: 'platform',
            clientExtensionResults: {},
            type: 'public-key',
        });

        return credential;
    };

    const ask = async (request) => {
        const result = await binding(request);

        if (!result.ok) {
            throw new world.DOMException(result.message, result.name);
        }

        return result;
    };

    const descriptors = (list) => (list || []).map((descriptor) => ({ type: descriptor.type, id: toBase64Url(descriptor.id) }));
    const originalCreate = world.navigator.credentials.create.bind(world.navigator.credentials);
    const originalGet = world.navigator.credentials.get.bind(world.navigator.credentials);

    world.navigator.credentials.create = async (options) => {
        const publicKey = options?.publicKey;

        if (!publicKey) {
            return originalCreate(options);
        }

        const result = await ask({
            type: 'create',
            origin: world.location.origin,
            challenge: toBase64Url(publicKey.challenge),
            rpId: publicKey.rp?.id,
            userHandle: toBase64Url(publicKey.user?.id),
            excludeCredentials: descriptors(publicKey.excludeCredentials),
            residentKey: publicKey.authenticatorSelection?.residentKey,
        });
        const response = instance('AuthenticatorAttestationResponse');
        const authenticatorData = fromBase64Url(result.authenticatorData);
        const key = fromBase64Url(result.publicKey);
        defineReadonly(response, {
            clientDataJSON: fromBase64Url(result.clientDataJSON),
            attestationObject: fromBase64Url(result.attestationObject),
        });
        response.getTransports = () => ['internal'];
        response.getAuthenticatorData = () => authenticatorData;
        response.getPublicKey = () => key;
        response.getPublicKeyAlgorithm = () => -7;

        return publicKeyCredential(result.id, response, () => ({
            clientDataJSON: result.clientDataJSON,
            authenticatorData: result.authenticatorData,
            transports: response.getTransports(),
            publicKey: result.publicKey,
            publicKeyAlgorithm: response.getPublicKeyAlgorithm(),
            attestationObject: result.attestationObject,
        }));
    };

    world.navigator.credentials.get = async (options) => {
        const publicKey = options?.publicKey;

        if (!publicKey) {
            return originalGet(options);
        }

        const result = await ask({
            type: 'get',
            origin: world.location.origin,
            challenge: toBase64Url(publicKey.challenge),
            rpId: publicKey.rpId,
            allowCredentials: descriptors(publicKey.allowCredentials),
        });
        const response = instance('AuthenticatorAssertionResponse');
        defineReadonly(response, {
            clientDataJSON: fromBase64Url(result.clientDataJSON),
            authenticatorData: fromBase64Url(result.authenticatorData),
            signature: fromBase64Url(result.signature),
            userHandle: result.userHandle ? fromBase64Url(result.userHandle) : null,
        });

        return publicKeyCredential(result.id, response, () => ({
            clientDataJSON: result.clientDataJSON,
            authenticatorData: result.authenticatorData,
            signature: result.signature,
            ...(result.userHandle ? { userHandle: result.userHandle } : {}),
        }));
    };

    if (world.PublicKeyCredential) {
        world.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable = async () => true;
        world.PublicKeyCredential.isConditionalMediationAvailable = async () => true;
    }
}
