<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Clock
{
    public function __construct(private ?\DateTimeImmutable $fixedNow = null)
    {
    }

    public function now(): \DateTimeImmutable
    {
        if ($this->fixedNow instanceof \DateTimeImmutable) {
            return $this->fixedNow;
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
