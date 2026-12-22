<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use Closure;
use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Rest\RedsysRefundService;
use FChubRedsys\Rest\RedsysRestConfiguration;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLedger;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLock;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysMitRenewalService;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Support\Assets;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\Api\CurrencySettings;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Payments\PaymentInstance;

defined('ABSPATH') || exit;

#[\AllowDynamicProperties]
class RedsysGateway extends AbstractPaymentGateway
{
    /** @var list<string> */
    public array $supportedFeatures = ['payment', 'webhook'];

    public function __construct(?RedsysSettings $settings = null)
    {
        $settings ??= new RedsysSettings();
        $subscriptions = $settings->get('enable_recurring') === 'yes' ? new RedsysSubscriptions($settings) : null;

        $this->bootParentGateway($settings, $subscriptions);
        $this->subscriptions = $subscriptions;
        $this->supportedFeatures = array_values(array_unique(RedsysGatewayMetadata::supportedFeatures($settings)));
    }

    public function boot(): void
    {
    }

    public function webHookPaymentMethodName(): string
    {
        return Constants::GATEWAY_SLUG;
    }

    public function getConsentServiceName(): ?string
    {
        return 'Redsys';
    }

    public static function getCancelUrl(): string
    {
        $url = trim((string) parent::getCancelUrl());
        if ($url !== '') {
            $parsedScheme = wp_parse_url($url, PHP_URL_SCHEME);
            $parsedHost = wp_parse_url($url, PHP_URL_HOST);
            $scheme = is_string($parsedScheme) ? strtolower($parsedScheme) : '';
            $host = is_string($parsedHost) ? trim($parsedHost) : '';
            if (in_array($scheme, ['http', 'https'], true) && $host !== '') {
                return $url;
            }
        }

        return function_exists('home_url') ? home_url('/') : site_url('/');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $oldSettings
     * @return array<string, mixed>
     */
    public static function beforeSettingsUpdate($data, $oldSettings): array
    {
        unset($oldSettings);

        if (!is_array($data)) {
            return [];
        }

        foreach (['test_merchant_code', 'live_merchant_code', 'test_terminal', 'live_terminal'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $data[$key] = sanitize_text_field(trim((string) $data[$key]));
            }
        }

        foreach (['test_signature_key', 'live_signature_key'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $data[$key] = trim((string) $data[$key]);
            }
        }

        foreach (['enable_refunds', 'enable_recurring'] as $toggleKey) {
            if (array_key_exists($toggleKey, $data)) {
                $data[$toggleKey] = strtolower(trim((string) $data[$toggleKey])) === 'yes' ? 'yes' : 'no';
            }
        }

        return $data;
    }

    public function has(string $feature): bool
    {
        return in_array($feature, $this->supportedFeatures, true);
    }

    public function supportsSetupWithoutCharge(): bool
    {
        return $this->redsysSettings()->get('enable_recurring') === 'yes';
    }

    public function isCurrencySupported(): bool
    {
        try {
            RedsysCurrencyMap::toNumericIso((string) CurrencySettings::get('currency'));
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        return RedsysGatewayMetadata::meta($this->redsysSettings());
    }

    /**
     * @return array{status: string, message: string, redirect_to: string}|\WP_Error
     */
    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance): array|\WP_Error
    {
        $chargeAsOneTime = $this->shouldSkipSubscriptionTokenization($paymentInstance);

        return $this->buildPaymentStarter()->start($paymentInstance, $chargeAsOneTime);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{isValid: bool, reason?: string}
     */
    public function validatePaymentMethod($data): array
    {
        if (!$this->isEnabled()) {
            return [
                'isValid' => false,
                'reason' => sprintf(
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    __('Selected payment method %s is not active!', Constants::TEXT_DOMAIN),
                    (string) ($this->meta()['title'] ?? 'Redsys')
                ),
            ];
        }

        $settings = $this->redsysSettings();
        $isZeroPayment = !empty($data['isZeroPayment']);

        if ($isZeroPayment && $settings->get('enable_recurring') !== 'yes') {
            return [
                'isValid' => false,
                'reason' => __(
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    'Redsys cannot process a zero-amount payment. Please choose another payment method.',
                    Constants::TEXT_DOMAIN
                ),
            ];
        }

        $mode = $settings->getMode();

        if (
            trim($settings->getMerchantCodeForMode($mode)) === ''
            || trim($settings->getTerminalForMode($mode)) === ''
            || trim($settings->getSignatureKeyForMode($mode)) === ''
        ) {
            return [
                'isValid' => false,
                'reason' => sprintf(
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    __(
                        'Redsys %s credentials are incomplete. Please configure merchant code, terminal, and signature key in settings.',
                        Constants::TEXT_DOMAIN
                    ),
                    $mode
                ),
            ];
        }

        return [
            'isValid' => true,
        ];
    }

    /**
     * @param mixed $hasSubscription
     * @return list<array{handle: string, src: string, deps?: array<int, string>, version?: string, in_footer?: bool}>
     */
    public function getEnqueueScriptSrc($hasSubscription = 'no'): array
    {
        unset($hasSubscription);

        return [
            [
                'handle' => 'fchub-redsys-checkout',
                'src' => Assets::url('assets/redsys-checkout.js'),
                'version' => Assets::version('assets/redsys-checkout.js'),
                'in_footer' => false,
            ],
        ];
    }

    public function getEnqueueVersion(): string
    {
        return Assets::version('assets/redsys-checkout.js');
    }

    public function getCheckoutSkeleton(): string
    {
        return '';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getLocalizeData(): array
    {
        return [
            'fct_redsys_data' => [
                'translations' => [
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    'place_order' => __('Place Order', Constants::TEXT_DOMAIN),
                ],
            ],
        ];
    }

    /**
     * Check saved credentials and callback reachability for the requested mode.
     *
     * @return array{message: string}|\WP_Error
     */
    public function testConnection(string $mode)
    {
        $settings = $this->redsysSettings();
        $normalizedMode = $settings->normalizeMode($mode);
        $report = (new RedsysSettingsSelfCheck(
            $settings,
            new RedsysPaymentHelperCallbackUrlProvider()
        ))->inspect($normalizedMode, new RedsysSettingsSelfCheckWordPressHttpClient());

        $response = $report->toValidationResponse();
        if ($response['status'] === 'failed') {
            return new \WP_Error('redsys_connection_failed', $response['message']);
        }

        return [
            'message' => $response['message'],
        ];
    }

    /**
     * Off-session MIT renewal charge for FluentCart system_subscription mode.
     *
     * @param array<string, mixed> $args
     * @return true|\WP_Error
     */
    public function chargeRenewal(PaymentInstance $paymentInstance, $args = [])
    {
        $settings = $this->redsysSettings();
        if ($settings->get('enable_recurring') !== 'yes') {
            return new \WP_Error(
                'redsys_recurring_disabled',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Redsys recurring payments are not enabled.', Constants::TEXT_DOMAIN)
            );
        }

        $subscription = $paymentInstance->subscription;
        $order = ObjectAccess::get($paymentInstance, 'order');
        $transaction = ObjectAccess::get($paymentInstance, 'transaction');

        if (!is_object($subscription) || !is_object($order) || !is_object($transaction)) {
            return new \WP_Error(
                'redsys_renewal_missing_context',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Missing order, transaction, or subscription for Redsys renewal charge.', Constants::TEXT_DOMAIN)
            );
        }

        if (ObjectAccess::getString($transaction, 'status') === Status::TRANSACTION_SUCCEEDED) {
            return new \WP_Error(
                'redsys_renewal_already_paid',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('This Redsys renewal transaction has already succeeded.', Constants::TEXT_DOMAIN)
            );
        }

        $currency = ObjectAccess::getString($transaction, 'currency', ObjectAccess::getString($order, 'currency', 'EUR'));
        try {
            RedsysCurrencyMap::toNumericIso($currency);
        } catch (\InvalidArgumentException) {
            return new \WP_Error(
                'redsys_unsupported_currency',
                sprintf(
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    __('Redsys does not support the %s currency.', Constants::TEXT_DOMAIN),
                    strtoupper(trim($currency))
                )
            );
        }

        $amount = ObjectAccess::getInt($transaction, 'total');
        if ($amount <= 0 || RedsysCurrencyMap::toWireAmount($amount, $currency) <= 0) {
            return new \WP_Error(
                'redsys_invalid_amount',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Redsys requires a positive renewal amount.', Constants::TEXT_DOMAIN)
            );
        }

        $mode = $settings->normalizeMode(ObjectAccess::getString($order, 'mode', $settings->getMode()));
        $merchantCode = $settings->getMerchantCodeForMode($mode);
        $terminal = $settings->getTerminalForMode($mode);
        $signatureKey = $settings->getSignatureKeyForMode($mode);
        $attempt = max(1, (int) ($args['attempt'] ?? 1));
        $subscriptionId = ObjectAccess::getString($subscription, 'id');
        $metaReference = method_exists($subscription, 'getMeta')
            ? trim((string) $subscription->getMeta('redsys_subscription_reference', ''))
            : '';
        $subscriptionReference = $metaReference
            ?: ObjectAccess::getString($subscription, 'vendor_subscription_id')
            ?: ObjectAccess::getString($subscription, 'uuid')
            ?: $subscriptionId;
        $lockSubscriptionId = $subscriptionId !== '' ? $subscriptionId : $subscriptionReference;
        $orderReference = RedsysOrderReference::fromTransaction(
            ObjectAccess::getString($transaction, 'uuid'),
            ObjectAccess::getInt($order, 'id'),
            $attempt
        );

        $credential = $this->resolveRenewalStoredCredential($subscription, $subscriptionReference, $mode, $merchantCode, $terminal, $signatureKey);
        if (!$credential instanceof RedsysStoredCredential || $credential->cofTransactionId() === null) {
            return new \WP_Error(
                'redsys_missing_stored_credential',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('No stored Redsys card token (COF) is available for this subscription.', Constants::TEXT_DOMAIN)
            );
        }

        try {
            $context = new RedsysMitRenewalContext(
                $subscriptionReference,
                $orderReference,
                $amount,
                $currency,
                'Subscription renewal ' . $subscriptionReference,
                $attempt,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey
            );
            $context->restConfiguration();
        } catch (\Throwable $exception) {
            return new \WP_Error('redsys_renewal_invalid_config', $exception->getMessage());
        }

        $attemptLock = new RedsysMitRenewalAttemptLock();
        if (!$attemptLock->acquire($lockSubscriptionId, $attempt)) {
            return new \WP_Error(
                'redsys_renewal_locked',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('A Redsys renewal charge for this subscription is already in progress.', Constants::TEXT_DOMAIN)
            );
        }

        $attemptLedger = new RedsysMitRenewalAttemptLedger();
        try {
            if (!$attemptLedger->reserve($lockSubscriptionId, $context)) {
                return new \WP_Error(
                    'redsys_renewal_duplicate_attempt',
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                    __('This Redsys renewal attempt was already submitted and must be reviewed before retrying.', Constants::TEXT_DOMAIN)
                );
            }

            try {
                /** @var RedsysMitRenewalService $mitService */
                $mitService = apply_filters('fchub_redsys/mit_renewal_service', new RedsysMitRenewalService());
                $result = $mitService->renew($context, $credential);
            } catch (\Throwable $exception) {
                $attemptLedger->markUnknown($lockSubscriptionId, $context, $exception->getMessage());

                return new \WP_Error(
                    'processing_timeout',
                    sprintf(
                        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                        __('Redsys renewal outcome is unknown (%s). Verify the transaction in Redsys before retrying.', Constants::TEXT_DOMAIN),
                        $exception->getMessage()
                    )
                );
            }

            if (!$result->isSuccessful()) {
                $attemptLedger->markRejected($lockSubscriptionId, $context, $result->responseCode());

                return new \WP_Error(
                    'redsys_renewal_declined',
                    RedsysResponseCodes::describe($result->responseCode())
                );
            }

            $attemptLedger->markSuccessful($lockSubscriptionId, $context, $result->responseCode());

            $signatureKeyFingerprint = hash('sha256', trim($signatureKey));
            $meta = ObjectAccess::getArray($transaction, 'meta');
            $meta[Constants::META_ORDER_REFERENCE] = $result->orderReference();
            $meta[Constants::META_PAYMENT_MODE] = $mode;
            $meta[Constants::META_MERCHANT_CODE] = $result->merchantCode();
            $meta[Constants::META_TERMINAL] = $result->terminal();
            $meta[Constants::META_SIGNATURE_KEY_FINGERPRINT] = $signatureKeyFingerprint;
            $meta[Constants::META_RESPONSE_CODE] = $result->responseCode();
            $meta[Constants::META_AUTH_CODE] = $result->authorisationCode();
            ObjectAccess::setArray($transaction, 'meta', $meta);

            $this->updateOrderState($order, [
                'status' => Status::TRANSACTION_SUCCEEDED,
                'vendor_charge_id' => $result->orderReference(),
                'total' => RedsysCurrencyMap::toInternalAmount($result->amount(), $currency),
            ], $transaction);

            (new RedsysTransactionIndex())->remember(
                $result->orderReference(),
                ObjectAccess::getString($transaction, 'uuid')
            );

            if (method_exists($subscription, 'updateMeta')) {
                $subscription->updateMeta(
                    Constants::META_STORED_CREDENTIAL,
                    $result->storedCredential()->toArrayForBinding(array_filter([
                        'scope' => 'subscription',
                        'subscription_id' => $subscriptionId,
                        'subscription_reference' => $subscriptionReference,
                        'mode' => $mode,
                        'merchant_code' => $merchantCode,
                        'terminal' => $terminal,
                        'signature_key_fingerprint' => $signatureKeyFingerprint,
                    ], static fn (string $v): bool => $v !== ''))
                );
            }

            return true;
        } finally {
            $attemptLock->release($lockSubscriptionId, $attempt);
        }
    }

    public function handleIPN(): void
    {
        $ipnResponder = new RedsysGatewayIpnResponder();
        $diagnosticsStore = new RedsysDiagnosticsEventStore();

        if (!$ipnResponder->ensurePostRequest($this->requestMethod())) {
            return;
        }

        try {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- public Redsys IPN callbacks are signed by the gateway and cannot rely on WordPress nonces.
            $postData = function_exists('wp_unslash') ? wp_unslash($_POST) : $_POST;
            $ipnResponder->sendResult($this->processSignedResponse(is_array($postData) ? $postData : [], 'ipn'));
        } catch (RedsysNotificationException $exception) {
            $diagnosticsStore->storeLastError(
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Redsys callback rejected', Constants::TEXT_DOMAIN),
                $exception->getMessage(),
                [
                    'status' => 'error',
                    'code' => $this->notificationErrorCode($exception),
                    'source' => 'ipn',
                ]
            );
            $ipnResponder->sendNotificationFailure($exception);
        } catch (\InvalidArgumentException $exception) {
            $diagnosticsStore->storeLastError(
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('Redsys callback rejected', Constants::TEXT_DOMAIN),
                $exception->getMessage(),
                [
                    'status' => 'error',
                    'code' => 'invalid_request',
                    'source' => 'ipn',
                ]
            );
            $ipnResponder->sendInvalidRequest($exception);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function fields(): array
    {
        $settings = $this->redsysSettings();
        $listenerUrl = (new PaymentHelper(Constants::GATEWAY_SLUG))->listenerUrl();
        $diagnosticsStore = new RedsysDiagnosticsEventStore();

        return RedsysGatewayFields::build((string) ($listenerUrl['listener_url'] ?? ''), [
            'mode' => $settings->getMode(),
            'redirect_endpoint' => $settings->getRedirectEndpoint(),
            'rest_endpoint' => $settings->getRestEndpoint(),
            'latest_notification' => $diagnosticsStore->getLastNotification(),
            'latest_error' => $diagnosticsStore->getLastError(),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{status: string, message: string, details?: array<string, mixed>}
     */
    public static function validateSettings($data): array
    {
        $settings = new RedsysSettings();
        $settings->settings = array_merge(RedsysSettings::getDefaults(), is_array($data) ? $data : []);

        if (!$settings->isActive()) {
            return RedsysGatewayScaffoldResponses::settingsSaved();
        }

        $report = (new RedsysSettingsSelfCheck(
            $settings,
            new RedsysPaymentHelperCallbackUrlProvider()
        ))->inspect();

        return $report->toValidationResponse();
    }

    /**
     * @param array<string, mixed> $data
     * @return array{
     *     status: string,
     *     message: string,
     *     data: array<string, mixed>,
     *     payment_args: array<string, string>,
     *     has_subscription: bool,
     *     system_consent: string,
     *     consent_required: bool
     * }
     */
    public function getOrderInfo(array $data): array
    {
        unset($data);

        return [
            'status' => 'success',
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
            'message' => __('Redsys hosted checkout is ready.', Constants::TEXT_DOMAIN),
            'data' => [],
            'payment_args' => [
                'checkout_mode' => 'hosted',
            ],
            'has_subscription' => $this->has('subscriptions'),
            'system_consent' => $this->resolveSystemConsentMessage(),
            'consent_required' => false,
        ];
    }

    /**
     * @param mixed $transaction
     * @param mixed $amount
     * @param array<string, mixed> $args
     * @return string|\WP_Error|null
     */
    public function processRefund($transaction, $amount, $args)
    {
        unset($args);

        return $this->buildRefundProcessor()->process($transaction, $amount);
    }

    protected function buildRefundService(?string $mode = null): RedsysRefundService
    {
        $settings = $this->redsysSettings();
        $mode = $settings->normalizeMode($mode ?? $settings->getMode());

        return RedsysRefundService::fromConfiguration(new RedsysRestConfiguration(
            $settings->getMerchantCodeForMode($mode),
            $settings->getTerminalForMode($mode),
            $settings->getSignatureKeyForMode($mode),
            $mode !== 'test'
        ));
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
        return $this->buildSignedResponseProcessor()->processSignedResponse($request, $source, $expectedTransaction);
    }

    /**
     * @param array<string, mixed> $request
     */
    public function reconcileBrowserReturn(array $request, string $requestedHash): bool
    {
        return $this->buildSignedResponseProcessor()->reconcileBrowserReturn($request, $requestedHash);
    }

    protected function buildRefundProcessor(): RedsysRefundProcessor
    {
        return new RedsysRefundProcessor(
            $this->redsysSettings(),
            fn (RedsysRefundContext $context): RedsysRefundService => $this->buildRefundServiceForContext($context)
        );
    }

    protected function buildPaymentStarter(): RedsysGatewayPaymentStarter
    {
        return new RedsysGatewayPaymentStarter($this->redsysSettings());
    }

    protected function buildSignedResponseProcessor(): RedsysSignedResponseProcessor
    {
        return new RedsysSignedResponseProcessor(
            $this->redsysSettings(),
            Closure::fromCallable([$this, 'updateOrderState'])
        );
    }

    /**
     * @param array<string, mixed> $transactionData
     */
    private function updateOrderState(object $order, array $transactionData, ?object $transaction = null): void
    {
        $statusHelperClass = 'FluentCart\\App\\Helpers\\StatusHelper';
        if (
            ($transactionData['status'] ?? null) === Status::TRANSACTION_SUCCEEDED
            && is_object($transaction)
            && method_exists($transaction, 'fill')
            && method_exists($transaction, 'save')
            && class_exists($statusHelperClass)
        ) {
            $transaction->fill($transactionData);
            $transaction->save();

            $this->invokeStaticIfCallable(
                'FluentCart\\App\\Modules\\Subscriptions\\Services\\SubscriptionManagementMode',
                'completeStoreConversion',
                [$transaction]
            );

            $syncedOrder = $order;
            $statusHelper = new $statusHelperClass($order);
            if (is_object($statusHelper) && method_exists($statusHelper, 'syncOrderStatuses')) {
                $resultOrder = $statusHelper->syncOrderStatuses($transaction);
                if (is_object($resultOrder)) {
                    $syncedOrder = $resultOrder;
                }
            }

            do_action('fluent_cart/payments/after_payment_' . Status::PAYMENT_PAID, [
                'order' => $syncedOrder,
            ]);

            return;
        }

        $this->updateOrderDataByOrder($order, $transactionData, $transaction);
    }

    /**
     * Determine whether initial checkout should skip Redsys COF tokenization.
     *
     * FluentCart's store-managed mode sets shouldChargeSubscriptionAsOneTime() = true
     * for BOTH manual and system subscriptions. System subscriptions (and renewals
     * converting to system) MUST still tokenize via Redsys COF so off-session
     * chargeRenewal() calls have a stored credential.
     */
    private function shouldSkipSubscriptionTokenization(PaymentInstance $paymentInstance): bool
    {
        if ($this->redsysSettings()->get('enable_recurring') !== 'yes') {
            return true;
        }

        $subscription = $paymentInstance->subscription;
        if (!is_object($subscription)) {
            return true;
        }

        $collectionMethod = strtolower(trim(ObjectAccess::getString($subscription, 'collection_method')));
        if ($collectionMethod === 'system') {
            return false;
        }

        if ($collectionMethod === 'manual') {
            $flagged = $this->invokeStaticIfCallable(
                'FluentCart\\App\\Modules\\Subscriptions\\Services\\SubscriptionManagementMode',
                'flagSystemConversion',
                [$paymentInstance, $this]
            );

            return !((bool) $flagged);
        }

        return $this->shouldChargeSubscriptionAsOneTime($paymentInstance);
    }

    private function resolveSystemConsentMessage(): string
    {
        if (!$this->has('system_subscription')) {
            return '';
        }

        $modeClass = 'FluentCart\\App\\Modules\\Subscriptions\\Services\\SubscriptionManagementMode';
        $requiresConsent = (bool) $this->invokeStaticIfCallable($modeClass, 'currentCheckoutIsSystem', [$this]);

        if (
            !$requiresConsent
            && (bool) $this->invokeStaticIfCallable($modeClass, 'currentCheckoutCanConvertToSystem', [$this])
        ) {
            $cart = $this->invokeStaticIfCallable('FluentCart\\App\\Helpers\\CartHelper', 'getCart', []);
            $payableTotal = is_object($cart) && method_exists($cart, 'getEstimatedTotal')
                ? (int) $cart->getEstimatedTotal()
                : 1;
            $requiresConsent = $payableTotal > 0;
        }

        if (!$requiresConsent) {
            return '';
        }

        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
        return __(
            'Your payment method will be saved securely and charged automatically on each renewal date. '
            . 'You can update or replace it any time from your account.',
            Constants::TEXT_DOMAIN
        );
    }

    /**
     * @param list<mixed> $arguments
     */
    private function invokeStaticIfCallable(string $className, string $methodName, array $arguments): mixed
    {
        if (!class_exists($className)) {
            return null;
        }

        $callable = [$className, $methodName];
        if (!is_callable($callable)) {
            return null;
        }

        return $callable(...$arguments);
    }

    private function redsysSettings(): RedsysSettings
    {
        if (!$this->settings instanceof RedsysSettings) {
            throw new \RuntimeException('Redsys settings are not available.');
        }

        return $this->settings;
    }

    private function notificationErrorCode(RedsysNotificationException $exception): string
    {
        return match ($exception->getMessage()) {
            'Amount mismatch' => 'amount_mismatch',
            'Currency mismatch' => 'currency_mismatch',
            'Conflicting duplicate notification' => 'conflicting_duplicate_notification',
            'Notification already processing' => 'notification_already_processing',
            'Invalid signed response' => 'invalid_signed_response',
            'Invalid signature.',
            'Invalid signature version.',
            'Transaction not found' => 'invalid_signed_response',
            default => 'notification_error',
        };
    }

    private function requestMethod(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys IPN callbacks are signed provider requests, not nonce-backed WordPress forms.
        if (!isset($_SERVER['REQUEST_METHOD'])) {
            return '';
        }

        return strtoupper(sanitize_text_field((string) wp_unslash((string) $_SERVER['REQUEST_METHOD'])));
    }

    protected function buildRefundServiceForContext(RedsysRefundContext $context): RedsysRefundService
    {
        $settings = $this->redsysSettings();
        $mode = $settings->normalizeMode($context->mode());

        if (
            $this->sameNumericIdentifier($context->merchantCode(), $settings->getMerchantCodeForMode($mode))
            && $this->sameNumericIdentifier($context->terminal(), $settings->getTerminalForMode($mode))
        ) {
            return $this->buildRefundService($mode);
        }

        return RedsysRefundService::fromConfiguration(new RedsysRestConfiguration(
            $context->merchantCode(),
            $context->terminal(),
            $settings->getSignatureKeyForMode($mode),
            $mode !== 'test'
        ));
    }

    private function sameNumericIdentifier(string $left, string $right): bool
    {
        $left = trim($left);
        $right = trim($right);

        if (
            $left === ''
            || $right === ''
            || preg_match('/^\d+$/', $left) !== 1
            || preg_match('/^\d+$/', $right) !== 1
        ) {
            return false;
        }

        return $this->normalizeNumericIdentifier($left) === $this->normalizeNumericIdentifier($right);
    }

    private function normalizeNumericIdentifier(string $value): string
    {
        $normalized = ltrim(trim($value), '0');

        return $normalized === '' ? '0' : $normalized;
    }

    private function resolveRenewalStoredCredential(
        object $subscription,
        string $subscriptionReference,
        string $mode,
        string $merchantCode,
        string $terminal,
        string $signatureKey
    ): ?RedsysStoredCredential {
        $binding = array_filter([
            'scope' => 'subscription',
            'subscription_id' => ObjectAccess::getString($subscription, 'id'),
            'subscription_reference' => $subscriptionReference,
            'mode' => $mode,
            'merchant_code' => $merchantCode,
            'terminal' => $terminal,
            'signature_key_fingerprint' => hash('sha256', trim($signatureKey)),
        ], static fn (string $value): bool => $value !== '');

        if (method_exists($subscription, 'getMeta')) {
            $candidate = $subscription->getMeta(Constants::META_STORED_CREDENTIAL, null);
            if (is_array($candidate)) {
                try {
                    return RedsysStoredCredential::fromProtectedArrayForBinding($candidate, $binding);
                } catch (\Throwable) {
                    // Fall through to latest transaction lookup.
                }
            }
        }

        $subscriptionId = ObjectAccess::getString($subscription, 'id');
        if ($subscriptionId !== '' && class_exists(\FluentCart\App\Models\OrderTransaction::class)) {
            $queryId = ctype_digit($subscriptionId) ? (int) $subscriptionId : $subscriptionId;
            $succeededTx = \FluentCart\App\Models\OrderTransaction::query()
                ->where('subscription_id', $queryId)
                ->where('status', Status::TRANSACTION_SUCCEEDED)
                ->orderBy('id', 'desc')
                ->first();
            if (is_object($succeededTx)) {
                $txCredential = ObjectAccess::getArray($succeededTx, 'meta')[Constants::META_STORED_CREDENTIAL] ?? null;
                if (is_array($txCredential)) {
                    try {
                        return RedsysStoredCredential::fromArray($txCredential);
                    } catch (\Throwable) {
                        // Fall through to getLatestTransaction().
                    }
                }
            }
        }

        if (method_exists($subscription, 'getLatestTransaction')) {
            $latest = $subscription->getLatestTransaction();
            if (is_object($latest)) {
                $txCredential = ObjectAccess::getArray($latest, 'meta')[Constants::META_STORED_CREDENTIAL] ?? null;
                if (is_array($txCredential)) {
                    try {
                        return RedsysStoredCredential::fromArray($txCredential);
                    } catch (\Throwable) {
                        return null;
                    }
                }
            }
        }

        return null;
    }

    private function bootParentGateway(RedsysSettings $settings, ?RedsysSubscriptions $subscriptions): void
    {
        $constructor = new \ReflectionMethod(AbstractPaymentGateway::class, '__construct');

        if ($constructor->getNumberOfParameters() >= 2) {
            parent::__construct($settings, $subscriptions);

            return;
        }

        parent::__construct($settings);
    }
}
