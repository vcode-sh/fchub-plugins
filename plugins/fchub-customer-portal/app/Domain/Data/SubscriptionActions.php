<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain\Data;

defined('ABSPATH') || exit;

/** Server capabilities and stock cancellation visibility; endpoints remain the authority. */
final readonly class SubscriptionActions
{
    public function __construct(
        public bool $canUpgrade,
        public bool $canSwitchPaymentMethod,
        public bool $canUpdatePaymentMethod,
        public bool $canPause,
        public bool $canResume,
        public bool $canEarlyPay,
        public bool $canCancelAutoRenew,
    ) {
    }
}
