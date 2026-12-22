<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysStoredCredential;

final class RedsysNotificationStoredCredentialExtractor
{
    private readonly RedsysNotificationPayloadReader $payloadReader;

    public function __construct(?RedsysNotificationPayloadReader $payloadReader = null)
    {
        $this->payloadReader = $payloadReader ?? new RedsysNotificationPayloadReader();
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function extract(array $payload): ?RedsysStoredCredential
    {
        $identifier = $this->payloadReader->read(
            $payload,
            ['Ds_Merchant_Identifier', 'DS_MERCHANT_IDENTIFIER']
        );

        if ($identifier === '') {
            return null;
        }

        return RedsysStoredCredential::fromNotificationPayload($payload);
    }
}
