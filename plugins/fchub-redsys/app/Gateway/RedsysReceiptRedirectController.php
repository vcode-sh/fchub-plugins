<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

defined('ABSPATH') || exit;

final class RedsysReceiptRedirectController
{
    private readonly RedsysReceiptRedirectResolver $resolver;

    public function __construct(
        private readonly ?RedsysTransactionLocator $locator = null,
        private ?RedsysGateway $gateway = null,
        ?RedsysReceiptRedirectResolver $resolver = null
    ) {
        $this->resolver = $resolver ?? $this->buildResolver();
    }

    /**
     * @return void
     */
    public function maybeRedirect(): void
    {
        $redirectUrl = $this->resolveRedirectUrl();

        if ($redirectUrl === null) {
            return;
        }

        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        }

        wp_safe_redirect($redirectUrl);
        exit;
    }

    public function resolveRedirectUrl(): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fast-path guard before inspecting public Redsys receipt query parameters.
        if (
            !isset($_GET['method'], $_GET['trx_hash'])
            || !is_scalar($_GET['method'])
            || !is_scalar($_GET['trx_hash'])
        ) {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys receipt query parameter without a WordPress nonce.
        if (sanitize_text_field((string) wp_unslash((string) $_GET['method'])) !== Constants::GATEWAY_SLUG) {
            return null;
        }

        return $this->resolver->resolve($this->currentQuery(), $this->currentRequestUri());
    }

    private function buildResolver(): RedsysReceiptRedirectResolver
    {
        return new RedsysReceiptRedirectResolver(
            $this->locator ?? new RedsysTransactionLocator(),
            $this->gateway
        );
    }

    /**
     * @return array<string, string>
     */
    private function currentQuery(): array
    {
        $query = [];

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys receipt returns carry gateway/browser query parameters without a WordPress nonce.
        foreach ($_GET as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $queryKey = sanitize_text_field((string) wp_unslash((string) $key));

            if ($queryKey === '') {
                continue;
            }

            $rawValue = (string) wp_unslash((string) $value);
            $query[$queryKey] = in_array(
                $queryKey,
                ['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'],
                true
            ) ? trim($rawValue) : sanitize_text_field($rawValue);
        }

        return $query;
    }

    private function currentRequestUri(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys receipt returns are browser callbacks, not nonce-backed WordPress forms.
        return isset($_SERVER['REQUEST_URI'])
            ? wp_sanitize_redirect((string) wp_unslash((string) $_SERVER['REQUEST_URI']))
            : '';
    }
}
