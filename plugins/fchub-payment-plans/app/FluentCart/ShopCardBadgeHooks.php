<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\DueDate\LatePurchaseAction;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;

/**
 * Renders a lightweight deposit badge on FluentCart shop/archive product cards
 * and marks eligible cards with the `fct-has-payment-plan` CSS class.
 */
final class ShopCardBadgeHooks
{
    /** @var array<int, string|null> */
    private array $badgeCache = [];

    /** @var array<int, bool>|null */
    private ?array $enabledSet = null;

    public function __construct(
        private readonly ProductPlanConfigRepository $productPlans,
        private readonly DueDateResolver $dueDateResolver = new DueDateResolver(),
        private readonly Clock $clock = new Clock(),
        private readonly MoneyFormatter $money = new MoneyFormatter(),
        private readonly PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/product/card_classes', [$this, 'addCardClasses'], 20, 2);
        add_action('fluent_cart/product/group/after_price_block', [$this, 'renderBadge'], 20, 1);
    }

    /**
     * @param array<int, string> $classes
     * @param array<string, mixed> $context
     * @return array<int, string>
     */
    public function addCardClasses(array $classes, array $context = []): array
    {
        $productId = $this->productIdFromContext($context);
        if ($productId <= 0 || ! $this->isProductEnabled($productId)) {
            return $classes;
        }

        if ($this->badgeText($productId, $context) === null) {
            return $classes;
        }

        if (! in_array('fct-has-payment-plan', $classes, true)) {
            $classes[] = 'fct-has-payment-plan';
        }

        return $classes;
    }

    public function renderBadge(mixed $context = null): void
    {
        $contextArray = is_array($context) ? $context : [];
        $productId = $this->productIdFromContext($contextArray);

        if ($productId <= 0 || ! $this->isProductEnabled($productId)) {
            return;
        }

        $label = $this->badgeText($productId, $contextArray);
        if ($label === null || $label === '') {
            return;
        }

        echo '<div class="fchub-pp-card-badge-wrap">'
            . '<span class="fchub-pp-card-badge">' . esc_html($label) . '</span>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $context
     */
    public function badgeText(int $productId, array $context = []): ?string
    {
        if (array_key_exists($productId, $this->badgeCache)) {
            return $this->badgeCache[$productId];
        }

        $rawConfig = $this->productPlans->load($productId);
        if (empty($rawConfig['enabled'])) {
            return $this->badgeCache[$productId] = null;
        }

        $config = PlanConfig::fromArray($rawConfig);
        $decision = $this->dueDateResolver->resolve($config, $this->clock->now(), $this->siteTimezone())->latePurchaseDecision();

        if (
            $decision->late()
            && in_array($decision->action(), [LatePurchaseAction::PayFullNow, LatePurchaseAction::BlockCheckout], true)
        ) {
            return $this->badgeCache[$productId] = null;
        }

        $summary = $this->productPlans->productSummary($productId);
        $currency = $this->display->currency($summary['currency'] ?? 'EUR');
        $contextPrice = is_numeric($context['current_price'] ?? null) ? (int) $context['current_price'] : 0;
        $minPrice = $contextPrice > 0
            ? $contextPrice
            : (int) ($summary['min_price'] ?? $summary['price'] ?? 0);
        $maxPrice = (int) ($summary['max_price'] ?? $minPrice);

        $depositType = $config->string('deposit_type');

        if ($depositType === 'percent') {
            $percent = $config->int('deposit_percent');
            if ($percent <= 0 || $percent >= 100) {
                return $this->badgeCache[$productId] = null;
            }

            if ($minPrice > 0 && $maxPrice > $minPrice) {
                $depositMinor = intdiv($minPrice * $percent, 100);
                if ($depositMinor > 0 && $depositMinor < $minPrice) {
                    return $this->badgeCache[$productId] = sprintf(
                        /* translators: %s: formatted minimum deposit amount. */
                        __('Deposit from %s', Constants::TEXT_DOMAIN),
                        $this->money->formatMinor($depositMinor, $currency),
                    );
                }
            }

            return $this->badgeCache[$productId] = sprintf(
                /* translators: %d: deposit percentage. */
                __('%d%% deposit available', Constants::TEXT_DOMAIN),
                $percent,
            );
        }

        $depositAmount = $config->int('deposit_amount');
        if ($depositAmount <= 0) {
            return $this->badgeCache[$productId] = null;
        }

        if ($minPrice > 0 && $depositAmount >= $minPrice && $maxPrice <= $depositAmount) {
            return $this->badgeCache[$productId] = null;
        }

        return $this->badgeCache[$productId] = sprintf(
            /* translators: %s: formatted deposit amount. */
            __('Deposit from %s', Constants::TEXT_DOMAIN),
            $this->money->formatMinor($depositAmount, $currency),
        );
    }

    private function isProductEnabled(int $productId): bool
    {
        if ($this->enabledSet === null) {
            $enabledIds = $this->productPlans->enabledProductIds();
            $this->enabledSet = [];
            foreach ($enabledIds as $id) {
                $this->enabledSet[$id] = true;
            }

            if ($enabledIds !== []) {
                $this->productPlans->preloadProducts($enabledIds);
            }
        }

        return isset($this->enabledSet[$productId]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function productIdFromContext(array $context): int
    {
        if (is_numeric($context['product_id'] ?? null) && (int) $context['product_id'] > 0) {
            return (int) $context['product_id'];
        }

        $product = $context['product'] ?? null;
        if (is_object($product)) {
            if (isset($product->ID) && is_numeric($product->ID)) {
                return (int) $product->ID;
            }

            if (isset($product->id) && is_numeric($product->id)) {
                return (int) $product->id;
            }
        }

        if (is_array($product)) {
            if (isset($product['ID']) && is_numeric($product['ID'])) {
                return (int) $product['ID'];
            }

            if (isset($product['id']) && is_numeric($product['id'])) {
                return (int) $product['id'];
            }
        }

        return 0;
    }

    private function siteTimezone(): string
    {
        return function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
    }
}
