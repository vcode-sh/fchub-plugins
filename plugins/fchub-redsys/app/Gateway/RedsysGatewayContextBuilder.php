<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysGatewayContextBuilder
{
    /**
     * @return array<string, string>
     */
    public function buildCheckoutContext(
        string $orderReference,
        string $mode,
        string $merchantCode,
        string $terminal,
        ?string $signatureKey = null
    ): array {
        $context = [
            'order_reference' => strtoupper(trim($orderReference)),
            'payment_mode' => strtolower(trim($mode)),
            'merchant_code' => trim($merchantCode),
            'terminal' => trim($terminal),
        ];

        $signatureKeyFingerprint = $this->signatureKeyFingerprint($signatureKey);
        if ($signatureKeyFingerprint !== '') {
            $context['signature_key_fingerprint'] = $signatureKeyFingerprint;
        }

        return $context;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    public function buildNotificationContext(
        array $payload,
        string $mode,
        string $receivedAt,
        ?string $signatureKey = null
    ): array {
        $context = [
            'order_reference' => strtoupper($this->read($payload, ['Ds_Order', 'DS_ORDER', 'DS_MERCHANT_ORDER'])),
            'payment_mode' => strtolower(trim($mode)),
            'merchant_code' => $this->read($payload, ['Ds_MerchantCode', 'DS_MERCHANTCODE']),
            'terminal' => $this->read($payload, ['Ds_Terminal', 'DS_TERMINAL']),
            'response_code' => $this->read($payload, ['Ds_Response', 'DS_RESPONSE']),
            'processed_pay_method' => $this->read($payload, ['Ds_ProcessedPayMethod', 'DS_PROCESSEDPAYMETHOD']),
            'transaction_type' => $this->read($payload, ['Ds_TransactionType', 'DS_TRANSACTIONTYPE']),
            'secure_payment' => $this->read($payload, ['Ds_SecurePayment', 'DS_SECUREPAYMENT']),
            'gateway_date' => $this->normalizeDate($this->readRaw($payload, ['Ds_Date', 'DS_DATE'])),
            'gateway_time' => $this->normalizeTime($this->readRaw($payload, ['Ds_Hour', 'DS_HOUR'])),
            'language' => $this->read($payload, ['Ds_Language', 'DS_LANGUAGE', 'Ds_ConsumerLanguage', 'DS_CONSUMERLANGUAGE']),
            'card_country' => $this->read($payload, ['Ds_Card_Country', 'DS_CARD_COUNTRY']),
            'card_brand' => $this->read($payload, ['Ds_Card_Brand', 'DS_CARD_BRAND']),
            'card_type' => $this->read($payload, ['Ds_Card_Type', 'DS_CARD_TYPE']),
            'card_typology' => $this->read($payload, ['Ds_Card_Typology', 'DS_CARD_TYPOLOGY']),
            'card_number_masked' => $this->maskCardNumber(
                $this->read($payload, ['Ds_Card_Number', 'DS_CARD_NUMBER', 'Ds_CardNumber', 'DS_CARDNUMBER'])
            ),
            'card_last4' => $this->resolveCardLast4($payload),
            'notification_received_at' => trim($receivedAt),
        ];

        $signatureKeyFingerprint = $this->signatureKeyFingerprint($signatureKey);
        if ($signatureKeyFingerprint !== '') {
            $context['signature_key_fingerprint'] = $signatureKeyFingerprint;
        }

        return array_filter(
            $context,
            static fn (string $value): bool => $value !== ''
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function read(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];
            if (!is_scalar($value) && $value !== null) {
                continue;
            }

            return sanitize_text_field((string) ($value ?? ''));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveCardLast4(array $payload): string
    {
        $explicitLast4 = $this->read($payload, ['Ds_Card_Last4', 'DS_CARD_LAST4']);
        if ($explicitLast4 !== '') {
            $digits = preg_replace('/\D+/', '', $explicitLast4) ?: '';

            return strlen($digits) > 4 ? substr($digits, -4) : $digits;
        }

        $maskedNumber = $this->read($payload, ['Ds_Card_Number', 'DS_CARD_NUMBER', 'Ds_CardNumber', 'DS_CARDNUMBER']);
        if ($maskedNumber === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $maskedNumber) ?: '';

        return strlen($digits) >= 4 ? substr($digits, -4) : '';
    }

    private function maskCardNumber(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $value) ?: '';
        if (strlen($digits) < 4) {
            return '';
        }

        return str_repeat('*', 12) . substr($digits, -4);
    }

    private function signatureKeyFingerprint(?string $signatureKey): string
    {
        $signatureKey = trim((string) $signatureKey);

        return $signatureKey === '' ? '' : hash('sha256', $signatureKey);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readRaw(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];
            if (!is_scalar($value) && $value !== null) {
                continue;
            }

            return trim((string) ($value ?? ''));
        }

        return '';
    }

    private function normalizeDate(string $value): string
    {
        $value = sanitize_text_field(rawurldecode(trim($value)));
        if ($value === '') {
            return '';
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches) === 1) {
            return $matches[3] . '-' . $matches[2] . '-' . $matches[1];
        }

        if (preg_match('/^\d{8}$/', $value) === 1) {
            return substr($value, 4, 4) . '-' . substr($value, 2, 2) . '-' . substr($value, 0, 2);
        }

        return $value;
    }

    private function normalizeTime(string $value): string
    {
        $value = sanitize_text_field(rawurldecode(trim($value)));
        if ($value === '') {
            return '';
        }

        if (preg_match('/^\d{4}$/', $value) === 1) {
            return substr($value, 0, 2) . ':' . substr($value, 2, 2);
        }

        if (preg_match('/^\d{6}$/', $value) === 1) {
            return substr($value, 0, 2) . ':' . substr($value, 2, 2) . ':' . substr($value, 4, 2);
        }

        return $value;
    }
}
