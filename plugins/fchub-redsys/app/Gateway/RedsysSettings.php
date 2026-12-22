<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;

final class RedsysSettings extends BaseGatewaySettings
{
    public function __construct()
    {
        $this->methodHandler = Constants::SETTINGS_HANDLER;

        parent::__construct();
        $this->settings['payment_mode'] = $this->getMode();
    }

    /**
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        return [
            'is_active' => 'no',
            'payment_mode' => 'test',
            'checkout_label' => '',
            'checkout_logo' => '',
            'checkout_instructions' => '',
            'thank_you_page_instructions' => '',
            'enable_refunds' => 'no',
            'enable_recurring' => 'no',
            'test_merchant_code' => '',
            'test_terminal' => '',
            'test_signature_key' => '',
            'live_merchant_code' => '',
            'live_terminal' => '',
            'live_signature_key' => '',
        ];
    }

    public function isActive(): bool
    {
        return $this->get('is_active') === 'yes';
    }

    /**
     * @return string
     */
    public function getMode(): string
    {
        return $this->normalizeMode((string) (new StoreSettings())->get('order_mode'));
    }

    /**
     * @param mixed $key
     * @return mixed
     */
    public function get($key = '')
    {
        if ($key === '' || $key === null) {
            return $this->settings;
        }

        return array_key_exists($key, $this->settings) ? $this->settings[$key] : null;
    }

    public function normalizeMode(?string $mode): string
    {
        return strtolower(trim((string) $mode)) === 'live' ? 'live' : 'test';
    }

    public function getMerchantCode(): string
    {
        return $this->getMerchantCodeForMode($this->getMode());
    }

    public function getMerchantCodeForMode(?string $mode = null): string
    {
        return $this->getModeSettingValue('merchant_code', $mode);
    }

    public function getTerminal(): string
    {
        return $this->getTerminalForMode($this->getMode());
    }

    public function getTerminalForMode(?string $mode = null): string
    {
        return $this->getModeSettingValue('terminal', $mode);
    }

    public function getSignatureKey(): string
    {
        return $this->getSignatureKeyForMode($this->getMode());
    }

    public function getSignatureKeyForMode(?string $mode = null): string
    {
        return $this->getModeSettingValue('signature_key', $mode);
    }

    public function getRedirectEndpoint(): string
    {
        return $this->getRedirectEndpointForMode($this->getMode());
    }

    public function getRedirectEndpointForMode(?string $mode = null): string
    {
        return $this->resolveModeValue([
            'test' => Constants::REDIRECT_TEST_URL,
            'live' => Constants::REDIRECT_LIVE_URL,
        ], $mode);
    }

    public function getRestEndpoint(): string
    {
        return $this->getRestEndpointForMode($this->getMode());
    }

    public function getRestEndpointForMode(?string $mode = null): string
    {
        return $this->resolveModeValue([
            'test' => 'https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST',
            'live' => 'https://sis.redsys.es/sis/rest/trataPeticionREST',
        ], $mode);
    }

    private function getModeSettingValue(string $settingName, ?string $mode = null): string
    {
        return trim((string) $this->get($this->resolveModeValue([
            'test' => 'test_' . $settingName,
            'live' => 'live_' . $settingName,
        ], $mode)));
    }

    /**
     * @param array{test: string, live: string} $values
     */
    private function resolveModeValue(array $values, ?string $mode = null): string
    {
        return $values[$this->normalizeMode($mode ?? $this->getMode())];
    }
}
