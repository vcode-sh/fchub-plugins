<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRestRequest
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $orderReference,
        private readonly string $merchantParameters,
        private readonly string $signature,
        private readonly string $signatureVersion
    ) {
        if (trim($endpoint) === '') {
            throw new \InvalidArgumentException('Redsys REST endpoint is required.');
        }

        if (trim($merchantParameters) === '') {
            throw new \InvalidArgumentException('Redsys REST merchant parameters are required.');
        }

        if (trim($signature) === '') {
            throw new \InvalidArgumentException('Redsys REST signature is required.');
        }
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function orderReference(): string
    {
        return $this->orderReference;
    }

    public function merchantParameters(): string
    {
        return $this->merchantParameters;
    }

    public function signature(): string
    {
        return $this->signature;
    }

    public function signatureVersion(): string
    {
        return $this->signatureVersion;
    }

    /**
     * @return array<string, string>
     */
    public function payload(): array
    {
        return [
            'Ds_SignatureVersion' => $this->signatureVersion,
            'Ds_MerchantParameters' => $this->merchantParameters,
            'Ds_Signature' => $this->signature,
        ];
    }

    public function body(): string
    {
        return json_encode($this->payload(), JSON_THROW_ON_ERROR);
    }
}
