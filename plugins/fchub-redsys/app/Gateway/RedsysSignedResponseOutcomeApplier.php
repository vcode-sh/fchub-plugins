<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use Closure;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysSignedResponseOutcomeApplier
{
    private readonly RedsysNotificationService $notificationService;
    private readonly RedsysDiagnosticsEventStore $diagnosticsEventStore;
    private readonly RedsysGatewayLogger $logger;

    private readonly RedsysSignedResponseDuplicateHandler $duplicateHandler;

    private readonly RedsysSignedResponseAuthorisedHandler $authorisedHandler;

    private readonly RedsysSignedResponseDeclinedHandler $declinedHandler;

    private readonly RedsysInitialSubscriptionActivator $subscriptionActivator;

    private readonly RedsysSignedResponseAttemptLock $attemptLock;

    public function __construct(
        RedsysSettings $settings,
        callable $updateOrderData,
        ?RedsysGatewayLogger $logger = null,
        ?RedsysNotificationService $notificationService = null,
        ?RedsysSignedResponseAttemptLock $attemptLock = null
    ) {
        $updateOrderData = $updateOrderData instanceof Closure
            ? $updateOrderData
            : Closure::fromCallable($updateOrderData);
        $logger = $logger ?? new RedsysGatewayLogger();
        $this->logger = $logger;
        $this->notificationService = $notificationService ?? new RedsysNotificationService($settings);
        $this->diagnosticsEventStore = new RedsysDiagnosticsEventStore();
        $this->duplicateHandler = new RedsysSignedResponseDuplicateHandler(
            $this->notificationService,
            $logger
        );
        $this->authorisedHandler = new RedsysSignedResponseAuthorisedHandler(
            $updateOrderData,
            $logger
        );
        $this->declinedHandler = new RedsysSignedResponseDeclinedHandler($logger);
        $this->subscriptionActivator = new RedsysInitialSubscriptionActivator();
        $this->attemptLock = $attemptLock ?? new RedsysSignedResponseAttemptLock();
    }

    /**
     * @return array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>}
     */
    public function apply(RedsysSignedResponseContext $context, string $source = 'ipn'): array
    {
        $transaction = $context->transaction;
        $payload = $context->payload;
        $responseCode = $context->responseCode;
        $transactionType = $this->readTransactionType($payload);
        $isAuthorised = RedsysResponseCodes::isPaymentAuthorised($responseCode);

        if (!$this->attemptLock->acquire($transaction)) {
            throw new RedsysNotificationException('Notification already processing', 409);
        }

        try {
            $transaction = $this->refreshTransaction($transaction);

            if ($transactionType === '3') {
                return $this->handleRefundNotification($transaction, $payload, $responseCode, $source);
            }

            if ($transactionType === '9') {
                return $this->handleCancellationNotification($transaction, $payload, $responseCode, $source);
            }

            $transactionStatus = ObjectAccess::getString($transaction, 'status');
            $isSettledTransaction = in_array(
                $transactionStatus,
                [Status::TRANSACTION_SUCCEEDED, 'refunded', 'partially_refunded'],
                true
            ) || $this->hasPriorAuthorisedRecord($transaction);

            if ($isSettledTransaction) {
                $this->duplicateHandler->apply($transaction, $payload, $responseCode, $source);

                if (ObjectAccess::getString($transaction, 'status') === Status::TRANSACTION_SUCCEEDED) {
                    $this->subscriptionActivator->activate($transaction);
                }

                $this->recordNotification('duplicate', $responseCode, $source, $transaction);

                return $this->buildResult('OK', $transaction, $payload, $responseCode);
            }

            $orderAlreadyPaid = !$isAuthorised && $this->isOrderAlreadyPaid($transaction);

            $this->notificationService->enrichTransactionMeta(
                $transaction,
                $payload,
                $isAuthorised && $source !== 'browser_return',
                $isAuthorised && $source === 'browser_return',
                !$orderAlreadyPaid
            );

            if (!$isAuthorised) {
                $this->declinedHandler->apply($transaction, $responseCode, $source);
                $this->recordNotification(
                    $orderAlreadyPaid ? 'late_decline_ignored' : 'declined',
                    $responseCode,
                    $source,
                    $transaction
                );

                return $this->buildResult('KO', $transaction, $payload, $responseCode);
            }

            $this->authorisedHandler->apply($transaction, $payload, $source);
            $this->recordNotification(
                $source === 'browser_return' ? 'browser_return_reconciled' : 'authorised',
                $responseCode,
                $source,
                $transaction
            );
        } finally {
            $this->attemptLock->release($transaction);
        }

        return $this->buildResult('OK', $transaction, $payload, $responseCode);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>}
     */
    private function handleRefundNotification(
        object $transaction,
        array $payload,
        string $responseCode,
        string $source
    ): array {
        $isRefundAuthorised = RedsysResponseCodes::isRefundAuthorised($responseCode);
        $orderReference = sanitize_text_field((string) ($payload['Ds_Order'] ?? $payload['DS_ORDER'] ?? ''));

        $this->logger->log(
            $isRefundAuthorised
                ? __('Redsys refund notification received', Constants::TEXT_DOMAIN)
                : __('Redsys refund notification declined', Constants::TEXT_DOMAIN),
            sprintf(
                'Redsys reported refund response code %1$s (%2$s) for order reference %3$s.',
                $responseCode,
                RedsysResponseCodes::describe($responseCode),
                $orderReference
            ),
            $transaction,
            $isRefundAuthorised ? 'info' : 'warning',
            ['source' => $source]
        );

        $this->recordNotification(
            $isRefundAuthorised ? 'refund_acknowledged' : 'refund_declined',
            $responseCode,
            $source,
            $transaction
        );

        return $this->buildResult($isRefundAuthorised ? 'OK' : 'KO', $transaction, $payload, $responseCode);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>}
     */
    private function handleCancellationNotification(
        object $transaction,
        array $payload,
        string $responseCode,
        string $source
    ): array {
        $isCancellationAuthorised = RedsysResponseCodes::isCancellationAuthorised($responseCode);
        $orderReference = sanitize_text_field((string) ($payload['Ds_Order'] ?? $payload['DS_ORDER'] ?? ''));

        $this->logger->log(
            $isCancellationAuthorised
                ? __('Redsys cancellation notification received', Constants::TEXT_DOMAIN)
                : __('Redsys cancellation notification declined', Constants::TEXT_DOMAIN),
            sprintf(
                'Redsys reported cancellation response code %1$s (%2$s) for order reference %3$s.',
                $responseCode,
                RedsysResponseCodes::describe($responseCode),
                $orderReference
            ),
            $transaction,
            $isCancellationAuthorised ? 'info' : 'warning',
            ['source' => $source]
        );

        $this->recordNotification(
            $isCancellationAuthorised ? 'cancellation_acknowledged' : 'cancellation_declined',
            $responseCode,
            $source,
            $transaction
        );

        return $this->buildResult($isCancellationAuthorised ? 'OK' : 'KO', $transaction, $payload, $responseCode);
    }

    private function refreshTransaction(object $transaction): object
    {
        if (method_exists($transaction, 'refresh')) {
            try {
                $transaction->refresh();
            } catch (\Throwable) {
                return $transaction;
            }

            return $transaction;
        }

        if ($transaction instanceof OrderTransaction) {
            $transactionId = ObjectAccess::getInt($transaction, 'id');
            if ($transactionId > 0) {
                $fresh = OrderTransaction::query()->where('id', $transactionId)->first();
                if (is_object($fresh)) {
                    return $fresh;
                }
            }
        }

        return $transaction;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function readTransactionType(array $payload): string
    {
        foreach (['Ds_TransactionType', 'DS_TRANSACTIONTYPE'] as $key) {
            if (array_key_exists($key, $payload) && is_scalar($payload[$key])) {
                return trim((string) $payload[$key]);
            }
        }

        return '';
    }

    private function isOrderAlreadyPaid(object $transaction): bool
    {
        $order = ObjectAccess::get($transaction, 'order');
        if (!is_object($order)) {
            return false;
        }

        $paymentStatus = strtolower(trim(ObjectAccess::getString($order, 'payment_status')));
        $orderStatus = strtolower(trim(ObjectAccess::getString($order, 'status')));

        return in_array(
            $paymentStatus,
            [Status::PAYMENT_PAID, 'partially_refunded', 'refunded'],
            true
        ) || $orderStatus === Status::ORDER_COMPLETED;
    }

    private function hasPriorAuthorisedRecord(object $transaction): bool
    {
        if (trim(ObjectAccess::getString($transaction, 'vendor_charge_id')) === '') {
            return false;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $orderReference = trim((string) ($meta[Constants::META_ORDER_REFERENCE] ?? ''));
        $responseCode = trim((string) ($meta[Constants::META_RESPONSE_CODE] ?? ''));

        return $orderReference !== '' && RedsysResponseCodes::isPaymentAuthorised($responseCode);
    }

    private function recordNotification(
        string $status,
        string $responseCode,
        string $source,
        object $transaction
    ): void {
        $this->diagnosticsEventStore->storeLastNotification(
            $source === 'browser_return'
                ? __('Redsys browser return received', Constants::TEXT_DOMAIN)
                : __('Redsys callback received', Constants::TEXT_DOMAIN),
            RedsysResponseCodes::describe($responseCode),
            [
                'status' => $status,
                'code' => $responseCode,
                'source' => $source,
                'summary' => RedsysResponseCodes::describe($responseCode),
            ],
            $transaction
        );
    }

    /**
     * @param 'OK'|'KO' $status
     * @param array<string, mixed> $payload
     * @return array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>}
     */
    private function buildResult(
        string $status,
        object $transaction,
        array $payload,
        string $responseCode
    ): array {
        return [
            'status' => $status,
            'response_code' => $responseCode,
            'transaction' => $transaction,
            'payload' => $payload,
        ];
    }
}
