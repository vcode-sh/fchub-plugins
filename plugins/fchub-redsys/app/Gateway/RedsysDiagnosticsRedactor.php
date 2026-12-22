<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysDiagnosticsRedactor
{
    private const REDACTED = '[redacted]';

    /** @var list<string> */
    private const FULLY_REDACTED_KEYS = [
        'DSMERCHANTPARAMETERS',
        'MERCHANTPARAMETERS',
        'DSSIGNATURE',
        'SIGNATURE',
        'TESTSIGNATUREKEY',
        'LIVESIGNATUREKEY',
        'SIGNATUREKEY',
        'DSMERCHANTIDENTIFIER',
        'MERCHANTIDENTIFIER',
        'REDSYSMERCHANTIDENTIFIER',
        'DSMERCHANTCOFTXNID',
        'MERCHANTCOFTXNID',
        'REDSYSCOFTXNID',
        'COFTXNID',
        'REDSYSSTOREDCREDENTIAL',
        'STOREDCREDENTIAL',
        'DSAUTHORISATIONCODE',
        'AUTHORISATIONCODE',
        'REDSYSAUTHORISATIONCODE',
        'DSCVV2',
        'CVV',
        'CVV2',
        'CVC',
    ];

    /** @var list<string> */
    private const GENERIC_SECRET_KEY_FRAGMENTS = [
        'SECRET',
        'PASSWORD',
        'PASSPHRASE',
        'TOKEN',
        'APIKEY',
        'ACCESSKEY',
        'PRIVATEKEY',
        'AUTHORIZATION',
        'AUTHORISATION',
    ];

    /** @var list<string> */
    private const CARD_LIKE_KEYS = [
        'DSCARDNUMBER',
        'DSCARDPAN',
        'DSPAN',
        'CARDNUMBER',
        'CARDPAN',
        'PAN',
        'DSEXPIRYDATE',
        'EXPIRYDATE',
    ];

    /**
     * @return mixed
     */
    public function redact(mixed $value, ?string $fieldName = null): mixed
    {
        if ($this->shouldFullyRedact($fieldName)) {
            return self::REDACTED;
        }

        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $key => $item) {
                $redacted[$key] = $this->redact($item, is_string($key) ? $key : $fieldName);
            }

            return $redacted;
        }

        if (is_object($value)) {
            if ($value instanceof \JsonSerializable) {
                return $this->redact($value->jsonSerialize(), $fieldName);
            }

            if ($value instanceof \Stringable) {
                return $this->redactText((string) $value, $fieldName);
            }

            $properties = get_object_vars($value);
            if ($properties === []) {
                return '[object:' . $value::class . ']';
            }

            $redacted = $this->redact($properties, $fieldName);
            if (is_array($redacted)) {
                $redacted['__class'] = $value::class;
            }

            return $redacted;
        }

        if (is_string($value)) {
            return $this->redactText($value, $fieldName);
        }

        return $value;
    }

    public function redactText(string $value, ?string $fieldName = null): string
    {
        if ($value === '') {
            return '';
        }

        if ($this->shouldFullyRedact($fieldName)) {
            return self::REDACTED;
        }

        if ($this->shouldMaskCardLikeValue($fieldName, $value)) {
            return $this->maskValue($value);
        }

        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $encoded = wp_json_encode(
                $this->redact($decoded),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );

            if ($encoded !== false) {
                return $encoded;
            }
        }

        $value = $this->redactLabelledSecrets($value);

        return $this->maskCardLikeSequences($value);
    }

    private function shouldFullyRedact(?string $fieldName): bool
    {
        $normalised = $this->normaliseKey($fieldName);
        if ($normalised === '') {
            return false;
        }

        if (in_array($normalised, self::FULLY_REDACTED_KEYS, true)) {
            return true;
        }

        foreach (self::GENERIC_SECRET_KEY_FRAGMENTS as $fragment) {
            if (str_contains($normalised, $fragment)) {
                return true;
            }
        }

        return false;
    }

    private function shouldMaskCardLikeValue(?string $fieldName, string $value): bool
    {
        $normalised = $this->normaliseKey($fieldName);
        if ($normalised !== '' && in_array($normalised, self::CARD_LIKE_KEYS, true)) {
            return true;
        }

        if (!preg_match('/^\s*(?:\d[ -]?){13,19}\s*$/', $value)) {
            return false;
        }

        $digitsOnly = preg_replace('/\D+/', '', $value);

        return is_string($digitsOnly) && strlen($digitsOnly) >= 13 && strlen($digitsOnly) <= 19;
    }

    private function redactLabelledSecrets(string $value): string
    {
        $pattern = '/(["\']?(?:ds_merchantparameters|merchant_parameters|merchantParameters|ds_signature|'
            . 'signature_key|signatureKey|test_signature_key|live_signature_key|signature|'
            . 'ds_merchant_identifier|redsys_merchant_identifier|merchant_identifier|merchantIdentifier|'
            . 'ds_merchant_cof_txnid|redsys_cof_txnid|cof_txnid|cofTxnid|'
            . 'ds_authorisationcode|redsys_authorisation_code|authorisation_code|authorisationCode|'
            . 'ds_cvv2|cvv2|cvv|cvc|'
            . 'api[_-]?key|token|secret|password|authorization|authorisation|private[_-]?key)["\']?\s*(?:=>|=|:)\s*)'
            . '(?:"[^"]*"|\'[^\']*\'|[^\s,}\]&]+)/i';

        return (string) preg_replace_callback(
            $pattern,
            static function (array $matches): string {
                $prefix = $matches[1];

                return $prefix . self::REDACTED;
            },
            $value
        );
    }

    private function maskCardLikeSequences(string $value): string
    {
        return (string) preg_replace_callback(
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/',
            fn (array $matches): string => $this->maskValue((string) $matches[0]),
            $value
        );
    }

    private function maskValue(string $value): string
    {
        $digitsOnly = preg_replace('/\D+/', '', $value);
        $length = is_string($digitsOnly) ? strlen($digitsOnly) : 0;

        if ($length === 0) {
            $length = strlen($value);

            return $length <= 4
                ? str_repeat('*', $length)
                : str_repeat('*', $length - 4) . substr($value, -4);
        }

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4) . substr($digitsOnly, -4);
    }

    private function normaliseKey(?string $fieldName): string
    {
        if ($fieldName === null || $fieldName === '') {
            return '';
        }

        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($fieldName));
    }
}
