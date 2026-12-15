<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

defined('ABSPATH') || exit;

enum AdmissionState
{
    case LoggedOut;
    case VerificationPending;
    case Admitted;
}
