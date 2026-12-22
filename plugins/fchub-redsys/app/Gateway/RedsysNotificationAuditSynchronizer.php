<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Helpers\Status;

final class RedsysNotificationAuditSynchronizer
{
    /**
     * @param array<string, string> $snapshot
     * @param array<string, string> $gatewayContext
     */
    public function sync(
        object $transaction,
        array $snapshot,
        array $gatewayContext,
        string $receivedAt,
        ?RedsysStoredCredential $storedCredential
    ): void {
        $order = ObjectAccess::get($transaction, 'order');

        if (!is_object($order)) {
            return;
        }

        $responseCode = trim((string) ($gatewayContext['response_code'] ?? $snapshot['Ds_Response'] ?? ''));
        $paymentStatus = strtolower(trim(ObjectAccess::getString($order, 'payment_status')));
        $orderStatus = strtolower(trim(ObjectAccess::getString($order, 'status')));
        $isOrderSettled = in_array(
            $paymentStatus,
            [Status::PAYMENT_PAID, 'partially_refunded', 'refunded'],
            true
        ) || $orderStatus === Status::ORDER_COMPLETED;

        if (
            $isOrderSettled
            && $responseCode !== ''
            && !RedsysResponseCodes::isPaymentAuthorised($responseCode)
        ) {
            return;
        }

        $config = ObjectAccess::getArray($order, 'config');
        $needsSave = false;

        if (($config[Constants::CONFIG_NOTIFICATION_SNAPSHOT] ?? null) !== $snapshot) {
            $config[Constants::CONFIG_NOTIFICATION_SNAPSHOT] = $snapshot;
            $needsSave = true;
        }

        if (($config[Constants::CONFIG_NOTIFICATION_RECEIVED_AT] ?? null) !== $receivedAt) {
            $config[Constants::CONFIG_NOTIFICATION_RECEIVED_AT] = $receivedAt;
            $needsSave = true;
        }

        if (($config[Constants::CONFIG_GATEWAY_CONTEXT] ?? null) !== $gatewayContext) {
            $config[Constants::CONFIG_GATEWAY_CONTEXT] = $gatewayContext;
            $needsSave = true;
        }

        $signatureKeyFingerprint = trim((string) ($gatewayContext['signature_key_fingerprint'] ?? ''));
        if (
            $signatureKeyFingerprint !== ''
            && ($config[Constants::CONFIG_SIGNATURE_KEY_FINGERPRINT] ?? null) !== $signatureKeyFingerprint
        ) {
            $config[Constants::CONFIG_SIGNATURE_KEY_FINGERPRINT] = $signatureKeyFingerprint;
            $needsSave = true;
        }

        $orderReference = strtoupper(trim((string) ($gatewayContext['order_reference'] ?? '')));
        if ($orderReference !== '' && $responseCode !== '' && RedsysResponseCodes::isPaymentAuthorised($responseCode)) {
            if (($config[Constants::CONFIG_ORDER_REFERENCE] ?? null) !== $orderReference) {
                $config[Constants::CONFIG_ORDER_REFERENCE] = $orderReference;
                $needsSave = true;
            }

            if (
                is_array($config['redsys_subscription_intent'] ?? null)
                && ($config['redsys_subscription_intent'][RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] ?? null) !== $orderReference
            ) {
                $config['redsys_subscription_intent'][RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] = $orderReference;
                $needsSave = true;
            }
        }

        if (!$needsSave) {
            return;
        }

        ObjectAccess::setArray($order, 'config', $config);

        if (method_exists($order, 'save')) {
            $order->save();
        }
    }
}
