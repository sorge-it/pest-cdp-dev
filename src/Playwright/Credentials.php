<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Microsoft Corporation
// SPDX-FileCopyrightText: 2026 Stefan Sorge
// SPDX-License-Identifier: MIT AND Apache-2.0
// Changed: ported for CDP; see THIRD-PARTY-NOTICES.md.

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use OpenSSLAsymmetricKey;
use SorgeIt\PestPluginBrowserCdp\Cdp\Json;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The WebAuthn credentials of a context, as `Credentials` of Playwright: `webAuthn.js` takes the
 * place of `navigator.credentials` in each document, and PHP makes and signs, so each page and each
 * frame of the context has the same credentials, on any origin.
 *
 * @internal
 */
final class Credentials
{
    public const string BINDING_NAME = '__pwWebAuthnBinding';

    /** The start of the CBOR of a public key of P-256 for ES256: its type, algorithm, curve and `x`. */
    private const string COSE_X = "\xA5\x01\x02\x03\x26\x20\x01\x21\x58\x20";

    private const string COSE_Y = "\x22\x58\x20";

    /** The CBOR of an attestation of the format `none`, up to the one byte that is its length. */
    private const string ATTESTATION = "\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x58";

    private const int USER_PRESENT = 1;

    private const int USER_VERIFIED = 4;

    private const int ATTESTED_CREDENTIAL_DATA = 64;

    /** @var array<array-key, array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: int, resident: bool}> */
    private array $registry = [];

    /** Null until `inject()`. */
    private ?PageScript $script = null;

    public function __construct(private readonly Context $context) {}

    /**
     * As `create()`: an id and a user handle of 16 random bytes unless given, a sign count in its
     * range, and a new pair of keys unless both are given.
     *
     * @param  array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: ?int}  $credential
     * @return array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: int}
     */
    public function create(array $credential): array
    {
        $signCount = $credential['signCount'] ?? 0;

        if ($signCount < 0 || $signCount > 0xFFFF_FFFF) {
            throw new BrowserException(sprintf('signCount must be between 0 and 4294967295, got %d', $signCount));
        }

        [$privateKey, $publicKey] = $credential['privateKey'] !== '' && $credential['publicKey'] !== '' ? [$credential['privateKey'], $credential['publicKey']] : $this->keyPair();
        $random = static fn (string $given): string => $given !== '' ? $given : self::encode(random_bytes(16));
        $id = $random($credential['id']);
        $created = ['id' => $id, 'rpId' => $credential['rpId'], 'userHandle' => $random($credential['userHandle']), 'privateKey' => $privateKey, 'publicKey' => $publicKey, 'signCount' => $signCount];
        $this->registry[$id] = [...$created, 'resident' => true];

        return $created;
    }

    public function delete(string $id): void
    {
        unset($this->registry[$id]);
    }

    /** Forgets each credential; the documents that ask for one keep asking. */
    public function clear(): void
    {
        $this->registry = [];
    }

    /** Forgets each credential, and a later document asks the browser again. */
    public function dispose(): void
    {
        $this->clear();
        $this->script?->dispose();
        $this->script = null;
    }

    /**
     * The credentials of the party and of the id, unless null or empty.
     *
     * @return list<array{id: string, rpId: string, userHandle: string, privateKey: string, publicKey: string, signCount: int}>
     */
    public function get(?string $rpId = null, ?string $id = null): array
    {
        $found = [];

        foreach ($this->registry as $credential) {
            unset($credential['resident']);

            if (in_array($rpId, [null, '', $credential['rpId']], true) && in_array($id, [null, '', $credential['id']], true)) {
                $found[] = $credential;
            }
        }

        return $found;
    }

    /** From here on, each open document and each later one asks these credentials. */
    public function inject(): void
    {
        if ($this->script instanceof PageScript) {
            return;
        }

        $script = sprintf('(%s)(globalThis);', trim((string) file_get_contents(__DIR__.'/webAuthn.js')));
        $this->context->addBinding(self::BINDING_NAME);
        $added = $this->context->addPageScript($script);
        // As Playwright: a page whose own code breaks the script goes on without it.
        $this->context->evaluateInFrames($script, throw: false);

        $this->script = $added;
    }

