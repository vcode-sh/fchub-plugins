<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;

final class RedsysCheckoutHandoffStatePersister
{
    private readonly RedsysCheckoutFieldStore $fieldStore;

    private readonly RedsysCheckoutContextStateBuilder $stateBuilder;

    public function __construct(
        private readonly RedsysSettings $settings,
        ?RedsysCheckoutFieldStore $fieldStore = null,
        ?RedsysCheckoutContextStateBuilder $stateBuilder = null,
        private readonly RedsysTransactionIndex $transactionIndex = new RedsysTransactionIndex()
    ) {
        $this->fieldStore = $fieldStore ?? new RedsysCheckoutFieldStore();
        $this->stateBuilder = $stateBuilder ?? new RedsysCheckoutContextStateBuilder();
    }

    public function persist(
        object $order,
        object $transaction,
        string $orderReference,
        string $encodedParameters,
        string $mode
    ): void {
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');
        $timestamp = gmdate('c');
        $merchantCode = $this->settings->getMerchantCodeForMode($mode);
        $terminal = $this->settings->getTerminalForMode($mode);
        $signatureKey = $this->settings->getSignatureKeyForMode($mode);
        $fingerprint = hash('sha256', implode('|', [
            $orderReference,
            $transactionUuid,
            $mode,
            $this->settings->getRedirectEndpointForMode($mode),
            $encodedParameters,
        ]));

        $existingTransactionMeta = ObjectAccess::getArray($transaction, 'meta');
        $existingOrderConfig = ObjectAccess::getArray($order, 'config');
        $existingHandoffAt = trim((string) (
            $existingTransactionMeta[Constants::META_HANDOFF_AT]
            ?? $existingOrderConfig[Constants::CONFIG_HANDOFF_AT]
            ?? ''
        ));
        $handoffIssuedAt = $existingHandoffAt !== '' ? $existingHandoffAt : $timestamp;

        $issuedReferences = $this->appendIssuedOrderReference($existingTransactionMeta, $orderReference);

        $this->fieldStore->persistTransactionMeta(
            $transaction,
            $this->stateBuilder->transactionState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                [
                    Constants::META_HANDOFF_AT => $handoffIssuedAt,
                    Constants::META_HANDOFF_RENDERED_AT => $timestamp,
                    Constants::META_REQUEST_FINGERPRINT => $fingerprint,
                    Constants::META_ISSUED_ORDER_REFERENCES => $issuedReferences,
                ]
            )
        );
        $this->fieldStore->persistOrderConfig(
            $order,
            $this->stateBuilder->orderState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                [
                    Constants::CONFIG_HANDOFF_AT => $handoffIssuedAt,
                    Constants::CONFIG_REQUEST_FINGERPRINT => $fingerprint,
                ]
            )
        );
        $this->transactionIndex->remember($orderReference, $transactionUuid);
    }

    public function issueAccessToken(
        object $order,
        object $transaction,
        string $orderReference,
        string $mode
    ): string {
        $token = bin2hex(random_bytes(16));
        $timestamp = gmdate('c');
        $merchantCode = $this->settings->getMerchantCodeForMode($mode);
        $terminal = $this->settings->getTerminalForMode($mode);
        $signatureKey = $this->settings->getSignatureKeyForMode($mode);

        $existingTransactionMeta = ObjectAccess::getArray($transaction, 'meta');
        $issuedReferences = $this->appendIssuedOrderReference($existingTransactionMeta, $orderReference);

        $this->fieldStore->syncTransactionMeta(
            $transaction,
            $this->stateBuilder->transactionState(
                $orderReference,
                ObjectAccess::getString($transaction, 'uuid'),
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                [
                    Constants::META_HANDOFF_AT => $timestamp,
                    Constants::META_HANDOFF_TOKEN => $token,
                    Constants::META_ISSUED_ORDER_REFERENCES => $issuedReferences,
                ]
            )
        );
        $this->fieldStore->syncOrderConfig(
            $order,
            $this->stateBuilder->orderState(
                $orderReference,
                ObjectAccess::getString($transaction, 'uuid'),
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                [
                    Constants::CONFIG_HANDOFF_AT => $timestamp,
                    Constants::CONFIG_HANDOFF_TOKEN => $token,
                ]
            )
        );

        $this->transactionIndex->remember(
            $orderReference,
            ObjectAccess::getString($transaction, 'uuid')
        );

        return $token;
    }

    /**
     * @param array<string, mixed> $existingMeta
     * @return list<string>
     */
    private function appendIssuedOrderReference(array $existingMeta, string $orderReference): array
    {
        $normalized = strtoupper(trim($orderReference));
        $references = [];

        $existing = $existingMeta[Constants::META_ISSUED_ORDER_REFERENCES] ?? [];
        if (is_array($existing)) {
            foreach ($existing as $candidate) {
                if (!is_scalar($candidate)) {
                    continue;
                }

                $candidateNormalized = strtoupper(trim((string) $candidate));
                if ($candidateNormalized !== '' && !in_array($candidateNormalized, $references, true)) {
                    $references[] = $candidateNormalized;
                }
            }
        }

        $previousActive = strtoupper(trim((string) ($existingMeta[Constants::META_ORDER_REFERENCE] ?? '')));
        if ($previousActive !== '' && !in_array($previousActive, $references, true)) {
            $references[] = $previousActive;
        }

        if ($normalized !== '' && !in_array($normalized, $references, true)) {
            $references[] = $normalized;
        }

        return array_slice($references, -10);
    }
}
