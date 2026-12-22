<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysBrowserReturnRecovery
{
    private readonly RedsysSignedResponseContextResolver $contextResolver;

    private readonly RedsysSignedResponseOutcomeApplier $outcomeApplier;

    private readonly RedsysGatewayLogger $logger;

    private readonly RedsysDiagnosticsEventStore $diagnosticsEventStore;

    public function __construct(
        RedsysSignedResponseContextResolver $contextResolver,
        RedsysSignedResponseOutcomeApplier $outcomeApplier,
        ?RedsysGatewayLogger $logger = null,
        ?RedsysDiagnosticsEventStore $diagnosticsEventStore = null
    ) {
        $this->contextResolver = $contextResolver;
        $this->outcomeApplier = $outcomeApplier;
        $this->logger = $logger ?? new RedsysGatewayLogger();
        $this->diagnosticsEventStore = $diagnosticsEventStore ?? new RedsysDiagnosticsEventStore();
    }

    /**
     * @param array<string, mixed> $request
     */
    public function reconcile(array $request, string $requestedHash): bool
    {
        if (!$this->contextResolver->hasSignedResultEnvelope($request)) {
            return false;
        }

        $expectedTransaction = $this->contextResolver->resolveExpectedBrowserReturnTransaction($requestedHash);
        if (!$expectedTransaction) {
            return false;
        }

        try {
            $context = $this->contextResolver->resolve($request, $expectedTransaction);
            $this->outcomeApplier->apply($context, 'browser_return');

            return true;
        } catch (RedsysNotificationException | \InvalidArgumentException $exception) {
            $this->diagnosticsEventStore->storeLastError(
                __('Redsys browser return fallback failed', Constants::TEXT_DOMAIN),
                $exception->getMessage(),
                [
                    'status' => 'warning',
                    'code' => 'browser_return_fallback_failed',
                    'source' => 'browser_return',
                ],
                $expectedTransaction
            );
            $this->logger->log(
                __('Redsys browser return fallback failed', Constants::TEXT_DOMAIN),
                $exception->getMessage(),
                $expectedTransaction,
                'warning',
                [
                    'source' => 'browser_return',
                ]
            );

            return false;
        }
    }
}
