<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;

final class RedsysSubscriptionTokenizationIntentBuilder
{
    public const MERCHANT_IDENTIFIER_REQUIRED = 'REQUIRED';
    public const COF_INITIAL = 'S';
    public const COF_SUCCESSIVE = 'N';
    public const COF_INSTALLMENTS = 'I';
    public const COF_RECURRING = 'R';
    public const COF_UNSCHEDULED = 'C';
    /** @var list<string> */
    public const VALID_COF_TYPES = ['I', 'R', 'H', 'E', 'D', 'M', 'N', 'C'];
    public const PHASE_INITIAL = 'cof_initial';
    public const RENEWAL_CHANNEL = 'rest_mit';

    private readonly RedsysRecurringScaffoldGuard $guard;

    public function __construct(RedsysSettings $settings)
    {
        $this->guard = new RedsysRecurringScaffoldGuard($settings);
    }

    public function build(
        object $subscription,
        object $transaction,
        string $orderReference,
        string $cofType = self::COF_RECURRING
    ): RedsysSubscriptionTokenizationIntent {
        $this->guard->assertReady();
        RedsysOrderReference::assertValid($orderReference);
        $cofType = strtoupper(trim($cofType));

        if (!in_array($cofType, self::VALID_COF_TYPES, true)) {
            throw new \InvalidArgumentException('Unsupported Redsys COF transaction type.');
        }

        $subscriptionId = $this->resolveSubscriptionId($subscription);
        $subscriptionReference = $this->resolveSubscriptionReference($subscription, $subscriptionId);
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');

        if ($transactionUuid === '') {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \InvalidArgumentException(
                __('Transaction UUID is required for Redsys recurring tokenisation.', Constants::TEXT_DOMAIN)
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain
        }

        return new RedsysSubscriptionTokenizationIntent(
            [
                'DS_MERCHANT_IDENTIFIER' => self::MERCHANT_IDENTIFIER_REQUIRED,
                'DS_MERCHANT_COF_INI' => self::COF_INITIAL,
                'DS_MERCHANT_COF_TYPE' => $cofType,
            ],
            [
                RedsysSubscriptionTokenizationIntent::META_PHASE => self::PHASE_INITIAL,
                RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_ID => $subscriptionId,
                RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE => $subscriptionReference,
                RedsysSubscriptionTokenizationIntent::META_TRANSACTION_UUID => $transactionUuid,
                RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE => $orderReference,
                RedsysSubscriptionTokenizationIntent::META_RENEWAL_CHANNEL => self::RENEWAL_CHANNEL,
            ]
        );
    }

    private function resolveSubscriptionId(object $subscription): string
    {
        foreach (['subscription_id', 'id'] as $field) {
            $value = ObjectAccess::getString($subscription, $field);

            if ($value !== '') {
                return $value;
            }
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
        throw new \InvalidArgumentException(
            __('Subscription identifier is required for Redsys recurring tokenisation.', Constants::TEXT_DOMAIN)
        );
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain
    }

    private function resolveSubscriptionReference(object $subscription, string $fallback): string
    {
        foreach (['reference', 'uuid', 'hash'] as $field) {
            $value = ObjectAccess::getString($subscription, $field);

            if ($value !== '') {
                return $value;
            }
        }

        return $fallback;
    }
}
