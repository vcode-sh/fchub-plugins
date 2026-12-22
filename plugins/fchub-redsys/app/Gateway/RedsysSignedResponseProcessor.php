<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysSignedResponseProcessor
{
    private readonly RedsysSignedResponseContextResolver $contextResolver;

    private readonly RedsysSignedResponseOutcomeApplier $outcomeApplier;

    private readonly RedsysBrowserReturnRecovery $browserReturnRecovery;

    public function __construct(
        RedsysSettings $settings,
        callable $updateOrderData,
        ?RedsysGatewayLogger $logger = null,
        ?RedsysNotificationService $notificationService = null,
        ?RedsysTransactionLocator $locator = null
    ) {
        $logger ??= new RedsysGatewayLogger();
        $notificationService ??= new RedsysNotificationService($settings);
        $locator ??= new RedsysTransactionLocator();

        $this->contextResolver = new RedsysSignedResponseContextResolver(
            $settings,
            $logger,
            $notificationService,
            $locator
        );
        $this->outcomeApplier = new RedsysSignedResponseOutcomeApplier(
            $settings,
            $updateOrderData,
            $logger,
            $notificationService
        );
        $this->browserReturnRecovery = new RedsysBrowserReturnRecovery(
            $this->contextResolver,
            $this->outcomeApplier,
            $logger
        );
    }

    /**
     * @param array<string, mixed> $request
     * @return array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>}
     */
    public function processSignedResponse(
        array $request,
        string $source = 'ipn',
        ?object $expectedTransaction = null
    ): array {
        $context = $this->contextResolver->resolve($request, $expectedTransaction);

        return $this->outcomeApplier->apply($context, $source);
    }

    /**
     * @param array<string, mixed> $request
     */
    public function reconcileBrowserReturn(array $request, string $requestedHash): bool
    {
        return $this->browserReturnRecovery->reconcile($request, $requestedHash);
    }
}
