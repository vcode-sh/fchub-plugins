<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\AutomaticCollection\NativeRenewalTracker;
use FChubPaymentPlans\Support\Clock;

final readonly class NativeRenewalHooks
{
    public function __construct(
        private NativeRenewalTracker $tracker,
        private Clock $clock,
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/subscription_renewed', [$this, 'handleRenewed'], 20, 1);
        add_action('fluent_cart/subscription_canceled', [$this, 'handleCanceled'], 20, 1);
        add_action('fluent_cart/subscription_eot', [$this, 'handleEot'], 20, 1);
        add_action('fluent_cart/subscription_expired_validity', [$this, 'handleExpired'], 20, 1);
        add_action('fluent_cart/payments/subscription_expired', [$this, 'handleExpired'], 20, 1);
        add_action('fluent_cart/subscription_renewal_failed', [$this, 'handleFailing'], 20, 1);
        add_action('fluent_cart/payments/subscription_expiring', [$this, 'handleFailing'], 20, 1);
        add_action('fluent_cart/subscription_past_due', [$this, 'handleFailing'], 20, 1);
        add_action('fluent_cart/payments/subscription_failing', [$this, 'handleFailing'], 20, 1);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleRenewed(array $data): void
    {
        $this->tracker->renewed($data, $this->clock->now());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleCanceled(array $data): void
    {
        $this->tracker->stopped($data, 'native_subscription_canceled', $this->clock->now());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleEot(array $data): void
    {
        $this->tracker->handleEot($data, $this->clock->now());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleExpired(array $data): void
    {
        $this->tracker->stopped($data, 'native_subscription_expired', $this->clock->now());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleFailing(array $data): void
    {
        $this->tracker->stopped($data, 'native_subscription_payment_failing', $this->clock->now());
    }
}
