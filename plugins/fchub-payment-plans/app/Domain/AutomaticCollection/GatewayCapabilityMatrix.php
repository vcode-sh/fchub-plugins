<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\AutomaticCollection;

use FChubPaymentPlans\Storage\ScheduleRepository;

final readonly class GatewayCapabilityMatrix
{
    public function __construct(
        private GatewayCapabilityResolver $capabilities,
        private ?ScheduleRepository $schedules = null,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(string $selectedCollectionMode = 'prefer_auto'): array
    {
        $rows = [];

        foreach ($this->gatewayInstances() as $slug => $gateway) {
            if (! is_object($gateway)) {
                continue;
            }

            $enabled = $this->isEnabled($gateway);
            $supportsSubscriptions = $this->capabilities->supports($slug, GatewayCapability::Subscriptions);
            $behaviours = $this->collectionBehaviours($enabled, $supportsSubscriptions);

            $rows[] = [
                'slug' => $slug,
                'title' => $this->title($slug, $gateway),
                'enabled' => $enabled,
                'subscriptions_support' => $supportsSubscriptions,
                'selected_collection_mode' => $selectedCollectionMode,
                'selected_collection_behaviour' => $behaviours[$selectedCollectionMode] ?? $behaviours['prefer_auto'],
                'collection_behaviours' => $behaviours,
                'last_proof_result' => $this->lastProofResult($slug),
            ];
        }

        usort($rows, static fn (array $left, array $right): int => (string) $left['slug'] <=> (string) $right['slug']);

        return $rows;
    }

    /**
     * @return array<string, object>
     */
    private function gatewayInstances(): array
    {
        if (! class_exists('\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager')) {
            return [];
        }

        $manager = \FluentCart\App\Modules\PaymentMethods\Core\GatewayManager::getInstance();
        if (! is_object($manager) || ! method_exists($manager, 'all')) {
            return [];
        }

        $gateways = $manager->all();

        return is_array($gateways) ? array_filter($gateways, 'is_object') : [];
    }

    /**
     * @return array{manual_only: string, prefer_auto: string, require_auto: string}
     */
    private function collectionBehaviours(bool $enabled, bool $supportsSubscriptions): array
    {
        if (! $enabled) {
            return [
                'manual_only' => 'disabled',
                'prefer_auto' => 'disabled',
                'require_auto' => 'disabled',
            ];
        }

        return [
            'manual_only' => 'native_payment_link',
            'prefer_auto' => $supportsSubscriptions ? 'fluentcart_subscription' : 'native_payment_link',
            'require_auto' => $supportsSubscriptions ? 'fluentcart_subscription' : 'blocked',
        ];
    }

    private function isEnabled(object $gateway): bool
    {
        if (! method_exists($gateway, 'isEnabled')) {
            return true;
        }

        try {
            return $gateway->isEnabled() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function title(string $slug, object $gateway): string
    {
        foreach (['title', 'admin_title', 'label'] as $key) {
            $value = $this->gatewayMeta($gateway, $key);
            if ($value !== '') {
                return $value;
            }
        }

        return $slug;
    }

    private function gatewayMeta(object $gateway, string $key): string
    {
        if (! method_exists($gateway, 'getMeta')) {
            return '';
        }

        try {
            $value = $gateway->getMeta($key);
        } catch (\Throwable) {
            return '';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function lastProofResult(string $slug): array
    {
        $schedule = $this->schedules?->latestByPaymentMethod($slug);
        if (! is_array($schedule)) {
            return [
                'result' => 'not_proven',
                'schedule_uuid' => null,
                'status' => null,
                'collection_engine' => null,
                'updated_at_gmt' => null,
            ];
        }

        return [
            'result' => $this->proofResult($schedule),
            'schedule_uuid' => (string) ($schedule['uuid'] ?? ''),
            'status' => (string) ($schedule['status'] ?? ''),
            'collection_engine' => (string) ($schedule['collection_engine'] ?? ''),
            'updated_at_gmt' => $schedule['updated_at_gmt'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function proofResult(array $schedule): string
    {
        $status = (string) ($schedule['status'] ?? '');
        $engine = (string) ($schedule['collection_engine'] ?? '');

        if ($status === 'paid' && $engine === 'fluentcart_subscription') {
            return 'automatic_paid';
        }

        if ($status === 'paid') {
            return 'paid';
        }

        if ($engine === 'fluentcart_subscription' && in_array($status, ['auto_scheduled', 'processing'], true)) {
            return 'automatic_pending';
        }

        if ($engine === 'native_payment_link' && in_array($status, ['pending', 'due', 'manual_required', 'overdue'], true)) {
            return 'manual_fallback_ready';
        }

        if (in_array($status, ['failed', 'retry_scheduled'], true)) {
            return 'needs_recovery';
        }

        if (in_array($status, ['canceled', 'expired'], true)) {
            return 'terminal';
        }

        return 'in_progress';
    }
}
