<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysNotificationTransactionResolver
{
    public function __construct(
        private readonly RedsysTransactionLocator $locator,
        private readonly RedsysNotificationPayloadReader $payloadReader
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @return object|null
     */
    public function resolve(array $payload): ?object
    {
        $transactionHash = $this->payloadReader->read($payload, [
            'Ds_MerchantData',
            'DS_MERCHANTDATA',
            'DS_MERCHANT_MERCHANTDATA',
        ]);

        if ($transactionHash !== '') {
            $transaction = $this->locator->findByCurrentTransactionUuid($transactionHash);
            if ($transaction) {
                return $transaction;
            }

            $transaction = $this->locator->findByStoredTransactionUuid($transactionHash);
            if ($transaction) {
                return $transaction;
            }
        }

        $orderReference = $this->payloadReader->read($payload, ['Ds_Order', 'DS_ORDER']);

        if ($orderReference === '') {
            return null;
        }

        return $this->locator->findByOrderReference($orderReference);
    }
}
