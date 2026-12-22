<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;

defined('ABSPATH') || exit;

/**
 * Surfaces a one-shot inline failure notice on FluentCart checkout when a
 * customer returns from a declined or cancelled Redsys hosted payment.
 */
final class RedsysCheckoutNoticeHooks
{
    public function __construct(
        private readonly RedsysTransactionLocator $locator = new RedsysTransactionLocator()
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $notices
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    public function appendFailureNotice(array $notices, array $context = []): array
    {
        $cart = $context['cart'] ?? null;
        if (!is_object($cart)) {
            return $notices;
        }

        $message = $this->consumeNoticeFromCart($cart);
        $orderId = ObjectAccess::getInt($cart, 'order_id');

        if ($message !== null) {
            $this->clearTransactionPendingNotice($orderId);
        } elseif ($orderId > 0) {
            $message = $this->consumeNoticeFromOrderTransaction($orderId);
        }

        if ($message === null || $message === '') {
            return $notices;
        }

        $notices[] = [
            'id' => 'fchub_redsys_payment_failed',
            'type' => 'error',
            'content' => esc_html($this->formatCustomerNotice($message)),
        ];

        return $notices;
    }

    private function consumeNoticeFromCart(object $cart): ?string
    {
        $checkoutData = ObjectAccess::getArray($cart, 'checkout_data');
        $raw = $checkoutData[Constants::META_PENDING_RETURN_NOTICE] ?? null;

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        unset($checkoutData[Constants::META_PENDING_RETURN_NOTICE]);
        ObjectAccess::setArray($cart, 'checkout_data', $checkoutData);

        if (method_exists($cart, 'save') && $this->cartRowExists($cart)) {
            $cart->save();
        }

        return trim($raw);
    }

    private function consumeNoticeFromOrderTransaction(int $orderId): ?string
    {
        $transaction = $this->locator->findLatestTransactionForOrder((object) ['id' => $orderId]);
        if (!is_object($transaction)) {
            return null;
        }

        if (ObjectAccess::getString($transaction, 'status') === Status::TRANSACTION_SUCCEEDED) {
            return null;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $raw = $meta[Constants::META_PENDING_RETURN_NOTICE] ?? null;

        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        unset($meta[Constants::META_PENDING_RETURN_NOTICE]);
        ObjectAccess::setArray($transaction, 'meta', $meta);

        if (method_exists($transaction, 'save')) {
            $transaction->save();
        }

        return trim($raw);
    }

    private function clearTransactionPendingNotice(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }

        $this->consumeNoticeFromOrderTransaction($orderId);
    }

    private function cartRowExists(object $cart): bool
    {
        if (property_exists($cart, 'exists')) {
            return (bool) $cart->exists;
        }

        return true;
    }

    private function formatCustomerNotice(string $message): string
    {
        $trimmed = trim($message);
        if ($trimmed === '') {
            return '';
        }

        if (stripos($trimmed, 'payment method') !== false) {
            return $trimmed;
        }

        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
        $guidance = __('You can try Redsys again or choose another payment method below.', Constants::TEXT_DOMAIN);

        return rtrim($trimmed, " \t\n\r\0\x0B.") . '. ' . $guidance;
    }
}
