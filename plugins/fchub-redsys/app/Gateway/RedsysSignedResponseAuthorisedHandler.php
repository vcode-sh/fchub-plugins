<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use Closure;
use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysSignedResponseAuthorisedHandler
{
    /** @var Closure(object, array<string, mixed>, ?object): void */
    private readonly Closure $updateOrderData;

    public function __construct(
        callable $updateOrderData,
        private readonly RedsysGatewayLogger $logger,
        private readonly RedsysInitialSubscriptionActivator $subscriptionActivator = new RedsysInitialSubscriptionActivator()
    ) {
        $this->updateOrderData = $updateOrderData instanceof Closure
            ? $updateOrderData
            : Closure::fromCallable($updateOrderData);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function apply(object $transaction, array $payload, string $source = 'ipn'): void
    {
        $order = ObjectAccess::get($transaction, 'order');
        if (!$order) {
            throw new RedsysNotificationException('Order not found', 404);
        }

        $currency = ObjectAccess::getString($transaction, 'currency', 'EUR');
        $wireAmount = (int) $this->readPayloadString($payload, ['Ds_Amount', 'DS_AMOUNT']);
        $orderReference = strtoupper($this->readPayloadString($payload, ['Ds_Order', 'DS_ORDER', 'DS_MERCHANT_ORDER']));
        $gatewayContext = ObjectAccess::getArray($transaction, 'meta')[Constants::META_GATEWAY_CONTEXT] ?? [];
        $transactionData = [
            'status' => Status::TRANSACTION_SUCCEEDED,
            'vendor_charge_id' => $orderReference,
            'total' => RedsysCurrencyMap::toInternalAmount($wireAmount, $currency),
        ];

        if (is_array($gatewayContext)) {
            $cardLast4 = preg_replace('/\D+/', '', (string) ($gatewayContext['card_last4'] ?? '')) ?: '';
            if (strlen($cardLast4) >= 4) {
                $transactionData['card_last_4'] = substr($cardLast4, -4);
            }

            $cardBrand = trim((string) ($gatewayContext['card_brand'] ?? ''));
            if ($cardBrand !== '') {
                $transactionData['card_brand'] = $cardBrand;
            }
        }

        $this->subscriptionActivator->prepareStoreManagedCredential($transaction);

        $updateOrderData = $this->updateOrderData;
        $updateOrderData($order, $transactionData, $transaction);

        $this->subscriptionActivator->activate($transaction);

        $this->logger->log(
            $source === 'browser_return'
                ? __('Redsys browser return reconciled', Constants::TEXT_DOMAIN)
                : __('Redsys payment confirmed', Constants::TEXT_DOMAIN),
            sprintf(
                $source === 'browser_return'
                    ? 'Signed Redsys browser return reconciled transaction %1$s with order reference %2$s after callback fallback.'
                    : 'Redsys confirmed transaction %1$s with order reference %2$s.',
                ObjectAccess::getString($transaction, 'uuid'),
                $orderReference
            ),
            $transaction,
            'info'
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readPayloadString(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];

            return is_scalar($value) ? sanitize_text_field((string) $value) : '';
        }

        return '';
    }
}
