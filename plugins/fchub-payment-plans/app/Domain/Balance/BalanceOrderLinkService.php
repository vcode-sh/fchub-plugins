<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Payments\PaymentHelper;

final class BalanceOrderLinkService
{
    public function __construct(
        private readonly ScheduleRepository $schedules,
        private readonly BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
    ) {
    }

    /**
     * The link to use wherever the customer may be signed out: emails, smart codes, the receipt page and a link that
     * staff copy. The token opens this one balance, whether or not the customer has an account; FluentCart creates
     * accounts for guests, who then do not know that they have one.
     *
     * @param array<string, mixed> $schedule
     */
    public function withGuestToken(string $url, array $schedule): string
    {
        return $url !== '' ? $this->appendGuestToken($url, $this->ensureGuestToken($schedule)['token']) : '';
    }

    /**
     * Only the token's hash is stored. The token itself is derived from the site's secret keys, so every email carries
     * the same one. Once those keys change it is a different token; the replaced hash stays valid, and with it the
     * links already sent.
     *
     * @param array<string, mixed> $schedule
     * @return array{schedule: array<string, mixed>, token: string}
     */
    public function ensureGuestToken(array $schedule): array
    {
        $version = $this->guestTokenVersion($schedule);
        $token = $this->deriveGuestToken($schedule, $version);
        $existingHash = $this->guestTokenHash($schedule);

        if ($existingHash !== '' && hash_equals($existingHash, hash('sha256', $token))) {
            return ['schedule' => $schedule, 'token' => $token];
        }

        $updated = $this->persistGuestToken($schedule, $token, $version, $existingHash);

        return [
            'schedule' => $updated,
            'token' => $token,
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array{schedule: array<string, mixed>, token: string}
     */
    public function rotateGuestToken(array $schedule): array
    {
        $nextVersion = $this->guestTokenVersion($schedule) + 1;
        $token = $this->deriveGuestToken($schedule, $nextVersion);
        $updated = $this->persistGuestToken($schedule, $token, $nextVersion);

        return [
            'schedule' => $updated,
            'token' => $token,
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    public function seedGuestTokenHash(array $schedule): array
    {
        if ($this->guestTokenHash($schedule) !== '') {
            return $schedule;
        }

        $version = $this->guestTokenVersion($schedule);
        $token = $this->deriveGuestToken($schedule, $version);

        return $this->persistGuestToken($schedule, $token, $version);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function paymentLink(array $schedule): string
    {
        $orderId = (int) ($schedule['balance_order_id'] ?? 0);
        if ($orderId <= 0 || ! class_exists(Order::class)) {
            return '';
        }

        $order = Order::find($orderId);
        if (! $order instanceof Order) {
            return '';
        }

        return PaymentHelper::getCustomPaymentLink((string) $order->uuid);
    }

    private function appendGuestToken(string $url, string $token): string
    {
        if ($url === '' || $token === '') {
            return $url;
        }

        return add_query_arg([Constants::BALANCE_GUEST_TOKEN_QUERY_ARG => $token], $url);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function guestTokenHash(array $schedule): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        $hash = $balanceOrder['guest_token_hash'] ?? ($config['guest_token_hash'] ?? '');

        return is_string($hash) ? $hash : '';
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function persistGuestToken(array $schedule, string $token, int $version, string $previousHash = ''): array
    {
        $resolved = $this->policy->resolveForSchedule($schedule);
        $config = $this->policy->withPersistedBalanceOrderConfig(
            $resolved['config'],
            $resolved,
            null,
            hash('sha256', $token),
        );
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];
        $balanceOrder['guest_token_version'] = max(1, $version);
        if ($previousHash !== '') {
            $balanceOrder['previous_guest_token_hash'] = $previousHash;
        }
        $config[Constants::BALANCE_ORDER_CONFIG_KEY] = $balanceOrder;

        return $this->persistSchedule($schedule, $config, $resolved['expires_at_gmt']);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function guestTokenVersion(array $schedule): int
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];
        $version = $balanceOrder['guest_token_version'] ?? 1;

        return is_numeric($version) && (int) $version > 0 ? (int) $version : 1;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function deriveGuestToken(array $schedule, int $version): string
    {
        $uuid = is_scalar($schedule['uuid'] ?? null) ? trim((string) $schedule['uuid']) : '';
        $scheduleId = (int) ($schedule['id'] ?? 0);
        $payload = sprintf('fchub_payment_plan_guest_token|%s|%d|%d', $uuid, $scheduleId, max(1, $version));

        return substr(hash_hmac('sha256', $payload, $this->signingSecret()), 0, 48);
    }

    private function signingSecret(): string
    {
        if (function_exists('wp_salt')) {
            return (string) wp_salt('auth');
        }

        if (defined('AUTH_KEY') && is_scalar(AUTH_KEY) && trim((string) AUTH_KEY) !== '') {
            return (string) AUTH_KEY;
        }

        return 'fchub-payment-plans-guest-token-fallback-key';
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function persistSchedule(array $schedule, array $config, string $expiresAtGmt): array
    {
        $scheduleId = (int) ($schedule['id'] ?? 0);
        if ($scheduleId <= 0) {
            $schedule['config'] = $config;
            $schedule['expires_at_gmt'] = $expiresAtGmt;

            return $schedule;
        }

        $this->schedules->update($scheduleId, [
            'config' => $config,
            'expires_at_gmt' => $expiresAtGmt,
        ]);

        return $this->schedules->find($scheduleId) ?? array_replace($schedule, [
            'config' => $config,
            'expires_at_gmt' => $expiresAtGmt,
        ]);
    }
}
