<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Helpers\Status;

final class RedsysGatewayInsightsBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function buildForOrder(object $order, ?object $transaction = null): array
    {
        $orderConfig = ObjectAccess::getArray($order, 'config');
        $transactionMeta = is_object($transaction) ? ObjectAccess::getArray($transaction, 'meta') : [];
        $gatewayContext = $this->resolveGatewayContext($transactionMeta, $orderConfig, $transaction);
        $storedCredential = $this->resolveStoredCredential($transactionMeta);
        $subscriptionIntent = $this->resolveSubscriptionIntent($transactionMeta, $orderConfig);
        $mitReady = $storedCredential !== null
            && $storedCredential->merchantIdentifier() !== ''
            && trim((string) $storedCredential->cofTransactionId()) !== '';

        $maxRefundableAmount = null;
        if (is_object($transaction)) {
            if (method_exists($transaction, 'getMaxRefundableAmount')) {
                $maxRefundableAmount = (int) $transaction->getMaxRefundableAmount();
            } elseif (ObjectAccess::getString($transaction, 'status') !== Status::TRANSACTION_SUCCEEDED) {
                $maxRefundableAmount = 0;
            } else {
                $maxRefundableAmount = max(
                    0,
                    ObjectAccess::getInt($transaction, 'total')
                    - (int) (ObjectAccess::getArray($transaction, 'meta')['refunded_total'] ?? 0)
                );
            }
        }

        $refundReady = $this->isRefundReady($gatewayContext, $maxRefundableAmount);
        $hasAuthorisationCode = trim((string) ($gatewayContext['authorisation_code'] ?? '')) !== '';

        return [
            'operation' => [
                'order_reference' => $gatewayContext['order_reference'] ?? '',
                'payment_mode' => $gatewayContext['payment_mode'] ?? '',
                'merchant_code' => $gatewayContext['merchant_code'] ?? '',
                'terminal' => $gatewayContext['terminal'] ?? '',
                'response_code' => $gatewayContext['response_code'] ?? '',
                'response_explanation' => RedsysResponseCodes::describe($gatewayContext['response_code'] ?? ''),
                'authorisation_code_available' => $hasAuthorisationCode,
                'processed_pay_method' => $gatewayContext['processed_pay_method'] ?? '',
                'transaction_type' => $gatewayContext['transaction_type'] ?? '',
                'secure_payment' => $gatewayContext['secure_payment'] ?? '',
                'secure_payment_label' => $this->describeSecurePayment($gatewayContext['secure_payment'] ?? ''),
                'gateway_date' => $gatewayContext['gateway_date'] ?? '',
                'gateway_time' => $gatewayContext['gateway_time'] ?? '',
                'language' => $gatewayContext['language'] ?? '',
                'card_country' => $gatewayContext['card_country'] ?? '',
                'card_brand' => $gatewayContext['card_brand'] ?? '',
                'card_type' => $gatewayContext['card_type'] ?? '',
                'card_typology' => $gatewayContext['card_typology'] ?? '',
                'card_number_masked' => $this->maskCardDisplayValue($gatewayContext['card_number_masked'] ?? ''),
                'card_last4' => $gatewayContext['card_last4'] ?? '',
                'card_display' => $this->buildCardDisplay($gatewayContext),
                'notification_received_at' => $gatewayContext['notification_received_at'] ?? '',
            ],
            'refund' => [
                'ready' => $refundReady,
                'max_refundable_amount' => $maxRefundableAmount,
                'match_strategy' => $this->resolveRefundMatchStrategy($gatewayContext),
                'block_reason' => $this->resolveRefundBlockReason($gatewayContext, $maxRefundableAmount),
            ],
            'subscription' => [
                'intent_present' => $subscriptionIntent !== [],
                'tokenisation_phase' => $subscriptionIntent['redsys_subscription_phase'] ?? '',
                'subscription_reference' => $subscriptionIntent['redsys_subscription_reference'] ?? '',
                'renewal_channel' => $subscriptionIntent['redsys_renewal_channel'] ?? '',
                'stored_credential_available' => $storedCredential !== null,
                'merchant_identifier_available' => $storedCredential !== null && $storedCredential->merchantIdentifier() !== '',
                'cof_transaction_id_available' => $storedCredential !== null && $storedCredential->cofTransactionId() !== null,
                'expiry_date_available' => $storedCredential !== null && $storedCredential->expiryDate() !== null,
                'mit_reference_ready' => $mitReady,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $transactionMeta
     * @param array<string, mixed> $orderConfig
     * @return array<string, string>
     */
    private function resolveGatewayContext(array $transactionMeta, array $orderConfig, ?object $transaction): array
    {
        $context = [];

        foreach (
            [
                $orderConfig[Constants::CONFIG_GATEWAY_CONTEXT] ?? [],
                $transactionMeta[Constants::META_GATEWAY_CONTEXT] ?? [],
            ] as $candidate
        ) {
            if (!is_array($candidate)) {
                continue;
            }

            foreach ($candidate as $key => $value) {
                if (!is_string($key) || (!is_scalar($value) && $value !== null)) {
                    continue;
                }

                $context[$key] = sanitize_text_field((string) ($value ?? ''));
            }
        }

        $transactionSnapshot = is_array($transactionMeta[Constants::META_NOTIFICATION_SNAPSHOT] ?? null)
            ? $transactionMeta[Constants::META_NOTIFICATION_SNAPSHOT]
            : [];
        $orderSnapshot = is_array($orderConfig[Constants::CONFIG_NOTIFICATION_SNAPSHOT] ?? null)
            ? $orderConfig[Constants::CONFIG_NOTIFICATION_SNAPSHOT]
            : [];

        $fallbacks = [
            'order_reference' => $this->firstNonEmpty([
                $context['order_reference'] ?? '',
                (string) ($transactionMeta[Constants::META_ORDER_REFERENCE] ?? ''),
                (string) ($orderConfig[Constants::CONFIG_ORDER_REFERENCE] ?? ''),
                is_object($transaction) ? ObjectAccess::getString($transaction, 'vendor_charge_id') : '',
                (string) ($transactionSnapshot['Ds_Order'] ?? ''),
                (string) ($orderSnapshot['Ds_Order'] ?? ''),
            ]),
            'payment_mode' => $this->firstNonEmpty([
                $context['payment_mode'] ?? '',
                (string) ($transactionMeta[Constants::META_PAYMENT_MODE] ?? ''),
                (string) ($orderConfig[Constants::CONFIG_PAYMENT_MODE] ?? ''),
            ]),
            'merchant_code' => $this->firstNonEmpty([
                $context['merchant_code'] ?? '',
                (string) ($transactionMeta[Constants::META_MERCHANT_CODE] ?? ''),
                (string) ($orderConfig[Constants::CONFIG_MERCHANT_CODE] ?? ''),
                (string) ($transactionSnapshot['Ds_MerchantCode'] ?? ''),
                (string) ($orderSnapshot['Ds_MerchantCode'] ?? ''),
            ]),
            'terminal' => $this->firstNonEmpty([
                $context['terminal'] ?? '',
                (string) ($transactionMeta[Constants::META_TERMINAL] ?? ''),
                (string) ($orderConfig[Constants::CONFIG_TERMINAL] ?? ''),
                (string) ($transactionSnapshot['Ds_Terminal'] ?? ''),
                (string) ($orderSnapshot['Ds_Terminal'] ?? ''),
            ]),
            'response_code' => $this->firstNonEmpty([
                $context['response_code'] ?? '',
                (string) ($transactionMeta[Constants::META_RESPONSE_CODE] ?? ''),
                (string) ($transactionSnapshot['Ds_Response'] ?? ''),
                (string) ($orderSnapshot['Ds_Response'] ?? ''),
            ]),
            'authorisation_code' => $this->firstNonEmpty([
                $context['authorisation_code'] ?? '',
                (string) ($transactionMeta[Constants::META_AUTH_CODE] ?? ''),
                (string) ($transactionSnapshot['Ds_AuthorisationCode'] ?? ''),
                (string) ($orderSnapshot['Ds_AuthorisationCode'] ?? ''),
            ]),
            'processed_pay_method' => $this->firstNonEmpty([
                $context['processed_pay_method'] ?? '',
                (string) ($transactionMeta[Constants::META_PAY_METHOD] ?? ''),
                (string) ($transactionSnapshot['Ds_ProcessedPayMethod'] ?? ''),
                (string) ($orderSnapshot['Ds_ProcessedPayMethod'] ?? ''),
            ]),
            'transaction_type' => $this->firstNonEmpty([
                $context['transaction_type'] ?? '',
                (string) ($transactionSnapshot['Ds_TransactionType'] ?? ''),
                (string) ($orderSnapshot['Ds_TransactionType'] ?? ''),
            ]),
            'secure_payment' => $this->firstNonEmpty([
                $context['secure_payment'] ?? '',
                (string) ($transactionSnapshot['Ds_SecurePayment'] ?? ''),
                (string) ($orderSnapshot['Ds_SecurePayment'] ?? ''),
            ]),
            'gateway_date' => $this->firstNonEmpty([
                $context['gateway_date'] ?? '',
                (string) ($transactionSnapshot['Ds_Date'] ?? ''),
                (string) ($orderSnapshot['Ds_Date'] ?? ''),
            ]),
            'gateway_time' => $this->firstNonEmpty([
                $context['gateway_time'] ?? '',
                (string) ($transactionSnapshot['Ds_Hour'] ?? ''),
                (string) ($orderSnapshot['Ds_Hour'] ?? ''),
            ]),
            'language' => $this->firstNonEmpty([
                $context['language'] ?? '',
                (string) ($transactionSnapshot['Ds_Language'] ?? ''),
                (string) ($orderSnapshot['Ds_Language'] ?? ''),
            ]),
            'card_country' => $this->firstNonEmpty([
                $context['card_country'] ?? '',
                (string) ($transactionSnapshot['Ds_Card_Country'] ?? ''),
                (string) ($orderSnapshot['Ds_Card_Country'] ?? ''),
            ]),
            'card_brand' => $this->firstNonEmpty([
                $context['card_brand'] ?? '',
                (string) ($transactionSnapshot['Ds_Card_Brand'] ?? ''),
                (string) ($orderSnapshot['Ds_Card_Brand'] ?? ''),
            ]),
            'card_type' => $this->firstNonEmpty([
                $context['card_type'] ?? '',
                (string) ($transactionSnapshot['Ds_Card_Type'] ?? ''),
                (string) ($orderSnapshot['Ds_Card_Type'] ?? ''),
            ]),
            'card_typology' => $this->firstNonEmpty([
                $context['card_typology'] ?? '',
                (string) ($transactionSnapshot['Ds_Card_Typology'] ?? ''),
                (string) ($orderSnapshot['Ds_Card_Typology'] ?? ''),
            ]),
            'card_number_masked' => $this->firstNonEmpty([
                $context['card_number_masked'] ?? '',
                (string) ($transactionSnapshot['Ds_Card_Number'] ?? ''),
                (string) ($orderSnapshot['Ds_Card_Number'] ?? ''),
            ]),
            'card_last4' => $this->firstNonEmpty([
                $context['card_last4'] ?? '',
                $this->resolveSnapshotCardLast4($transactionSnapshot),
                $this->resolveSnapshotCardLast4($orderSnapshot),
            ]),
            'notification_received_at' => $this->firstNonEmpty([
                $context['notification_received_at'] ?? '',
                (string) ($transactionMeta[Constants::META_NOTIFICATION_RECEIVED_AT] ?? ''),
                (string) ($orderConfig[Constants::CONFIG_NOTIFICATION_RECEIVED_AT] ?? ''),
            ]),
        ];

        return array_filter(
            $fallbacks,
            static fn (string $value): bool => $value !== ''
        );
    }

    /**
     * @param array<string, mixed> $transactionMeta
     */
    private function resolveStoredCredential(array $transactionMeta): ?RedsysStoredCredential
    {
        $stored = $transactionMeta[Constants::META_STORED_CREDENTIAL] ?? null;
        if (!is_array($stored)) {
            return null;
        }

        try {
            return RedsysStoredCredential::fromArray($stored);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $transactionMeta
     * @param array<string, mixed> $orderConfig
     * @return array<string, string>
     */
    private function resolveSubscriptionIntent(array $transactionMeta, array $orderConfig): array
    {
        foreach (
            [
                $transactionMeta['redsys_subscription_intent'] ?? null,
                $orderConfig['redsys_subscription_intent'] ?? null,
            ] as $candidate
        ) {
            if (!is_array($candidate)) {
                continue;
            }

            $normalized = [];
            foreach ($candidate as $key => $value) {
                if (!is_string($key) || (!is_scalar($value) && $value !== null)) {
                    continue;
                }

                $normalized[$key] = sanitize_text_field((string) ($value ?? ''));
            }

            if ($normalized !== []) {
                return $normalized;
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $gatewayContext
     */
    private function buildCardDisplay(array $gatewayContext): string
    {
        $last4 = trim((string) ($gatewayContext['card_last4'] ?? ''));
        $last4 = preg_replace('/\D+/', '', $last4) ?: '';
        if ($last4 !== '') {
            return '**** ' . $last4;
        }

        return $this->maskCardDisplayValue($gatewayContext['card_number_masked'] ?? '');
    }

    private function maskCardDisplayValue(mixed $value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }

        $digits = preg_replace('/\D+/', '', (string) ($value ?? '')) ?: '';
        if (strlen($digits) < 4) {
            return '';
        }

        return '**** ' . substr($digits, -4);
    }

    /**
     * @param array<string, mixed> $gatewayContext
     */
    private function resolveRefundMatchStrategy(array $gatewayContext): string
    {
        $hasAuthorisationCode = trim((string) ($gatewayContext['authorisation_code'] ?? '')) !== '';
        $hasOperationDate = trim((string) ($gatewayContext['gateway_date'] ?? '')) !== '';

        if ($hasAuthorisationCode && $hasOperationDate) {
            return 'order+authorisation+transaction_date';
        }

        if ($hasAuthorisationCode) {
            return 'order+authorisation';
        }

        if ($hasOperationDate) {
            return 'order+transaction_date';
        }

        return 'order_only';
    }

    /**
     * @param array<string, mixed> $gatewayContext
     */
    private function resolveRefundBlockReason(array $gatewayContext, ?int $maxRefundableAmount): string
    {
        if ($maxRefundableAmount !== null && $maxRefundableAmount <= 0) {
            return 'Nothing refundable remains on the primary Redsys charge.';
        }

        foreach (
            [
                'order_reference' => 'The original Redsys order reference is missing.',
                'payment_mode' => 'The stored Redsys payment mode is missing.',
                'merchant_code' => 'The stored Redsys merchant code is missing.',
                'terminal' => 'The stored Redsys terminal is missing.',
            ] as $key => $message
        ) {
            if (trim((string) ($gatewayContext[$key] ?? '')) === '') {
                return $message;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $gatewayContext
     */
    private function isRefundReady(array $gatewayContext, ?int $maxRefundableAmount): bool
    {
        return $this->resolveRefundBlockReason($gatewayContext, $maxRefundableAmount) === '';
    }

    private function describeSecurePayment(string $value): string
    {
        return match (trim($value)) {
            '1' => 'Secure payment',
            '0' => 'Non-secure or exemption flow',
            '' => 'No secure-payment flag recorded yet.',
            default => 'Redsys secure-payment flag: ' . trim($value),
        };
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function resolveSnapshotCardLast4(array $snapshot): string
    {
        $explicit = trim((string) ($snapshot['Ds_Card_Last4'] ?? ''));
        if ($explicit !== '') {
            return preg_replace('/\D+/', '', $explicit) ?: '';
        }

        $masked = trim((string) ($snapshot['Ds_Card_Number'] ?? ''));
        if ($masked === '') {
            return '';
        }

        $digits = preg_replace('/\D+/', '', $masked) ?: '';

        return strlen($digits) >= 4 ? substr($digits, -4) : '';
    }

    /**
     * @param list<string> $values
     */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim($value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }
}
