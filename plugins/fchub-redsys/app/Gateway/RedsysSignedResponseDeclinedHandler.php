<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Helpers\Status;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysSignedResponseDeclinedHandler
{
    public function __construct(private readonly RedsysGatewayLogger $logger)
    {
    }

    public function apply(object $transaction, string $responseCode, string $source = 'ipn'): void
    {
        $explanation = RedsysResponseCodes::describe($responseCode);
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $meta[Constants::META_FAILURE_REASON] = $explanation;
        ObjectAccess::setArray($transaction, 'meta', $meta);

        if (ObjectAccess::getString($transaction, 'status') !== Status::TRANSACTION_SUCCEEDED) {
            ObjectAccess::setString($transaction, 'status', Status::TRANSACTION_FAILED);
        }

        if (method_exists($transaction, 'save')) {
            $transaction->save();
        }

        $this->logger->log(
            $source === 'browser_return'
                ? __('Redsys browser return decline recorded', Constants::TEXT_DOMAIN)
                : __('Redsys payment declined', Constants::TEXT_DOMAIN),
            sprintf(
                $source === 'browser_return'
                    ? 'Signed Redsys browser return reported response code %1$s (%3$s) for transaction %2$s.'
                    : 'Redsys returned response code %1$s (%3$s) for transaction %2$s.',
                $responseCode,
                ObjectAccess::getString($transaction, 'uuid'),
                $explanation
            ),
            $transaction,
            'warning'
        );
    }
}
