<?php

namespace FChubP24\Subscription;

defined('ABSPATH') || exit;

use FChubP24\API\Przelewy24API;
use FChubP24\Gateway\Przelewy24Settings;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Payments\PaymentHelper;

class Przelewy24RenewalHandler
{
    public const ACTION_HOOK = 'fchub_p24_process_renewal';
    public const RECONCILE_ACTION_HOOK = 'fchub_p24_reconcile_renewal';
    public const RECONCILE_DELAY = 1800; // 30 minutes
    public const MAX_RETRIES = 3;
    public const RETRY_DELAYS = [4 * HOUR_IN_SECONDS, 24 * HOUR_IN_SECONDS, 72 * HOUR_IN_SECONDS];

    /**
     * Schedule a single renewal action via Action Scheduler
     */
    public static function scheduleRenewal(int $subscriptionId, int $timestamp): void
    {
        // Unschedule any existing renewal first to avoid duplicates
        self::unscheduleRenewal($subscriptionId);

        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action($timestamp, self::ACTION_HOOK, [$subscriptionId], 'fchub-p24');
        }
    }

    /**
     * Unschedule all pending renewal actions for a subscription
     */
    public static function unscheduleRenewal(int $subscriptionId): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::ACTION_HOOK, [$subscriptionId], 'fchub-p24');
        }
    }

    /**
     * Schedule a watchdog action to reconcile an async card charge if no IPN arrives.
     */
    public static function scheduleReconciliationWatchdog(int $subscriptionId, string $sessionId, ?int $timestamp = null): void
    {
        if ($sessionId === '' || !function_exists('as_schedule_single_action')) {
            return;
        }

        as_schedule_single_action(
            $timestamp ?? (time() + self::RECONCILE_DELAY),
            self::RECONCILE_ACTION_HOOK,
            [$subscriptionId, $sessionId],
            'fchub-p24'
        );
    }

    /**
     * Unschedule a pending reconciliation watchdog for a confirmed renewal session.
     */
    public static function unscheduleReconciliationWatchdog(int $subscriptionId, string $sessionId): void
    {
        if ($sessionId === '' || !function_exists('as_unschedule_all_actions')) {
            return;
        }

        as_unschedule_all_actions(self::RECONCILE_ACTION_HOOK, [$subscriptionId, $sessionId], 'fchub-p24');
    }

    /**
     * Acquire a per-key MySQL advisory lock shared across IPN and renewal reconciliation paths.
     *
     * @return string|null|false Lock name on success, null when $wpdb is unavailable, false on contention.
     */
    public static function acquireAdvisoryLock(string $scope, string $identifier)
    {
        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return null;
        }

        $cleanScope = preg_replace('/[^a-z0-9_]/', '', strtolower($scope));
        $cleanScope = substr($cleanScope ?? '', 0, 12);
        $lockName = 'fchub_p24_' . $cleanScope . '_' . substr(hash('sha256', $identifier), 0, 40);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock coordination.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 5));

        if ($acquired === null || (int) $acquired !== 1) {
            return false;
        }

        return $lockName;
    }

    public static function releaseAdvisoryLock(?string $lockName): void
    {
        if ($lockName === null || $lockName === '') {
            return;
        }

        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock coordination.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
    }

    /**
     * Reconcile an async card renewal charge that never received a confirmation IPN.
     * Coordinates with handleRenewalIPN via the same per-session advisory lock.
     * Called by Action Scheduler after RECONCILE_DELAY.
     */
    public static function reconcilePendingRenewal(int $subscriptionId, string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }

        $lockName = self::acquireAdvisoryLock('ipn', $sessionId);
        if ($lockName === false) {
            // IPN is actively processing this exact session; do not wipe or trigger retry.
            return;
        }

        try {
            $subscription = Subscription::query()
                ->where('id', $subscriptionId)
                ->first();

            if (!$subscription instanceof Subscription) {
                return;
            }

            $pendingSession = (string) $subscription->getMeta('_p24_pending_renewal_session', '');
            if ($pendingSession === '' || !hash_equals($pendingSession, $sessionId)) {
                return;
            }

            // Verify inside the lock that a succeeded charge for this session was not already recorded.
            $existingCharge = OrderTransaction::query()
                ->where('subscription_id', $subscriptionId)
                ->where('payment_method', 'przelewy24')
                ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
                ->where('status', Status::TRANSACTION_SUCCEEDED)
                ->latest()
                ->first();

            if ($existingCharge) {
                $txMeta = is_array($existingCharge->meta ?? null) ? $existingCharge->meta : [];
                $recordedSession = (string) ($txMeta['p24_session_id'] ?? $existingCharge->uuid ?? '');
                if ($recordedSession !== '' && hash_equals($recordedSession, $sessionId)) {
                    $subscription->updateMeta('_p24_pending_renewal_session', '');
                    return;
                }
            }

            $validStatuses = ['active', 'trialing', 'failing'];
            if (!in_array($subscription->status, $validStatuses, true)) {
                $subscription->updateMeta('_p24_pending_renewal_session', '');
                return;
            }

            $subscription->updateMeta('_p24_pending_renewal_session', '');
            self::handleRenewalFailure(
                $subscription,
                sprintf('Renewal session %s was not confirmed by Przelewy24 IPN within reconciliation window.', $sessionId)
            );
        } finally {
            self::releaseAdvisoryLock($lockName);
        }
    }

    /**
     * Process a renewal charge for a subscription.
     * Called by Action Scheduler.
     */
    public static function processRenewal(int $subscriptionId, ?Przelewy24Settings $settings = null): void
    {
        $settings = $settings ?? new Przelewy24Settings();
        if (!$settings->isActive() || $settings->get('enable_recurring') !== 'yes') {
            fluent_cart_error_log('P24 Renewal Skipped', sprintf(
                'Subscription #%d renewal skipped because Przelewy24 gateway or recurring payments are disabled.',
                $subscriptionId
            ), [
                'module_id'   => $subscriptionId,
                'module_name' => 'Subscription',
            ]);
            return;
        }

        $subscription = Subscription::query()
            ->where('id', $subscriptionId)
            ->first();

        if (!$subscription instanceof Subscription) {
            fluent_cart_error_log('P24 Renewal Error', 'Subscription not found: ' . $subscriptionId, [
                'module_name' => 'Subscription',
            ]);
            return;
        }

        $validStatuses = ['active', 'trialing', 'failing'];
        if (!in_array($subscription->status, $validStatuses, true)) {
            return;
        }

        // Check if subscription has remaining bill times
        $requiredBillTimes = $subscription->getRequiredBillTimes();
        if ($requiredBillTimes === -1) {
            // EOT reached - no more renewals needed
            return;
        }

        $refId = $subscription->getMeta('_p24_card_ref_id');
        if (!$refId) {
            self::handleRenewalFailure($subscription, 'No card refId stored for subscription');
            return;
        }

        // Never overwrite an active pending renewal session or risk double-charging.
        $existingPendingSession = trim((string) $subscription->getMeta('_p24_pending_renewal_session', ''));
        if ($existingPendingSession !== '') {
            fluent_cart_error_log('P24 Renewal Skipped', sprintf(
                'Subscription #%d already has pending renewal session %s; skipping duplicate charge.',
                $subscriptionId,
                $existingPendingSession
            ), [
                'module_id'   => $subscriptionId,
                'module_name' => 'Subscription',
            ]);
            return;
        }

        $api = new Przelewy24API($settings);
        $paymentHelper = new PaymentHelper('przelewy24');
        $listenerUrl = $paymentHelper->listenerUrl();

        $sessionId = wp_generate_uuid4();
        $amount = (int) $subscription->recurring_total;
        $currency = strtoupper($subscription->currency ?: 'PLN');

        // Store pending session for IPN routing
        $subscription->updateMeta('_p24_pending_renewal_session', $sessionId);

        // Register transaction with methodRefId for card-on-file
        $registerParams = [
            'sessionId'   => $sessionId,
            'amount'      => $amount,
            'currency'    => $currency,
            'description' => sprintf('Renewal for subscription #%d', $subscriptionId),
            'email'       => self::resolveSubscriptionEmail($subscription),
            'country'     => 'PL',
            'language'    => 'pl',
            'urlReturn'   => site_url(),
            'urlStatus'   => $listenerUrl['listener_url'],
            'methodRefId' => $refId,
            'channel'     => 1, // Cards only
            'regulationAccept' => false,
        ];

        $registerResponse = $api->registerTransaction($registerParams);

        if (isset($registerResponse['error'])) {
            $subscription->updateMeta('_p24_pending_renewal_session', '');
            self::handleRenewalFailure($subscription, 'Przelewy24 registration failed');
            return;
        }

        $token = $registerResponse['data']['token'] ?? null;
        if (!$token) {
            $subscription->updateMeta('_p24_pending_renewal_session', '');
            self::handleRenewalFailure($subscription, 'No token in registration response');
            return;
        }

        // Charge the stored card
        $chargeResponse = $api->chargeCard($token);

        if (isset($chargeResponse['error'])) {
            $statusCode = (int) ($chargeResponse['code'] ?? 0);
            $isAmbiguousServerOrTimeout = $statusCode === 0 || $statusCode >= 500;

            if ($isAmbiguousServerOrTimeout) {
                // Keep _p24_pending_renewal_session intact so a late IPN can still reconcile
                // and schedule a watchdog instead of risking an immediate double-charge.
                self::scheduleReconciliationWatchdog($subscriptionId, $sessionId);

                fluent_cart_error_log('P24 Renewal Charge Uncertain', sprintf(
                    'Subscription #%d, session: %s returned HTTP %d. Preserving pending session for IPN reconciliation.',
                    $subscriptionId,
                    $sessionId,
                    $statusCode
                ), [
                    'module_id'   => $subscriptionId,
                    'module_name' => 'Subscription',
                ]);
                return;
            }

            $subscription->updateMeta('_p24_pending_renewal_session', '');
            self::handleRenewalFailure($subscription, 'Przelewy24 card charge failed');
            return;
        }

        // Charge accepted (async) - IPN will confirm; schedule watchdog for silent declines.
        self::scheduleReconciliationWatchdog($subscriptionId, $sessionId);

        fluent_cart_error_log('P24 Renewal Charge Submitted', sprintf(
            'Subscription #%d, session: %s, amount: %d %s',
            $subscriptionId,
            $sessionId,
            $amount,
            $currency
        ), [
            'module_id'   => $subscriptionId,
            'module_name' => 'Subscription',
        ]);
    }

    /**
     * Handle renewal failure with retry logic
     */
    public static function handleRenewalFailure(Subscription $subscription, string $reason): void
    {
        $retryCount = (int) $subscription->getMeta('_p24_retry_count', 0);

        fluent_cart_error_log('P24 Renewal Failure', sprintf(
            'Subscription #%d (attempt %d/%d): %s',
            $subscription->id,
            $retryCount + 1,
            self::MAX_RETRIES,
            $reason
        ), [
            'module_id'   => $subscription->id,
            'module_name' => 'Subscription',
        ]);

        if ($retryCount >= self::MAX_RETRIES) {
            // All retries exhausted - expire the subscription
            $subscription->status = 'expired';
            $subscription->save();
            $subscription->updateMeta('_p24_retry_count', 0);
            return;
        }

        // Set status to failing and schedule retry
        if ($subscription->status !== 'failing') {
            $subscription->status = 'failing';
            $subscription->save();
        }

        $subscription->updateMeta('_p24_retry_count', $retryCount + 1);

        $delay = self::RETRY_DELAYS[$retryCount] ?? self::RETRY_DELAYS[array_key_last(self::RETRY_DELAYS)];
        self::scheduleRenewal($subscription->id, time() + $delay);
    }

    /**
     * Schedule the next renewal after a successful payment
     */
    public static function scheduleNextRenewal(Subscription $subscription): void
    {
        // Reset retry counter on success
        $subscription->updateMeta('_p24_retry_count', 0);

        // Check if more renewals are needed
        $requiredBillTimes = $subscription->getRequiredBillTimes();
        if ($requiredBillTimes === -1) {
            return; // EOT reached
        }

        $nextBillingDate = $subscription->guessNextBillingDate(true);
        if (!$nextBillingDate) {
            return;
        }

        $timestamp = strtotime($nextBillingDate);
        if ($timestamp && $timestamp > time()) {
            self::scheduleRenewal($subscription->id, $timestamp);
        }
    }

    /**
     * Resolve the payer email for a subscription renewal
     */
    private static function resolveSubscriptionEmail(Subscription $subscription): string
    {
        $order = $subscription->order;
        if ($order && $order->customer) {
            $email = $order->customer->email ?? '';
            if ($email && is_email($email)) {
                return $email;
            }
        }

        return 'renewal@placeholder.local';
    }
}
