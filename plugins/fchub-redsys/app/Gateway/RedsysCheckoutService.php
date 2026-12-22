<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysRedirectSigner;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntentBuilder;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;

final class RedsysCheckoutService
{
    private readonly RedsysCheckoutConfigurationValidator $configurationValidator;

    private readonly RedsysCheckoutContextPersister $contextPersister;

    private readonly RedsysCheckoutMerchantPayloadBuilder $merchantPayloadBuilder;

    private readonly RedsysSubscriptionTokenizationIntentBuilder $subscriptionIntentBuilder;

    public function __construct(
        private readonly RedsysSettings $settings,
        private readonly RedsysRedirectSigner $signer = new RedsysRedirectSigner(),
        ?RedsysCheckoutConfigurationValidator $configurationValidator = null,
        ?RedsysCheckoutContextPersister $contextPersister = null,
        ?RedsysCheckoutMerchantPayloadBuilder $merchantPayloadBuilder = null,
        ?RedsysSubscriptionTokenizationIntentBuilder $subscriptionIntentBuilder = null
    ) {
        $this->configurationValidator = $configurationValidator
            ?? new RedsysCheckoutConfigurationValidator($settings);
        $this->contextPersister = $contextPersister
            ?? new RedsysCheckoutContextPersister($settings);
        $this->merchantPayloadBuilder = $merchantPayloadBuilder
            ?? new RedsysCheckoutMerchantPayloadBuilder($settings);
        $this->subscriptionIntentBuilder = $subscriptionIntentBuilder
            ?? new RedsysSubscriptionTokenizationIntentBuilder($settings);
    }

    /**
     * @param object $order
     * @param object $transaction
     * @param object|null $subscription
     */
    public function prepare(object $order, object $transaction, ?object $subscription = null): string
    {
        $mode = $this->settings->getMode();

        $this->configurationValidator->assertReady($mode);
        $this->assertTransactionPayable($transaction, $subscription);

        $orderReference = $this->contextPersister->resolveOrderReference($order, $transaction, $subscription, $mode, true);
        $handoffToken = $this->contextPersister->issueHandoffAccessToken(
            $order,
            $transaction,
            $orderReference,
            $mode
        );

        return RedsysHandoffController::buildHandoffUrl(
            ObjectAccess::getString($transaction, 'uuid'),
            $handoffToken
        );
    }

    /**
     * @param object $order
     * @param object $transaction
     * @param object|null $subscription
     * @return array{
     *     action_url: string,
     *     order_reference: string,
     *     merchant_parameters: string,
     *     signature: string,
     *     fields: array<string, string>
     * }
     */
    public function buildHandoffPayload(object $order, object $transaction, ?object $subscription = null): array
    {
        $mode = $this->resolveHandoffMode($transaction);

        $this->configurationValidator->assertReady($mode);

        $orderReference = $this->contextPersister->resolveOrderReference($order, $transaction, $subscription, $mode, true);
        $intent = $this->resolveSubscriptionIntent($order, $transaction, $orderReference, $subscription);

        $merchantParameters = $this->merchantPayloadBuilder->build(
            $order,
            $transaction,
            $orderReference,
            $mode,
            $intent
        );
        $encodedParameters = RedsysMerchantParameters::encode($merchantParameters);
        $signature = $this->signer->createSignature(
            $this->settings->getSignatureKeyForMode($mode),
            $encodedParameters,
            $orderReference
        );

        $this->contextPersister->persistHandoffState(
            $order,
            $transaction,
            $orderReference,
            $encodedParameters,
            $mode
        );

        return [
            'action_url' => $this->settings->getRedirectEndpointForMode($mode),
            'order_reference' => $orderReference,
            'merchant_parameters' => $encodedParameters,
            'signature' => $signature,
            'fields' => [
                'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
                'Ds_MerchantParameters' => $encodedParameters,
                'Ds_Signature' => $signature,
            ],
        ];
    }

    private function resolveHandoffMode(object $transaction): string
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $storedMode = trim((string) ($meta[Constants::META_PAYMENT_MODE] ?? ''));

        if ($storedMode !== '') {
            return $this->settings->normalizeMode($storedMode);
        }

