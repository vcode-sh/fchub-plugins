<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Settings;

use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Constants;

final class PluginSettingsRepository
{
    /**
     * @return array{allow_full_payment_upfront: bool}
     */
    public function all(): array
    {
        return $this->normalize(get_option(Constants::OPTION_SETTINGS, []));
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{allow_full_payment_upfront: bool}
     */
    public function save(array $settings): array
    {
        $normalized = $this->normalize($settings);
        update_option(Constants::OPTION_SETTINGS, $normalized, false);
        ProductPlanConfigRepository::invalidateTransients();

        return $normalized;
    }

    public function allowFullPaymentUpfront(): bool
    {
        return $this->all()['allow_full_payment_upfront'];
    }

    /**
     * @param array<string, mixed>|mixed $settings
     * @return array{allow_full_payment_upfront: bool}
     */
    private function normalize(mixed $settings): array
    {
        $settings = is_array($settings) ? $settings : [];

        return [
            'allow_full_payment_upfront' => array_key_exists('allow_full_payment_upfront', $settings)
                ? ! empty($settings['allow_full_payment_upfront'])
                : true,
        ];
    }
}
