<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use DateTimeImmutable;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Checkout\CartItemContext;
use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Support\PurchaseMode;

final readonly class ProductPagePreviewBuilder
{
    public function __construct(
        private ProductPlanConfigRepository $repository,
        private ProductPlanResolver $resolver,
        private QuoteCalculator $quoteCalculator,
        private MerchantTextResolver $textResolver,
        private Clock $clock,
        private MoneyFormatter $money,
        private PluginSettingsRepository $settings,
        private ProductPageSelection $selection,
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(int $productId, int $variationId = 0): array
    {
        $productId = max(1, $productId);
        $summary = $this->repository->productSummary($productId);
        $variationId = $variationId > 0 ? $variationId : ($this->repository->defaultVariationId($productId) ?? 0);
        $currency = $this->display->currency($summary['currency'] ?? 'EUR');
        $variationMeta = $variationId > 0 ? $this->repository->variationMeta($variationId) : null;
        $paymentType = $variationMeta['payment_type'] ?? 'onetime';
        $price = $variationMeta !== null
            ? $variationMeta['item_price']
            : ($summary['price'] ?? $summary['min_price'] ?? 0);

        if ($variationId <= 0 || $paymentType === 'subscription' || ! is_int($price) || $price <= 0) {
            return ['enabled' => false];
        }

        return $this->buildForVariationData($productId, $variationId, $price, $paymentType, $currency);
    }

    /**
     * Build the preview payload for a product including all active variations so the
     * storefront switches variations instantly without per-click REST round-trips.
     *
     * @return array<string, mixed>
     */
    public function buildForProduct(int $productId, int $preferredVariationId = 0): array
    {
        $productId = max(1, $productId);
        $rawConfig = $this->repository->load($productId);
        if ($rawConfig === []) {
            return ['enabled' => false];
        }

        $summary = $this->repository->productSummary($productId);
        $currency = $this->display->currency($summary['currency'] ?? 'EUR');
        $defaultVariationId = $preferredVariationId > 0
            ? $preferredVariationId
            : ($this->repository->defaultVariationId($productId) ?? 0);

        $activeVariations = $this->repository->activeVariationsForProduct($productId);
        $variationPreviews = [];

        foreach ($activeVariations as $variation) {
            $vid = $variation['id'];
            if ($variation['payment_type'] === 'subscription') {
                continue;
            }

            $preview = $this->buildForVariationData(
                $productId,
                $vid,
                $variation['item_price'],
                $variation['payment_type'],
                $currency,
            );

            if (($preview['enabled'] ?? false) === true) {
                $variationPreviews[(string) $vid] = $preview;
            }
        }

        if ($variationPreviews === [] && $defaultVariationId > 0) {
            $fallback = $this->build($productId, $defaultVariationId);
            if (($fallback['enabled'] ?? false) === true) {
                $variationPreviews[(string) $defaultVariationId] = $fallback;
            }
        }

        if ($variationPreviews === []) {
            return ['enabled' => false];
        }

        $initial = $variationPreviews[(string) $defaultVariationId]
            ?? reset($variationPreviews);

        $initial['variations'] = $variationPreviews;
        $initial['active_variation_enabled'] = isset($variationPreviews[(string) $defaultVariationId]) || $defaultVariationId <= 0;

        return $initial;
    }

    /**
     * Return variation IDs on simple products that should open View Options on shop cards.
     *
     * @return array<int|string, int> Map of variationId => productId
     */
    public function shopCardChoiceMap(): array
    {
        if (! $this->settings->allowFullPaymentUpfront()) {
            return [];
        }

        if (function_exists('get_transient')) {
            $cached = get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $map = [];
        $nowTimestamp = $this->now()->getTimestamp();
        $ttl = 3600;

        foreach ($this->repository->shopCardCandidates() as $candidate) {
            if ($candidate['payment_type'] === 'subscription') {
                continue;
            }

            $preview = $this->buildForVariationData(
                $candidate['product_id'],
                $candidate['variation_id'],
                $candidate['item_price'],
                $candidate['payment_type'],
                $this->display->currency($candidate['currency']),
            );

            $cutoffGmt = is_scalar($preview['cutoff_at_gmt'] ?? null) ? trim((string) $preview['cutoff_at_gmt']) : '';
            if ($cutoffGmt !== '') {
                try {
                    $cutoffTs = (new DateTimeImmutable($cutoffGmt, new \DateTimeZone('UTC')))->getTimestamp();
                    $secondsRemaining = $cutoffTs - $nowTimestamp;
                    if ($secondsRemaining > 0 && $secondsRemaining < $ttl) {
                        $ttl = $secondsRemaining;
                    }
                } catch (\Throwable) {
                    // Ignore malformed cutoff dates when capping cache TTL.
                }
            }

            $requiresChoice = ($preview['enabled'] ?? false) === true
                && ($preview['allow_full_payment_upfront'] ?? false) === true
                && ($preview['forced_full_payment'] ?? false) !== true;

            if ($requiresChoice) {
                $map[(string) $candidate['variation_id']] = $candidate['product_id'];
            }
        }

        if (function_exists('set_transient')) {
            set_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES, $map, max(60, min(3600, $ttl)));
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildForVariationData(
        int $productId,
        int $variationId,
        int $price,
        string $paymentType,
        string $currency,
    ): array {
        if ($variationId <= 0 || $paymentType === 'subscription' || $price <= 0) {
            return ['enabled' => false];
        }

        $item = CartItemContext::fromArray([
            'post_id' => $productId,
            'object_id' => $variationId,
            'quantity' => 1,
            'payment_type' => $paymentType,
            'unit_price' => $price,
            'subtotal' => $price,
            'other_info' => ['payment_type' => $paymentType],
        ]);

        if (! $item instanceof CartItemContext) {
            return ['enabled' => false];
        }

        $config = $this->resolver->resolve($item, false);
        if ($config === null) {
            return ['enabled' => false];
        }

        $locale = function_exists('determine_locale') ? determine_locale() : 'en_US';
        // No gateway is selected yet on the product page; assume a compatible gateway is
        // available so `require_auto` plans still preview on product pages while checkout
        // enforces the chosen payment method's subscription support.
        $quote = $this->quoteCalculator->quote(
            $item,
            $config,
            $this->now(),
            wp_timezone_string(),
            $locale,
            '',
            true,
            $currency,
        );

        if ($quote->blocked()) {
            return ['enabled' => false];
        }

        $depositLabel = $this->money->formatMinor($quote->depositAmountMinor(), $currency);
        $balanceLabel = $this->money->formatMinor($quote->balanceAmountMinor(), $currency);
        $priceLabel = $this->money->formatMinor($price, $currency);
        $dueDate = $this->display->formatDueDate(
            $quote->toCheckoutData()['due_at_local'] ?? '',
            $quote->toCheckoutData()['due_timezone'] ?? '',
        );
        $selectedMode = $this->selectedMode($variationId, $productId, $quote);
        $allowFullPaymentUpfront = $this->settings->allowFullPaymentUpfront()
            && $quote->balanceAmountMinor() > 0
            && $quote->projectionMode() !== CheckoutProjectionMode::FullPayment;
        $label = trim($this->textResolver->resolve($config, 'label', $locale)->text());

        return [
            'enabled' => true,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'currency' => $currency,
            'plan_label' => $label !== '' ? $label : __('Payment plan', Constants::TEXT_DOMAIN),
            'price_label' => $priceLabel,
            'deposit_label' => $depositLabel,
            'balance_label' => $balanceLabel,
            'due_date_label' => $dueDate,
            'due_at_gmt' => (string) ($quote->toCheckoutData()['due_at_gmt'] ?? ''),
            'cutoff_at_gmt' => $this->resolveCutoffAtGmt($config, $quote->toCheckoutData()),
            'collection_mode' => $config->collectionMode()->value,
            'projection_mode' => $quote->projectionMode()->value,
            'checkout_disclosure' => $quote->disclosureText(),
            'allow_full_payment_upfront' => $allowFullPaymentUpfront,
            'forced_full_payment' => $quote->projectionMode() === CheckoutProjectionMode::FullPayment,
            'selected_mode' => $selectedMode,
            'payment_plan_summary' => $quote->balanceAmountMinor() > 0 && $dueDate !== ''
                ? sprintf(
                    /* translators: 1: deposit amount, 2: balance amount, 3: due date. */
                    __('Pay %1$s today, %2$s due %3$s.', Constants::TEXT_DOMAIN),
                    $depositLabel,
                    $balanceLabel,
                    $dueDate,
                )
                : sprintf(
                    /* translators: 1: deposit amount, 2: balance amount. */
                    __('Pay %1$s today, %2$s due later.', Constants::TEXT_DOMAIN),
                    $depositLabel,
                    $balanceLabel,
                ),
            'full_payment_summary' => sprintf(
                /* translators: %s: full product amount. */
                __('One-time payment of %s today.', Constants::TEXT_DOMAIN),
                $priceLabel,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function choiceForVariation(int $variationId): array
    {
        $variationId = max(1, $variationId);
        $productId = $this->repository->productIdForVariation($variationId);

        if ($productId === null) {
            return [
                'requires_choice' => false,
                'product_id' => null,
                'variation_id' => $variationId,
            ];
        }

        $preview = $this->build($productId, $variationId);
        $requiresChoice = ($preview['enabled'] ?? false) === true
            && ($preview['allow_full_payment_upfront'] ?? false) === true
            && ($preview['forced_full_payment'] ?? false) !== true;

        return [
            'requires_choice' => $requiresChoice,
            'product_id' => $productId,
            'variation_id' => $variationId,
        ];
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    /**
     * Resolves the earliest UTC timestamp when a product's payment plan flips to late.
     *
     * @param array<string, mixed> $checkoutData
     */
    private function resolveCutoffAtGmt(\FChubPaymentPlans\Domain\Config\PlanConfig $config, array $checkoutData): string
    {
        $ruleType = $config->string('due_rule_type');
        if ($ruleType === 'fixed_date') {
            $dueDate = $config->string('due_date');
            $tzName = (string) ($checkoutData['due_timezone'] ?? 'UTC');
            if ($dueDate !== '') {
                try {
                    $tz = new \DateTimeZone($tzName !== '' ? $tzName : 'UTC');
                    $midnight = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dueDate . ' 00:00:00', $tz);
                    if ($midnight instanceof DateTimeImmutable) {
                        return $midnight->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                    }
                } catch (\Throwable) {
                    // Fall through to due_at_gmt.
                }
            }
        }

        return is_scalar($checkoutData['due_at_gmt'] ?? null) ? trim((string) $checkoutData['due_at_gmt']) : '';
    }

    private function selectedMode(int $variationId, int $productId, \FChubPaymentPlans\Domain\Checkout\CheckoutQuote $quote): string
    {
        if ($quote->projectionMode() === CheckoutProjectionMode::FullPayment) {
            return PurchaseMode::FULL_PAYMENT;
        }

        $selected = $this->selection->currentMode($variationId, $productId);

        return $selected !== '' ? $selected : PurchaseMode::PAYMENT_PLAN;
    }
}
