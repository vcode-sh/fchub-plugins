<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysSettingsSelfCheck
{
    public function __construct(
        private readonly RedsysSettings $settings,
        private readonly RedsysCallbackUrlProviderInterface $callbackUrlProvider = new RedsysPaymentHelperCallbackUrlProvider()
    ) {
    }

    public function inspect(
        ?string $mode = null,
        ?RedsysSettingsSelfCheckHttpClientInterface $httpClient = null
    ): RedsysSettingsSelfCheckResult {
        $resolvedMode = $this->settings->normalizeMode($mode ?? $this->settings->getMode());
        $callbackUrl = trim($this->callbackUrlProvider->getCallbackUrl());

        $checks = [
            $this->validateMerchantCode($resolvedMode),
            $this->validateTerminal($resolvedMode),
            $this->validateSignatureKey($resolvedMode),
        ];

        $callbackUrlCheck = $this->inspectCallbackUrl($callbackUrl);
        $checks[] = $callbackUrlCheck;
        $checks[] = $this->probeCallbackUrl($callbackUrl, $callbackUrlCheck['status'], $httpClient);

        return new RedsysSettingsSelfCheckResult($resolvedMode, $callbackUrl, $checks);
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function validateMerchantCode(string $mode): array
    {
        return $this->validateCredential(
            $mode,
            'merchant_code',
            'Merchant code',
            $this->settings->getMerchantCodeForMode($mode),
            '/^\d{1,9}$/',
            'must be 1 to 9 digits.'
        );
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function validateTerminal(string $mode): array
    {
        $terminal = $this->settings->getTerminalForMode($mode);
        $baseCheck = $this->validateCredential(
            $mode,
            'terminal',
            'Terminal',
            $terminal,
            '/^\d{1,3}$/',
            'must be 1 to 3 digits.'
        );

        if ($baseCheck['status'] !== RedsysSettingsSelfCheckResult::STATUS_OK) {
            return $baseCheck;
        }

        if ((int) trim($terminal) <= 0) {
            return $this->buildCheck(
                'terminal',
                'Terminal',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                sprintf('%s terminal must be between 1 and 999.', ucfirst($mode)),
                [
                    'mode' => $mode,
                    'setting_key' => $mode . '_terminal',
                    'missing' => false,
                    'value' => trim($terminal),
                ]
            );
        }

        return $baseCheck;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function validateSignatureKey(string $mode): array
    {
        $baseCheck = $this->validateCredential(
            $mode,
            'signature_key',
            'Signature key',
            $this->settings->getSignatureKeyForMode($mode)
        );

        if ($baseCheck['status'] !== RedsysSettingsSelfCheckResult::STATUS_OK) {
            return $baseCheck;
        }

        $rawKey = $this->settings->getSignatureKeyForMode($mode);
        $trimmedKey = trim($rawKey);

        if (preg_match('/\s/', $trimmedKey) === 1) {
            return $this->buildCheck(
                'signature_key',
                'Signature key',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                sprintf('%s signature key contains whitespace characters.', ucfirst($mode)),
                [
                    'mode' => $mode,
                    'setting_key' => $mode . '_signature_key',
                    'missing' => false,
                ]
            );
        }

        if (strlen($trimmedKey) < 16) {
            return $this->buildCheck(
                'signature_key',
                'Signature key',
                RedsysSettingsSelfCheckResult::STATUS_WARNING,
                sprintf(
                    '%s signature key is shorter than 16 characters. Redsys HMAC_SHA512_V2 keys are normally 32-character strings.',
                    ucfirst($mode)
                ),
                [
                    'mode' => $mode,
                    'setting_key' => $mode . '_signature_key',
                    'missing' => false,
                ]
            );
        }

        return $baseCheck;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function validateCredential(
        string $mode,
        string $settingSuffix,
        string $label,
        string $value,
        ?string $pattern = null,
        ?string $patternMessage = null
    ): array {
        $settingKey = $mode . '_' . $settingSuffix;
        $normalisedValue = trim($value);

        if ($normalisedValue === '') {
            return $this->buildCheck(
                $settingSuffix,
                $label,
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                sprintf('%s %s is missing.', ucfirst($mode), strtolower($label)),
                [
                    'mode' => $mode,
                    'setting_key' => $settingKey,
                    'missing' => true,
                ]
            );
        }

        if ($pattern !== null && preg_match($pattern, $normalisedValue) !== 1) {
            return $this->buildCheck(
                $settingSuffix,
                $label,
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                sprintf('%s %s %s', ucfirst($mode), strtolower($label), $patternMessage ?? 'is invalid.'),
                [
                    'mode' => $mode,
                    'setting_key' => $settingKey,
                    'missing' => false,
                    'value' => $normalisedValue,
                ]
            );
        }

        return $this->buildCheck(
            $settingSuffix,
            $label,
            RedsysSettingsSelfCheckResult::STATUS_OK,
            sprintf('%s %s looks valid.', ucfirst($mode), strtolower($label)),
            [
                'mode' => $mode,
                'setting_key' => $settingKey,
                'missing' => false,
            ]
        );
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function inspectCallbackUrl(string $callbackUrl): array
    {
        if ($callbackUrl === '') {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL is empty.',
                ['url' => '']
            );
        }

        $parts = $this->parseUrl($callbackUrl);

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL must be an absolute URL.',
                ['url' => $callbackUrl]
            );
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(trim((string) $parts['host']));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL must use the HTTP or HTTPS scheme.',
                [
                    'url' => $callbackUrl,
                    'scheme' => $scheme,
                ]
            );
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL must not contain embedded credentials.',
                [
                    'url' => $callbackUrl,
                    'scheme' => $scheme,
                ]
            );
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        if (
            ($query['fluent-cart'] ?? '') !== 'fct_payment_listener_ipn'
            || ($query['method'] ?? '') !== Constants::GATEWAY_SLUG
        ) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL must point to the FluentCart Redsys IPN listener.',
                [
                    'url' => $callbackUrl,
                    'scheme' => $scheme,
                    'query' => $query,
                ]
            );
        }

        if (strlen($callbackUrl) > 250) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Redsys callback URL exceeds Redsys 250-character limit for DS_MERCHANT_MERCHANTURL (SIS0028).',
                [
                    'url' => $callbackUrl,
                    'length' => strlen($callbackUrl),
                    'scheme' => $scheme,
                    'query' => $query,
                ]
            );
        }

        if ($scheme !== 'https') {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_WARNING,
                'Redsys callback URL is not using HTTPS.',
                [
                    'url' => $callbackUrl,
                    'scheme' => $scheme,
                    'host' => $host,
                    'query' => $query,
                ]
            );
        }

        if ($this->isLocalOrPrivateHost($host)) {
            return $this->buildCheck(
                'callback_url',
                'Callback URL',
                RedsysSettingsSelfCheckResult::STATUS_WARNING,
                'Redsys callback URL points to a local or private host that Redsys servers cannot reach over the internet.',
                [
                    'url' => $callbackUrl,
                    'scheme' => $scheme,
                    'host' => $host,
                    'query' => $query,
                ]
            );
        }

        return $this->buildCheck(
            'callback_url',
            'Callback URL',
            RedsysSettingsSelfCheckResult::STATUS_OK,
            'Redsys callback URL points to the FluentCart Redsys IPN listener.',
            [
                'url' => $callbackUrl,
                'scheme' => $scheme,
                'host' => $host,
                'query' => $query,
            ]
        );
    }

    private function isLocalOrPrivateHost(string $host): bool
    {
        $host = trim($host, '[]');
        if ($host === '' || $host === 'localhost' || $host === '::1') {
            return true;
        }

        foreach (['.localhost', '.local', '.test', '.internal'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) === false;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|string|int|null|false
     */
    private function parseUrl(string $url, ?int $component = null)
    {
        if (function_exists('wp_parse_url')) {
            return $component === null ? wp_parse_url($url) : wp_parse_url($url, $component);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHPUnit bootstrap uses minimal WP stubs without wp_parse_url().
        return $component === null ? parse_url($url) : parse_url($url, $component);
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function probeCallbackUrl(
        string $callbackUrl,
        string $callbackUrlStatus,
        ?RedsysSettingsSelfCheckHttpClientInterface $httpClient
    ): array {
        if ($httpClient === null) {
            return $this->buildCheck(
                'callback_get',
                'Callback GET self-check',
                RedsysSettingsSelfCheckResult::STATUS_SKIPPED,
                'Callback GET self-check was skipped because no HTTP client was provided.',
                ['url' => $callbackUrl]
            );
        }

        if ($callbackUrlStatus === RedsysSettingsSelfCheckResult::STATUS_ERROR) {
            return $this->buildCheck(
                'callback_get',
                'Callback GET self-check',
                RedsysSettingsSelfCheckResult::STATUS_SKIPPED,
                'Callback GET self-check was skipped because the callback URL did not pass inspection.',
                ['url' => $callbackUrl]
            );
        }

        try {
            $response = $httpClient->get($callbackUrl, [
                'timeout' => 10,
                'redirection' => 0,
                'headers' => [
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (\Throwable $exception) {
            return $this->buildCheck(
                'callback_get',
                'Callback GET self-check',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                'Callback GET self-check failed: ' . $exception->getMessage(),
                ['url' => $callbackUrl]
            );
        }

        if ($response->statusCode !== 405) {
            return $this->buildCheck(
                'callback_get',
                'Callback GET self-check',
                RedsysSettingsSelfCheckResult::STATUS_ERROR,
                sprintf(
                    'Callback GET self-check expected HTTP 405 from the callback URL, got %d.',
                    $response->statusCode
                ),
                [
                    'url' => $callbackUrl,
                    'status_code' => $response->statusCode,
                    'body_excerpt' => $this->bodyExcerpt($response->body),
                ]
            );
        }

        if ($this->bodyMatchesExpectedContract($response->body)) {
            return $this->buildCheck(
                'callback_get',
                'Callback GET self-check',
                RedsysSettingsSelfCheckResult::STATUS_OK,
                'Callback GET self-check matched the expected non-POST contract.',
                [
                    'url' => $callbackUrl,
                    'status_code' => $response->statusCode,
                ]
            );
        }

        return $this->buildCheck(
            'callback_get',
            'Callback GET self-check',
            RedsysSettingsSelfCheckResult::STATUS_WARNING,
            'Callback GET self-check returned HTTP 405, but the body did not include the expected "Method not allowed" marker.',
            [
                'url' => $callbackUrl,
                'status_code' => $response->statusCode,
                'body_excerpt' => $this->bodyExcerpt($response->body),
            ]
        );
    }

    private function bodyMatchesExpectedContract(string $body): bool
    {
        $trimmedBody = trim($body);

        if ($trimmedBody === '') {
            return false;
        }

        try {
            $decoded = json_decode($trimmedBody, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($decoded) && ($decoded['error'] ?? null) === 'Method not allowed') {
                return true;
            }
        } catch (\JsonException) {
        }

        return stripos($trimmedBody, 'Method not allowed') !== false;
    }

    private function bodyExcerpt(string $body): string
    {
        $trimmedBody = trim($body);

        if ($trimmedBody === '') {
            return '';
        }

        return function_exists('mb_substr') ? mb_substr($trimmedBody, 0, 160) : substr($trimmedBody, 0, 160);
    }

    /**
     * @param array<string, mixed> $context
     * @return array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }
     */
    private function buildCheck(
        string $key,
        string $label,
        string $status,
        string $message,
        array $context = []
    ): array {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $status,
            'message' => $message,
            'context' => $context,
        ];
    }
}
