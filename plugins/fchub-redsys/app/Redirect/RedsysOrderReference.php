<?php

declare(strict_types=1);

namespace FChubRedsys\Redirect;

final class RedsysOrderReference
{
    public const LENGTH = 12;

    public static function fromTransaction(string $transactionUuid, int|string $orderId, int $attempt = 0): string
    {
        if ($attempt < 0) {
            throw new \InvalidArgumentException('Redsys order reference attempt must be non-negative.');
        }

        $attemptSuffix = $attempt > 0 ? '|attempt:' . $attempt : '';
        $prefix = str_pad(
            (string) (abs(crc32((string) $orderId . '|' . $transactionUuid . $attemptSuffix)) % 10000),
            4,
            '0',
            STR_PAD_LEFT
        );
        $suffix = strtoupper(
            substr(hash('sha256', $transactionUuid . '|' . (string) $orderId . $attemptSuffix), 0, self::LENGTH - 4)
        );

        return $prefix . $suffix;
    }

    public static function isValid(string $reference): bool
    {
        return preg_match('/\A[0-9]{4}[A-Za-z0-9]{0,8}\z/', $reference) === 1;
    }

    public static function assertValid(string $reference): void
    {
        if (!self::isValid($reference)) {
            throw new \InvalidArgumentException('Invalid Redsys order reference format.');
        }
    }
}
