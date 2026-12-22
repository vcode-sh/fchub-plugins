<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Services\Payments\PaymentHelper;

final class RedsysCheckoutMerchantPayloadBuilder
{
    /** @var array<string, string> */
    private const CONSUMER_LANGUAGE_MAP = [
        'es' => '001',
        'en' => '002',
        'ca' => '003',
        'fr' => '004',
        'de' => '005',
        'nl' => '006',
        'it' => '007',
        'sv' => '008',
        'pt' => '009',
        'va' => '010',
        'pl' => '011',
        'gl' => '012',
        'eu' => '013',
    ];

    private const MAX_URL_LENGTH = 250;
    private const MAX_AMOUNT_DIGITS = 12;

    public function __construct(private readonly RedsysSettings $settings)
    {
    }

    /**
     * @param object $order
     * @param object $transaction
     * @return array<string, string>
     */
    public function build(
        object $order,
        object $transaction,
        string $orderReference,
        string $mode,
        ?RedsysSubscriptionTokenizationIntent $intent = null
    ): array {
        $paymentHelper = new PaymentHelper(Constants::GATEWAY_SLUG);
        $listenerUrl = $paymentHelper->listenerUrl();
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');
        $currency = ObjectAccess::getString($transaction, 'currency');
        if ($currency === '') {
            $currency = ObjectAccess::getString($order, 'currency', 'EUR');
        }

        $merchantUrl = trim((string) ($listenerUrl['listener_url'] ?? ''));
        $urlOk = trim((string) $paymentHelper->successUrl($transactionUuid));
        if (strlen($urlOk) > self::MAX_URL_LENGTH && $transactionUuid !== '') {
            $urlOk = trim(RedsysBrowserReturnController::buildOkReturnUrl($transactionUuid));
        }
        $urlKo = trim(RedsysBrowserReturnController::buildKoReturnUrl($transactionUuid));

        $this->assertValidRedsysUrl($merchantUrl, 'DS_MERCHANT_MERCHANTURL', 'SIS0028');
        $this->assertValidRedsysUrl($urlOk, 'DS_MERCHANT_URLOK', 'SIS0029');
        $this->assertValidRedsysUrl($urlKo, 'DS_MERCHANT_URLKO', 'SIS0030');

        $merchantParameters = [
            'DS_MERCHANT_AMOUNT' => $this->normalizeAmount($transaction, $currency, $intent !== null),
            'DS_MERCHANT_ORDER' => $orderReference,
            'DS_MERCHANT_MERCHANTCODE' => $this->settings->getMerchantCodeForMode($mode),
            'DS_MERCHANT_CURRENCY' => RedsysCurrencyMap::toNumericIso($currency),
            'DS_MERCHANT_TRANSACTIONTYPE' => '0',
            'DS_MERCHANT_TERMINAL' => $this->settings->getTerminalForMode($mode),
            'DS_MERCHANT_MERCHANTURL' => $merchantUrl,
            'DS_MERCHANT_URLOK' => $urlOk,
            'DS_MERCHANT_URLKO' => $urlKo,
            'DS_MERCHANT_MERCHANTDATA' => substr($transactionUuid, 0, 1024),
            'DS_MERCHANT_PRODUCTDESCRIPTION' => $this->buildDescription($order),
            'DS_MERCHANT_CONSUMERLANGUAGE' => $this->resolveConsumerLanguage(),
        ];

        $merchantName = $this->resolveMerchantName();
        if ($merchantName !== '') {
            $merchantParameters['DS_MERCHANT_MERCHANTNAME'] = $merchantName;
        }

        $titular = $this->resolveTitular($order);
        if ($titular !== '') {
            $merchantParameters['DS_MERCHANT_TITULAR'] = $titular;
        }

        if ($intent !== null) {
            $merchantParameters = array_merge($merchantParameters, $intent->merchantParameters());
        }

        return $merchantParameters;
    }

    private function normalizeAmount(object $transaction, string $currency, bool $allowZeroForTokenization): string
    {
        $rawAmount = ObjectAccess::getInt($transaction, 'total');
        $wireAmount = RedsysCurrencyMap::toWireAmount($rawAmount, $currency);

        if ($wireAmount < 0 || ($wireAmount === 0 && !$allowZeroForTokenization)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys requires a positive payment amount.', Constants::TEXT_DOMAIN));
        }

        $wireString = (string) $wireAmount;
        if (strlen($wireString) > self::MAX_AMOUNT_DIGITS) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Translated exception text, not HTML output.
            throw new \RuntimeException(__('Payment amount exceeds Redsys maximum transaction limit.', Constants::TEXT_DOMAIN));
        }

        return $wireString;
    }

    private function assertValidRedsysUrl(string $url, string $parameterName, string $errorCode): void
    {
        if ($url === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation exception, not HTML output.
            throw new \RuntimeException(sprintf('Redsys %s URL is empty (%s).', $parameterName, $errorCode));
        }

        if (strlen($url) > self::MAX_URL_LENGTH) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation exception, not HTML output.
            throw new \RuntimeException(
                sprintf('Redsys %s exceeds the 250-character limit (%s).', $parameterName, $errorCode)
            );
        }
    }

    /**
     * @param object $order
     */
    private function buildDescription(object $order): string
    {
        $reference = ObjectAccess::getString($order, 'invoice_no', (string) ObjectAccess::getInt($order, 'id'));
        $description = $this->cleanText('Order ' . $reference);

        return mb_substr($description, 0, 125);
    }

    private function resolveConsumerLanguage(): string
    {
        $locale = '';
        if (function_exists('determine_locale')) {
            $locale = (string) determine_locale();
        } elseif (function_exists('get_locale')) {
            $locale = (string) get_locale();
        }

        $normalizedLocale = strtolower(trim($locale));
        if (str_contains($normalizedLocale, 'valencia')) {
            return '010';
        }

        $language = substr($normalizedLocale, 0, 2);

        return self::CONSUMER_LANGUAGE_MAP[$language] ?? '000';
    }

    private function resolveMerchantName(): string
    {
        $name = '';
        if (function_exists('get_bloginfo')) {
            $name = $this->cleanText((string) get_bloginfo('name'));
        }

        if ($name === '') {
            return '';
        }

        return mb_substr($name, 0, 25);
    }

    private function resolveTitular(object $order): string
    {
        $customer = ObjectAccess::get($order, 'customer');
        if (is_object($customer)) {
            $fullName = $this->cleanText(ObjectAccess::getString($customer, 'full_name'));
            if ($fullName === '') {
                $fullName = $this->cleanText(
                    ObjectAccess::getString($customer, 'first_name')
                    . ' '
                    . ObjectAccess::getString($customer, 'last_name')
                );
            }

            if ($fullName !== '') {
                return mb_substr($fullName, 0, 60);
            }
        }

        $billingAddress = ObjectAccess::get($order, 'billing_address');
        if (is_object($billingAddress)) {
            $name = $this->cleanText(ObjectAccess::getString($billingAddress, 'name'));
            if ($name !== '') {
                return mb_substr($name, 0, 60);
            }
        }

        return '';
    }

    private function cleanText(string $value): string
    {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $stripped = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($decoded) : strip_tags($decoded);
        $withoutControls = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $stripped) ?? $stripped;
        $collapsed = preg_replace('/\s+/u', ' ', $withoutControls) ?? $withoutControls;

        return trim($collapsed);
    }
}
