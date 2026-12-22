<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

/**
 * Encrypts and authenticates stored Redsys merchant-initiated transaction (MIT)
 * credentials using AES-256-GCM with an encryption key derived from WordPress
 * `wp_salt('auth')`.
 *
 * Operational note: rotating `AUTH_KEY` or `AUTH_SALT` in `wp-config.php`
 * changes the derived encryption key, invalidating all previously sealed stored
 * credentials and preventing automatic MIT renewals until affected subscriptions
 * are re-tokenized.
 */
final class RedsysStoredCredentialProtector
{
    public const VERSION = 2;

    private const CIPHER = 'aes-256-gcm';
    private const LEGACY_VERSION = 1;
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    /**
     * @param array<string, mixed> $data
     */
    public function looksProtected(array $data): bool
    {
        return isset(
            $data['redsys_protected_version'],
            $data['redsys_cipher'],
            $data['redsys_iv'],
            $data['redsys_tag'],
            $data['redsys_payload']
        );
    }

    /**
     * @param array<string, mixed> $binding
     * @return array<string, int|string>
     */
    public function seal(RedsysStoredCredential $credential, array $binding = []): array
    {
        $payload = wp_json_encode($credential->toPlainArray(), JSON_THROW_ON_ERROR);

        if (!is_string($payload)) {
            throw new \RuntimeException('Failed to encode Redsys stored credential payload.');
        }

        $bindingHash = $this->bindingHash($binding);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $payload,
            self::CIPHER,
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->aad($bindingHash),
            self::TAG_LENGTH
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new \RuntimeException('Failed to protect Redsys stored credential.');
        }

        $protected = [
            'redsys_protected_version' => self::VERSION,
            'redsys_cipher' => self::CIPHER,
            'redsys_iv' => base64_encode($iv),
            'redsys_tag' => base64_encode($tag),
            'redsys_payload' => base64_encode($ciphertext),
        ];

        if ($bindingHash !== '') {
            $protected['redsys_binding_hash'] = $bindingHash;
        }

        return $protected;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $expectedBinding
     */
    public function open(array $data, array $expectedBinding = []): RedsysStoredCredential
    {
        if (!$this->looksProtected($data)) {
            throw new \InvalidArgumentException('Stored Redsys credential payload is not protected.');
        }

        $rawVersion = $data['redsys_protected_version'] ?? null;
        if (!is_int($rawVersion) && (!is_string($rawVersion) || !ctype_digit($rawVersion))) {
            throw new \InvalidArgumentException('Unsupported Redsys credential payload version.');
        }

        $version = (int) $rawVersion;
        if (!in_array($version, [self::LEGACY_VERSION, self::VERSION], true)) {
            throw new \InvalidArgumentException('Unsupported Redsys credential payload version.');
        }

        if (
            !is_string($data['redsys_cipher'])
            || !is_string($data['redsys_iv'])
            || !is_string($data['redsys_tag'])
            || !is_string($data['redsys_payload'])
        ) {
            throw new \InvalidArgumentException('Stored Redsys credential payload is malformed.');
        }

        $cipher = trim($data['redsys_cipher']);
        if ($cipher !== self::CIPHER) {
            throw new \InvalidArgumentException('Unsupported Redsys credential cipher.');
        }

        $iv = base64_decode($data['redsys_iv'], true);
        $tag = base64_decode($data['redsys_tag'], true);
        $ciphertext = base64_decode($data['redsys_payload'], true);

        if (
            !is_string($iv)
            || !is_string($tag)
            || !is_string($ciphertext)
            || strlen($iv) !== self::IV_LENGTH
            || strlen($tag) !== self::TAG_LENGTH
            || $ciphertext === ''
        ) {
            throw new \InvalidArgumentException('Stored Redsys credential payload is malformed.');
        }

        $bindingHash = is_scalar($data['redsys_binding_hash'] ?? null)
            ? trim((string) $data['redsys_binding_hash'])
            : '';
        $expectedBindingHash = $this->bindingHash($expectedBinding);

        if ($expectedBindingHash !== '') {
            if ($bindingHash === '') {
                throw new \InvalidArgumentException('Stored Redsys credential is not bound to the expected context.');
            }

            if (!hash_equals($bindingHash, $expectedBindingHash)) {
                throw new \InvalidArgumentException('Stored Redsys credential binding does not match the expected context.');
            }
        }

        $decrypted = openssl_decrypt(
            $ciphertext,
            $cipher,
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->aad($bindingHash)
        );

        if ($decrypted === false) {
            throw new \RuntimeException('Failed to open Redsys stored credential.');
        }

        try {
            $payload = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new \RuntimeException('Stored Redsys credential payload is not valid JSON.', 0, $exception);
        }

        if (!is_array($payload)) {
            throw new \RuntimeException('Stored Redsys credential payload did not decode to an array.');
        }

        return RedsysStoredCredential::fromPlainArray($payload);
    }

    private function encryptionKey(): string
    {
        if (!function_exists('wp_salt')) {
            throw new \RuntimeException('WordPress salts are required to protect Redsys stored credentials.');
        }

        $salt = trim((string) wp_salt('auth'));

        if ($salt === '') {
            throw new \RuntimeException('WordPress auth salt is empty. Cannot protect Redsys stored credentials.');
        }

        return hash('sha256', 'fchub-redsys-stored-credential|' . $salt, true);
    }

    /**
     * @param array<string, mixed> $binding
     */
    private function bindingHash(array $binding): string
    {
        $normalized = [];

        foreach ($binding as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                throw new \InvalidArgumentException('Redsys stored credential binding values must be scalar.');
            }

            $key = trim((string) $key);
            $value = trim((string) ($value ?? ''));

            if ($key === '' || $value === '') {
                continue;
            }

            $normalized[$key] = $value;
        }

        if ($normalized === []) {
            return '';
        }

        ksort($normalized);

        $encoded = wp_json_encode($normalized, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('Failed to encode Redsys stored credential binding.');
        }

        return hash('sha256', $encoded);
    }

    private function aad(string $bindingHash): string
    {
        return $bindingHash === '' ? '' : 'fchub-redsys-stored-credential-binding|' . $bindingHash;
    }
}
