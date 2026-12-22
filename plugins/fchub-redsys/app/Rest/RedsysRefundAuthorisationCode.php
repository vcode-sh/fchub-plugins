<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRefundAuthorisationCode
{
    public static function normalizeOptional(?string $authorisationCode): ?string
    {
        if ($authorisationCode === null) {
            return null;
        }

        $authorisationCode = trim($authorisationCode);
        if ($authorisationCode === '') {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9]{1,6}$/', $authorisationCode) !== 1) {
            throw new \InvalidArgumentException('Redsys authorisation code must be 1 to 6 alphanumeric characters.');
        }

        return $authorisationCode;
    }

    /**
     * Normalize an authorisation code returned by Redsys in a REST response.
     * On declined operations Redsys sends placeholder plus signs ("++++++"),
     * which represent the absence of an authorisation code rather than an invalid payload.
     */
    public static function normalizeResponseOptional(?string $authorisationCode): ?string
    {
        if ($authorisationCode === null) {
            return null;
        }

        $decoded = trim(rawurldecode($authorisationCode));
        if ($decoded === '' || preg_match('/^\++$/', $decoded) === 1) {
            return null;
        }

        return self::normalizeOptional($decoded);
    }
}
