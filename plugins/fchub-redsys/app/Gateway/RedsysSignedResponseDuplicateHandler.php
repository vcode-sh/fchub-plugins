<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;

final class RedsysSignedResponseDuplicateHandler
{
    public function __construct(
        private readonly RedsysNotificationService $notificationService,
        private readonly RedsysGatewayLogger $logger
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function apply(object $transaction, array $payload, string $responseCode, string $source = 'ipn'): void
    {
        if (!$this->notificationService->isSafeAuthorisedDuplicate($transaction, $payload)) {
            $this->logger->log(
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Redsys conflicting duplicate notification', Constants::TEXT_DOMAIN),
                sprintf(
                    'Previously authorised transaction %1$s received conflicting duplicate callback data (response %2$s) for order reference %3$s.',
                    ObjectAccess::getString($transaction, 'uuid'),
                    $responseCode,
                    sanitize_text_field((string) ($payload['Ds_Order'] ?? $payload['DS_ORDER'] ?? $payload['DS_MERCHANT_ORDER'] ?? ''))
                ),
                $transaction
            );

            throw new RedsysNotificationException('Conflicting duplicate notification', 400);
        }

        $isBrowserReturn = $source === 'browser_return';
        $this->notificationService->enrichTransactionMeta(
            $transaction,
            $payload,
            !$isBrowserReturn,
            $isBrowserReturn
        );

        if (method_exists($transaction, 'save')) {
            $transaction->save();
        }
    }
}