    /**
     * The script that gives `webAuthn.js` the answer to its request.
     *
     * @param  string  $payload  of the binding
     */
    public function answer(string $payload): ?string
    {
        $call = json_decode(Json::wellFormed($payload), true);

        // Page code can call the binding too: a call that is not a request is dropped.
        if (! is_array($call) || ! is_int($call['id'] ?? null) || ! is_array($call['request'] ?? null)) {
            return null;
        }

        try {
            $request = $call['request'];
            $result = Validator::enum($request['type'] ?? null, 'type', ['create', 'get']) === 'create' ? $this->register($request) : $this->assert($request);
        } catch (BrowserException $browserException) {
            $result = ['ok' => false, 'name' => 'NotAllowedError', 'message' => $browserException->getMessage()];
        }

        return sprintf('globalThis.__pwWebAuthnAnswer(%d, %s)', $call['id'], json_encode($result, JSON_THROW_ON_ERROR));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * As `_handleCreate()`.
     *
     * @param  array<array-key, mixed>  $request
     * @return array<string, string|bool>
     */
    private function register(array $request): array
    {
        $origin = Validator::required($request, 'origin', '', 'string', Validator::string(...));
        $rpId = $this->party($request, $origin);

        foreach ($this->ids($request, 'excludeCredentials') as $excluded) {
            if (isset($this->registry[$excluded])) {
                return ['ok' => false, 'name' => 'InvalidStateError', 'message' => 'Credential excluded'];
            }
        }

        [$privateKey, $publicKey] = $this->keyPair();
        $credentialId = random_bytes(16);
        $id = self::encode($credentialId);
        $this->registry[$id] = [
            'id' => $id,
            'rpId' => $rpId,
            'userHandle' => Validator::required($request, 'userHandle', '', 'string', Validator::string(...)),
            'privateKey' => $privateKey,
            'publicKey' => $publicKey,
            'signCount' => 0,
            'resident' => in_array($request['residentKey'] ?? null, ['required', 'preferred'], true),
        ];
        // The public key ends with the point: 32 bytes of `x`, then 32 of `y`.
        $point = substr($this->decode($publicKey), -64);
        $attested = str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.self::COSE_X.substr($point, 0, 32).self::COSE_Y.substr($point, 32);
        $data = $this->authenticatorData($rpId, self::USER_PRESENT | self::USER_VERIFIED | self::ATTESTED_CREDENTIAL_DATA, 0).$attested;

        return [
            'ok' => true,
            'id' => $id,
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $request, $origin)),
            'attestationObject' => self::encode(self::ATTESTATION.pack('C', strlen($data)).$data),
            'authenticatorData' => self::encode($data),
            'publicKey' => $publicKey,
        ];
    }

    /**
     * As `_handleGet()`: the first allowed credential of the party, or its first one that is
     * resident when the request allows any.
     *
     * @param  array<array-key, mixed>  $request
     * @return array<string, string|bool>
     */
    private function assert(array $request): array
    {
        $origin = Validator::required($request, 'origin', '', 'string', Validator::string(...));
        $rpId = $this->party($request, $origin);
        $allowed = $this->ids($request, 'allowCredentials');
        $candidates = $allowed === []
            ? array_filter($this->registry, static fn (array $credential): bool => $credential['resident'])
            : array_filter(array_map(fn (string $id): ?array => $this->registry[$id] ?? null, $allowed));
        $credential = array_find($candidates, static fn (array $candidate): bool => $candidate['rpId'] === $rpId) ?? throw new BrowserException('No matching credential');
        $signCount = ++$this->registry[$credential['id']]['signCount'];
        $clientData = $this->clientData('webauthn.get', $request, $origin);
        $data = $this->authenticatorData($rpId, self::USER_PRESENT | self::USER_VERIFIED, $signCount);
        $key = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\n".chunk_split(base64_encode($this->decode($credential['privateKey'])), 64, "\n").'-----END PRIVATE KEY-----');

        if (! $key instanceof OpenSSLAsymmetricKey) {
            throw new BrowserException('The private key of the credential is not a key in PKCS #8.');
        }

        openssl_sign($data.hash('sha256', $clientData, true), $signature, $key, OPENSSL_ALGO_SHA256);
        assert(is_string($signature));

        return [
            'ok' => true,
            'id' => $credential['id'],
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($data),
            'signature' => self::encode($signature),
            'userHandle' => $credential['userHandle'],
        ];
    }

    /**
     * The id of the party, or the host of the origin.
     *
     * @param  array<array-key, mixed>  $request
     */
    private function party(array $request, string $origin): string
    {
        $rpId = $request['rpId'] ?? null;
        $host = parse_url($origin, PHP_URL_HOST);

        return match (true) {
            is_string($rpId) && $rpId !== '' => $rpId,
            is_string($host) => $host,
            default => throw new BrowserException('Invalid URL'),
        };
    }

    /**
     * @param  array<array-key, mixed>  $request
     * @return list<string>
     */
    private function ids(array $request, string $key): array
    {
        return Validator::optional($request, $key, '', static fn (mixed $list, string $path): array => Validator::array($list, $path, static fn (mixed $descriptor, string $at): string => Validator::required(Validator::object($descriptor, $at), 'id', $at, 'string', Validator::string(...)))) ?? [];
    }

    /** @param  array<array-key, mixed>  $request */
    private function clientData(string $type, array $request, string $origin): string
    {
        return json_encode(['type' => $type, 'challenge' => $request['challenge'] ?? '', 'origin' => $origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function authenticatorData(string $rpId, int $flags, int $signCount): string
    {
        return hash('sha256', $rpId, true).pack('CN', $flags, $signCount);
    }

    /**
     * A new pair of keys of P-256 in base64url: the private key in PKCS #8, the public key in SPKI.
     *
     * @return array{string, string}
     */
    private function keyPair(): array
    {
        // A build of PHP can name a configuration of OpenSSL that the machine does not have.
        $options = ['config' => '/dev/null', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = openssl_pkey_new($options);
        assert($key instanceof OpenSSLAsymmetricKey);
        openssl_pkey_export($key, $private, options: $options);
        assert(is_string($private));
        $details = openssl_pkey_get_details($key);
        assert(is_array($details) && is_string($details['key'] ?? null));
        $der = static fn (string $pem): string => self::encode(base64_decode((string) preg_replace('/^-.*$/m', '', $pem)));

        return [$der($private), $der($details['key'])];
    }

    private function decode(string $base64url): string
    {
        return base64_decode(strtr($base64url, '-_', '+/'));
    }
}
