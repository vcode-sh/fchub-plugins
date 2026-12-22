<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

enum LatePurchasePolicy: string
{
    case PayFullNow = 'pay_full_now';
    case BlockCheckout = 'block_checkout';
    case DepositWithImmediateBalanceLink = 'deposit_with_immediate_balance_link';

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
