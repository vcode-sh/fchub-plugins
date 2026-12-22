<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Support\Constants;

final class RedsysRestConfiguration
{
    private const TEST_ENDPOINT = 'https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST';
    private const LIVE_ENDPOINT = 'https://sis.redsys.es/sis/rest/trataPeticionREST';

    private readonly string $merchantCode;
    private readonly string $terminal;
    private readonly string $signatureKey;
    private readonly string $endpoint;

    public function __construct(string $merchantCode, string $terminal, string $signatureKey, bool $liveMode = false)
    {
        $merchantCode = trim($merchantCode);
        if ($merchantCode === '' || preg_match('/^\d{1,9}$/', $merchantCode) !== 1) {
            throw new \InvalidArgumentException('Redsys merchant code must be 1 to 9 digits.');
        }

        $terminal = trim($terminal);
        if ($terminal === '' || preg_match('/^\d{1,3}$/', $terminal) !== 1) {
            throw new \InvalidArgumentException('Redsys terminal must be 1 to 3 digits.');
        }

        $signatureKey = trim($signatureKey);
        if ($signatureKey === '') {
            throw new \InvalidArgumentException('Redsys signature key is required for REST requests.');
        }

        $this->merchantCode = $merchantCode;
        $this->terminal = $terminal;
        $this->signatureKey = $signatureKey;
        $this->endpoint = $liveMode ? self::LIVE_ENDPOINT : self::TEST_ENDPOINT;
    }

    public static function fromSettings(RedsysSettings $settings): self
    {
        return new self(
            $settings->getMerchantCode(),
            $settings->getTerminal(),
            $settings->getSignatureKey(),
            $settings->getMode() !== 'test'
        );
    }

    public function merchantCode(): string
    {
        return $this->merchantCode;
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function signatureKey(): string
    {
        return $this->signatureKey;
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function signatureVersion(): string
    {
        return Constants::SIGNATURE_VERSION;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'merchantCode' => $this->merchantCode,
            'terminal' => $this->terminal,
            'signatureKey' => '[REDACTED]',
            'endpoint' => $this->endpoint,
        ];
    }
}
