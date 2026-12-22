<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\PaymentPlanOrderMeta;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FluentCart\App\Models\Order;

final readonly class NativeBalancePaymentLinkGuard
{
    public function __construct(
        private ScheduleRepository $schedules,
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function guardCustomCheckout(Order $order, array $context = []): NativeBalancePaymentLinkGuardResult
    {
        $schedule = $this->linkedSchedule($order);

        $this->assertActiveSchedule($schedule);
        $this->assertUnpaidOrder($order, $schedule);
        $this->assertUnexpired($schedule, (string) ($context['now_gmt'] ?? gmdate('Y-m-d H:i:s')));
        $this->assertAuthorized($schedule, $context);
        $this->assertPayable($schedule, (string) ($context['now_gmt'] ?? gmdate('Y-m-d H:i:s')));

        return new NativeBalancePaymentLinkGuardResult(
            (int) $schedule['id'],
            (int) $order->id,
            (int) $schedule['balance_amount'],
            (string) $schedule['currency'],
        );
    }

    /**
     * A checkout opened from a valid link may outlive it. It can still pay an expired plan, but never a paid or
     * canceled one, nor a balance order the plan has since replaced.
     */
    public function guardOpenCheckout(Order $order): void
    {
        $this->assertNotFinal($this->linkedSchedule($order));
    }

    /**
     * @return array<string, mixed>
     */
    private function linkedSchedule(Order $order): array
    {
        if ($this->orderMeta->role($order) !== PaymentPlanOrderRole::Balance) {
            throw new \DomainException('This is not a payment-plan balance order.');
        }

        $scheduleId = $this->orderMeta->scheduleId($order);
        $schedule = $scheduleId > 0 ? $this->schedules->find($scheduleId) : null;
        if (! is_array($schedule) || (int) ($schedule['balance_order_id'] ?? 0) !== (int) $order->id) {
            throw new \DomainException('Payment plan schedule was not found.');
        }

        return $schedule;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertActiveSchedule(array $schedule): void
    {
        $this->assertNotFinal($schedule);

        if (ScheduleStatus::fromSlug((string) ($schedule['status'] ?? '')) === ScheduleStatus::Expired) {
            throw $this->expired();
        }
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertNotFinal(array $schedule): void
    {
        $status = ScheduleStatus::fromSlug((string) ($schedule['status'] ?? ''));

        if ($status === ScheduleStatus::Canceled) {
            throw new \DomainException(__('This payment plan was canceled. There is nothing left to pay.', Constants::TEXT_DOMAIN));
        }

        if ($status === ScheduleStatus::Paid) {
            throw new \DomainException(__('The remaining balance is already paid.', Constants::TEXT_DOMAIN));
        }
    }

    private function expired(): \DomainException
    {
        return new \DomainException(
            __('This payment link has expired. Please contact the shop to pay the remaining balance.', Constants::TEXT_DOMAIN),
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertUnpaidOrder(Order $order, array $schedule): void
    {
        if ((string) $order->payment_status === 'paid') {
            throw new \DomainException('This payment plan balance order is already paid.');
        }

        if ((int) $order->total_paid > 0) {
            throw new \DomainException('This payment plan balance order already has a partial payment.');
        }

        if (! $this->matchesExpectedBalanceAmount($order, (int) $schedule['balance_amount'])) {
            throw new \DomainException('This payment plan balance order amount no longer matches the schedule.');
        }
    }

    /**
     * Match either the raw balance amount or an exclusive-tax total computed by
     * FluentCart during an unpaid custom-checkout attempt on the same order.
     */
    private function matchesExpectedBalanceAmount(Order $order, int $expectedBalanceAmount): bool
    {
        if ($expectedBalanceAmount <= 0) {
            return false;
        }

        if ((int) $order->total_amount === $expectedBalanceAmount) {
            return true;
        }

        $subtotal = is_numeric($order->subtotal ?? null) ? (int) $order->subtotal : 0;
        $taxTotal = is_numeric($order->tax_total ?? null) ? (int) $order->tax_total : 0;

        return $subtotal === $expectedBalanceAmount
            && $taxTotal > 0
            && (int) $order->total_amount === $expectedBalanceAmount + $taxTotal;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertUnexpired(array $schedule, string $nowGmt): void
    {
        $expiresAt = $this->policy->resolveForSchedule($schedule)['expires_at_gmt'];
        if ($expiresAt === '') {
            return;
        }

        try {
            $expires = new \DateTimeImmutable($expiresAt, new \DateTimeZone('UTC'));
            $now = new \DateTimeImmutable($nowGmt, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            throw $this->expired();
        }

        if ($expires <= $now) {
            $this->schedules->update((int) $schedule['id'], ['status' => ScheduleStatus::Expired->value]);
            throw $this->expired();
        }
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function assertPayable(array $schedule, string $nowGmt): void
    {
        if ($this->policy->isPayable($schedule, $nowGmt)) {
            return;
        }

        $resolved = $this->policy->resolveForSchedule($schedule);
        $availableOn = $this->policy->formatForTimezone(
            (string) ($resolved['payable_from_gmt'] ?? ''),
            (string) ($schedule['due_timezone'] ?? 'UTC'),
        );

        throw new \DomainException(sprintf('This balance becomes payable on %s.', $availableOn !== '' ? $availableOn : 'the scheduled date'));
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $context
     */
    private function assertAuthorized(array $schedule, array $context): void
    {
        $customerId = (int) ($context['customer_id'] ?? 0);
        $userId = (int) ($context['user_id'] ?? 0);
        $scheduleCustomerId = (int) ($schedule['customer_id'] ?? 0);
        $scheduleUserId = (int) ($schedule['user_id'] ?? 0);

        if ($customerId > 0 || $userId > 0) {
            if (
                ($customerId > 0 && $scheduleCustomerId > 0 && $customerId === $scheduleCustomerId)
                || ($userId > 0 && $scheduleUserId > 0 && $userId === $scheduleUserId)
            ) {
                return;
            }

            // Whoever holds the emailed link may pay, as they could by signing out first.
            if ($this->hasValidGuestToken($schedule, $context)) {
                return;
            }

            throw new \DomainException(__(
                'This balance belongs to a different account. Sign in with the account you used to order, or ask the shop to send you a new payment link.',
                Constants::TEXT_DOMAIN,
            ));
        }

        if ($this->hasValidGuestToken($schedule, $context)) {
            return;
        }

        throw new \DomainException(__(
            'We could not confirm that this payment link is yours. Sign in to your account, or ask the shop to send you a new payment link.',
            Constants::TEXT_DOMAIN,
        ));
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $context
     */
    private function hasValidGuestToken(array $schedule, array $context): bool
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config['balance_order'] ?? null) ? $config['balance_order'] : [];
        $hash = is_string($balanceOrder['guest_token_hash'] ?? null)
            ? $balanceOrder['guest_token_hash']
            : (is_string($config['guest_token_hash'] ?? null) ? $config['guest_token_hash'] : '');
        $token = is_string($context['guest_token'] ?? null) ? trim($context['guest_token']) : '';

        $previousHash = is_string($balanceOrder['previous_guest_token_hash'] ?? null) ? $balanceOrder['previous_guest_token_hash'] : '';
        if ($token === '') {
            return false;
        }

        $tokenHash = hash('sha256', $token);

        return hash_equals($hash, $tokenHash) || hash_equals($previousHash, $tokenHash);
    }
}
