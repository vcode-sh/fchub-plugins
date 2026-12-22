<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;

final class RedsysNotificationStoredModeResolver
{
    public function __construct(private readonly RedsysSettings $settings)
    {
    }

    public function resolve(?object $transaction): string
    {
        if (!is_object($transaction)) {
            return $this->settings->getMode();
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $storedMode = trim((string) ($meta[Constants::META_PAYMENT_MODE] ?? ''));

        if ($storedMode !== '') {
            return $this->settings->normalizeMode($storedMode);
        }

        $order = ObjectAccess::get($transaction, 'order');
        if (is_object($order)) {
            $config = ObjectAccess::getArray($order, 'config');
            $storedMode = trim((string) ($config[Constants::CONFIG_PAYMENT_MODE] ?? ''));

            if ($storedMode !== '') {
                return $this->settings->normalizeMode($storedMode);
            }
        }

        return $this->settings->getMode();
    }
}
