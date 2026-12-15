<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

defined('ABSPATH') || exit;

/** The gate's verdict plus FluentCart's markup to print first (login box, verification or claim notice). */
final readonly class Admission
{
    public function __construct(public AdmissionState $state, public string $html)
    {
    }
}
