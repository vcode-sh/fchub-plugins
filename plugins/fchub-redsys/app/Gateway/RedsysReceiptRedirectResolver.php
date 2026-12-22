<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysReceiptRedirectResolver
{
    private readonly RedsysReceiptRequestClassifier $requestClassifier;
    private readonly RedsysReceiptCanonicalHashResolver $canonicalHashResolver;
    private readonly RedsysReceiptRedirectUrlBuilder $redirectUrlBuilder;
    private ?RedsysGateway $gateway;

    public function __construct(
        RedsysTransactionLocator $locator = new RedsysTransactionLocator(),
        ?RedsysGateway $gateway = null,
        ?RedsysReceiptRequestClassifier $requestClassifier = null,
        ?RedsysReceiptCanonicalHashResolver $canonicalHashResolver = null,
        ?RedsysReceiptRedirectUrlBuilder $redirectUrlBuilder = null
    ) {
        $this->gateway = $gateway;
        $this->requestClassifier = $requestClassifier ?? new RedsysReceiptRequestClassifier();
        $this->canonicalHashResolver = $canonicalHashResolver ?? new RedsysReceiptCanonicalHashResolver($locator);
        $this->redirectUrlBuilder = $redirectUrlBuilder ?? new RedsysReceiptRedirectUrlBuilder($this->requestClassifier);
    }

    /**
     * @param array<string, mixed> $query
     */
    public function resolve(array $query, string $requestUri): ?string
    {
        $requestedHash = $this->requestClassifier->requestedHash($query);

        if (!$this->requestClassifier->isReceiptRequest($query) || $requestedHash === '') {
            return null;
        }

        if ($this->requestClassifier->hasSignedReturnParameters($query)) {
            $this->gateway()->reconcileBrowserReturn($query, $requestedHash);
        }

        $hasTransientParameters = $this->requestClassifier->hasTransientReturnParameters($query);
        $canonicalHash = $this->canonicalHashResolver->resolve($requestedHash);
        if ($canonicalHash === null) {
            return $hasTransientParameters
                ? $this->redirectUrlBuilder->build($query, $requestUri, $requestedHash)
                : null;
        }

        if ($canonicalHash !== $requestedHash || $hasTransientParameters) {
            return $this->redirectUrlBuilder->build($query, $requestUri, $canonicalHash);
        }

        return null;
    }

    private function gateway(): RedsysGateway
    {
        return $this->gateway ??= new RedsysGateway();
    }
}
