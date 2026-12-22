<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysNotificationSnapshotBuilder
{
    /** @var array<string, string> */
    private const ALLOWED_KEYS = [
        'DS_DATE' => 'Ds_Date',
        'DS_HOUR' => 'Ds_Hour',
        'DS_ORDER' => 'Ds_Order',
        'DS_RESPONSE' => 'Ds_Response',
        'DS_AMOUNT' => 'Ds_Amount',
        'DS_CURRENCY' => 'Ds_Currency',
        'DS_MERCHANTCODE' => 'Ds_MerchantCode',
        'DS_TERMINAL' => 'Ds_Terminal',
        'DS_AUTHORISATIONCODE' => 'Ds_AuthorisationCode',
        'DS_PROCESSEDPAYMETHOD' => 'Ds_ProcessedPayMethod',
        'DS_TRANSACTIONTYPE' => 'Ds_TransactionType',
        'DS_SECUREPAYMENT' => 'Ds_SecurePayment',
        'DS_LANGUAGE' => 'Ds_Language',
        'DS_CONSUMERLANGUAGE' => 'Ds_Language',
        'DS_CARD_COUNTRY' => 'Ds_Card_Country',
        'DS_CARD_BRAND' => 'Ds_Card_Brand',
        'DS_CARD_TYPE' => 'Ds_Card_Type',
        'DS_CARD_TYPOLOGY' => 'Ds_Card_Typology',
        'DS_MERCHANT_IDENTIFIER' => 'Ds_Merchant_Identifier',
        'DS_MERCHANT_COF_TXNID' => 'Ds_Merchant_Cof_Txnid',
        'DS_EXPIRYDATE' => 'Ds_ExpiryDate',
        'DS_EXPIRY_DATE' => 'Ds_ExpiryDate',
        'DS_CARD_LAST4' => 'Ds_Card_Last4',
        'DS_CARD_NUMBER' => 'Ds_Card_Number',
        'DS_CARD_PAN' => 'Ds_Card_Number',
        'DS_PAN' => 'Ds_Card_Number',
    ];

    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'DS_AUTHORISATIONCODE',
        'DS_MERCHANT_IDENTIFIER',
        'DS_MERCHANT_COF_TXNID',
        'DS_EXPIRYDATE',
        'DS_EXPIRY_DATE',
        'DS_CARD_LAST4',
        'DS_CARD_NUMBER',
        'DS_CARD_PAN',
        'DS_PAN',
        'DS_CVV2',
    ];

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function build(array $payload): array
    {
        $snapshot = [];

        foreach ($payload as $key => $value) {
            if (!is_string($key) || (!is_scalar($value) && $value !== null)) {
                continue;
            }

            $canonicalKey = $this->canonicalKey($key);
            if ($canonicalKey === null) {
                continue;
            }

            $rawValue = (string) ($value ?? '');
            if ($canonicalKey === 'Ds_Date' || $canonicalKey === 'Ds_Hour') {
                $rawValue = rawurldecode($rawValue);
            }

            $sanitizedValue = sanitize_text_field($rawValue);
            $snapshot[$canonicalKey] = $this->maskValue($canonicalKey, $sanitizedValue);
        }

        return $snapshot;
    }

    private function canonicalKey(string $key): ?string
    {
        $normalized = strtoupper(trim($key));

        return self::ALLOWED_KEYS[$normalized] ?? null;
    }

    private function maskValue(string $key, string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (!in_array(strtoupper($key), self::SENSITIVE_KEYS, true)) {
            return $value;
        }

        if (strtoupper($key) === 'DS_AUTHORISATIONCODE') {
            return str_repeat('*', strlen($value));
        }

        if (strlen($value) <= 4) {
            return str_repeat('*', strlen($value));
        }

        return str_repeat('*', strlen($value) - 4) . substr($value, -4);
    }
}
