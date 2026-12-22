<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysReceiptRequestClassifier
{
    /**
     * @param array<string, mixed> $query
     */
    public function isReceiptRequest(array $query): bool
    {
        return sanitize_text_field((string) ($query['method'] ?? '')) === Constants::GATEWAY_SLUG
            && $this->requestedHash($query) !== '';
    }

    /**
     * @param array<string, mixed> $query
     */
    public function requestedHash(array $query): string
    {
        return sanitize_text_field((string) ($query['trx_hash'] ?? ''));
    }

    /**
     * @param array<string, mixed> $query
     */
    public function hasSignedReturnParameters(array $query): bool
    {
        foreach (['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'] as $field) {
            if (!isset($query[$field]) || $query[$field] === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function hasTransientReturnParameters(array $query): bool
    {
        foreach (array_keys($query) as $key) {
            if ($this->isTransientReturnQueryKey((string) $key)) {
                return true;
            }
        }

        return false;
    }

    public function isTransientReturnQueryKey(string $key): bool
    {
        return $key === 'fct_redirect'
            || str_starts_with($key, 'Ds_')
            || str_starts_with($key, 'DS_');
    }
}