        return $this->settings->getMode();
    }

    private function assertTransactionPayable(object $transaction, ?object $subscription = null): void
    {
        $currency = ObjectAccess::getString($transaction, 'currency', 'EUR');
        try {
            RedsysCurrencyMap::toNumericIso($currency);
        } catch (\InvalidArgumentException) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translated exception text, not HTML output.
            throw new \InvalidArgumentException(
                sprintf(
                    /* translators: %s: ISO currency code. */
                    __('Redsys does not support the %s currency.', Constants::TEXT_DOMAIN),
                    strtoupper(trim($currency))
                )
            );
        }

        $wireAmount = RedsysCurrencyMap::toWireAmount(ObjectAccess::getInt($transaction, 'total'), $currency);
        $allowZeroTokenization = $subscription !== null && $this->settings->get('enable_recurring') === 'yes';

        if ($wireAmount < 0 || ($wireAmount === 0 && !$allowZeroTokenization)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translated exception text, not HTML output.
            throw new \RuntimeException(
                __(
                    'Redsys requires a positive payment amount. Free orders cannot be paid through Redsys.',
                    Constants::TEXT_DOMAIN
                )
            );
        }
    }

    private function resolveSubscriptionIntent(
        object $order,
        object $transaction,
        string $orderReference,
        ?object $subscription
    ): ?RedsysSubscriptionTokenizationIntent {
        if ($subscription !== null) {
            if ($this->settings->get('enable_recurring') !== 'yes') {
                return null;
            }

            $intent = $this->subscriptionIntentBuilder->build($subscription, $transaction, $orderReference);
            $this->contextPersister->persistSubscriptionIntentMetadata($order, $transaction, $intent);

            return $intent;
        }

        $metadata = $this->resolveStoredSubscriptionIntentMetadata($order, $transaction, $orderReference);

        if ($metadata === []) {
            return null;
        }

        return new RedsysSubscriptionTokenizationIntent(
            [
                'DS_MERCHANT_IDENTIFIER' => RedsysSubscriptionTokenizationIntentBuilder::MERCHANT_IDENTIFIER_REQUIRED,
                'DS_MERCHANT_COF_INI' => RedsysSubscriptionTokenizationIntentBuilder::COF_INITIAL,
                'DS_MERCHANT_COF_TYPE' => RedsysSubscriptionTokenizationIntentBuilder::COF_RECURRING,
            ],
            $metadata
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveStoredSubscriptionIntentMetadata(
        object $order,
        object $transaction,
        string $orderReference
    ): array {
        foreach (
            [
                ObjectAccess::getArray($transaction, 'meta')['redsys_subscription_intent'] ?? null,
                ObjectAccess::getArray($order, 'config')['redsys_subscription_intent'] ?? null,
            ] as $candidate
        ) {
            if (!is_array($candidate)) {
                continue;
            }

            $metadata = $this->normalizeStoredSubscriptionIntentMetadata($candidate);

            if ($metadata === []) {
                continue;
            }

            if (($metadata[RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] ?? '') !== $orderReference) {
                continue;
            }

            $storedTransactionUuid = $metadata[RedsysSubscriptionTokenizationIntent::META_TRANSACTION_UUID] ?? '';
            $transactionUuid = ObjectAccess::getString($transaction, 'uuid');

            if ($storedTransactionUuid !== '' && $transactionUuid !== '' && $storedTransactionUuid !== $transactionUuid) {
                continue;
            }

            return $metadata;
        }

        return [];
    }

    /**
     * @param array<string, mixed> $candidate
     * @return array<string, string>
     */
    private function normalizeStoredSubscriptionIntentMetadata(array $candidate): array
    {
        $metadata = [];

        foreach (
            [
                RedsysSubscriptionTokenizationIntent::META_PHASE,
                RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_ID,
                RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE,
                RedsysSubscriptionTokenizationIntent::META_TRANSACTION_UUID,
                RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE,
                RedsysSubscriptionTokenizationIntent::META_RENEWAL_CHANNEL,
            ] as $key
        ) {
            $value = isset($candidate[$key]) ? trim((string) $candidate[$key]) : '';

            if ($value !== '') {
                $metadata[$key] = $value;
            }
        }

        if (
            ($metadata[RedsysSubscriptionTokenizationIntent::META_PHASE] ?? '')
            !== RedsysSubscriptionTokenizationIntentBuilder::PHASE_INITIAL
        ) {
            return [];
        }

        if (($metadata[RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_ID] ?? '') === '') {
            return [];
        }

        if (($metadata[RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE] ?? '') === '') {
            return [];
        }

        return $metadata;
    }
}
