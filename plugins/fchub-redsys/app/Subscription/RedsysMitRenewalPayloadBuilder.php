<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Redirect\RedsysCurrencyMap;

final class RedsysMitRenewalPayloadBuilder
{
    private readonly ?RedsysRecurringScaffoldGuard $guard;

    public function __construct(
        private readonly ?RedsysSettings $settings = null
    ) {
        $this->guard = $settings !== null ? new RedsysRecurringScaffoldGuard($settings) : null;
    }

    public function build(RedsysMitRenewalContext $context, RedsysStoredCredential $credential): RedsysMitRenewalPayload
    {
        [$merchantCode, $terminal] = $this->resolveMerchantConfiguration($context);
        $cofTransactionId = $this->resolveCofTransactionId($credential);
        if (RedsysCurrencyMap::isZeroDecimal($context->currency) && $context->amount % 100 !== 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal amount must use the smallest whole unit of the currency.');
        }

        $wireAmount = RedsysCurrencyMap::toWireAmount($context->amount, $context->currency);

        if ($wireAmount <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal amount must be positive in gateway currency units.');
        }

        if (strlen((string) $wireAmount) > 12) {
            throw new \InvalidArgumentException('Redsys MIT renewal amount cannot exceed 12 digits.');
        }

        $merchantParameters = [
            'DS_MERCHANT_AMOUNT' => (string) $wireAmount,
            'DS_MERCHANT_ORDER' => $context->orderReference,
            'DS_MERCHANT_MERCHANTCODE' => $merchantCode,
            'DS_MERCHANT_CURRENCY' => RedsysCurrencyMap::toNumericIso($context->currency),
            'DS_MERCHANT_TRANSACTIONTYPE' => '0',
            'DS_MERCHANT_TERMINAL' => $terminal,
            'DS_MERCHANT_IDENTIFIER' => $credential->merchantIdentifier(),
            'DS_MERCHANT_COF_INI' => RedsysSubscriptionTokenizationIntentBuilder::COF_SUCCESSIVE,
            'DS_MERCHANT_COF_TYPE' => RedsysSubscriptionTokenizationIntentBuilder::COF_RECURRING,
            'DS_MERCHANT_COF_TXNID' => $cofTransactionId,
            'DS_MERCHANT_EXCEP_SCA' => 'MIT',
            'DS_MERCHANT_DIRECTPAYMENT' => 'true',
            'DS_MERCHANT_PRODUCTDESCRIPTION' => $this->buildDescription($context),
        ];

        return new RedsysMitRenewalPayload(
            $merchantParameters,
            array_filter([
                'subscription_reference' => $context->subscriptionReference,
                'order_reference' => $context->orderReference,
                'attempt' => (string) $context->attempt,
                'mode' => 'merchant_initiated',
                'payment_mode' => $context->mode(),
            ], static fn (string|null $value): bool => $value !== null)
        );
    }

    private function buildDescription(RedsysMitRenewalContext $context): string
    {
        $description = $context->description !== ''
            ? $context->description
            : 'Subscription renewal ' . $context->subscriptionReference;

        return mb_substr($description, 0, 125);
    }

    private function resolveCofTransactionId(RedsysStoredCredential $credential): string
    {
        $cofTransactionId = $credential->cofTransactionId();

        if ($cofTransactionId === null) {
            throw new \RuntimeException(
                'Redsys MIT renewal stored credential is missing the COF transaction id.'
            );
        }

        return $cofTransactionId;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveMerchantConfiguration(RedsysMitRenewalContext $context): array
    {
        if ($context->merchantCode() !== null && $context->terminal() !== null) {
            return [$context->merchantCode(), $context->terminal()];
        }

        if ($this->settings === null || $this->guard === null) {
            throw new \RuntimeException(
                'Redsys MIT renewal runtime context is incomplete. Merchant code and terminal are required.'
            );
        }

        $this->guard->assertReady();

        return [$this->settings->getMerchantCode(), $this->settings->getTerminal()];
    }
}
