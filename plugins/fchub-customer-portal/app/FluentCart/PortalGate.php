<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\Data\CustomContent;
use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Domain\PortalLocation;
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\RouteContext;
use FChubCustomerPortal\Navigation\NavItem;
use FluentCart\Api\StoreSettings;
use FluentCart\Api\ModuleSettings;
use FluentCart\App\App;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Models\Customer;
use FluentCart\App\Services\ProductReviewService;
use FluentCart\App\Services\TemplateService;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\CustomerIdentity\EmailClaimPortal;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;

defined('ABSPATH') || exit;

/**
 * Admission and presentation snapshots from FluentCart. It calls FluentCart's own code in the
 * order CustomerProfileHandler::renderCustomerAppContainer() does; it never copies security logic.
 */
final readonly class PortalGate
{
    public const MIN_VERSION = '2.3.1';
    public const MAX_VERSION_EXCLUSIVE = '2.4.0';

    /** Every internal symbol the portal calls, for the boot-time compatibility check. */
    public const REQUIRED = [
        CustomerProfileHandler::class => ['__construct', 'make', 'render', 'maybeCustomEndpointContent', 'renderCustomerApp'],
        EmailClaimPortal::class => ['render'],
        EmailVerificationService::class => ['isEnabled', 'isRequired'],
        CustomerResource::class => ['getCurrentCustomer'],
        AssetLoader::class => ['loadCustomerDashboardGlobalAssets', 'loadCustomerDashboardAssets'],
        StoreSettings::class => ['getCustomerProfilePageId', 'getShopPage'],
        TemplateService::class => ['getCustomerProfileUrl'],
        ModuleSettings::class => ['isActive'],
        App::class => ['isProActive'],
        Helper::class => ['getUserAvatarUrl', 'toDecimal'],
        Subscription::class => ['query'],
        Customer::class => ['getAttribute'],
        ProductReviewService::class => ['getReviewSettings'],
    ];

    public function __construct(private string $fluentCartVersion)
    {
    }

    public static function fromRuntime(): self
    {
        return new self(defined('FLUENTCART_VERSION') ? (string) constant('FLUENTCART_VERSION') : '');
    }

    /** Why the portal must fall back to FluentCart's stock dashboard, or null when it need not. */
    public function incompatibility(): ?string
    {
        if ($this->fluentCartVersion === '') {
            return 'FluentCart is not active.';
        }

        // The `-dev` suffix is the lowest pre-release, so a 2.4.0 beta or RC is excluded too.
        if (
            version_compare($this->fluentCartVersion, self::MIN_VERSION, '<')
            || version_compare($this->fluentCartVersion, self::MAX_VERSION_EXCLUSIVE . '-dev', '>=')
        ) {
            return sprintf(
                'FluentCart %s is outside the tested range >= %s, < %s.',
                $this->fluentCartVersion,
                self::MIN_VERSION,
                self::MAX_VERSION_EXCLUSIVE,
            );
        }

        $missing = self::missingSymbols(self::REQUIRED);

        return $missing === [] ? null : 'FluentCart no longer provides: ' . implode(', ', $missing) . '.';
    }

    /**
     * @param array<string, list<string>> $required
     * @return list<string>
     */
    public static function missingSymbols(array $required): array
    {
        $missing = [];
        foreach ($required as $class => $methods) {
            if (!class_exists($class)) {
                $missing[] = $class;
                continue;
            }
            foreach ($methods as $method) {
                if (!method_exists($class, $method)) {
                    $missing[] = $class . '::' . $method;
                }
            }
        }

        return $missing;
    }

    public function admit(): Admission
    {
        if (!is_user_logged_in()) {
            return new Admission(AdmissionState::LoggedOut, (string) CustomerProfileHandler::make()->render());
        }

        $userId = get_current_user_id();

        // Link first, so the claim notice offers only guest history that is still unlinked.
        if (!EmailVerificationService::isRequired($userId)) {
            CustomerResource::getCurrentCustomer(!EmailVerificationService::isEnabled());
        }

        $notice = EmailClaimPortal::render();

        return EmailVerificationService::isRequired($userId)
            ? new Admission(AdmissionState::VerificationPending, $notice)
            : new Admission(AdmissionState::Admitted, $notice);
    }
    public function location(): PortalLocation
    {
        $missing = self::missingSymbols([
            StoreSettings::class => ['getCustomerProfilePageId', 'getShopPage'],
            TemplateService::class => ['getCustomerProfileUrl'],
        ]);
        if ($missing !== []) {
            return new PortalLocation(0, '', '', '', false);
        }
        $settings = new StoreSettings();
        $pageId = (int) $settings->getCustomerProfilePageId();
        if ($pageId <= 0) {
            return new PortalLocation(0, '', '', '', false);
        }
        $baseUrl = TemplateService::getCustomerProfileUrl('/');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PortalUrls validates the unslashed path; sanitising changes route identifiers.
        $requestUri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $relative = $baseUrl !== '' ? (new PortalUrls($baseUrl))->relativePath($requestUri) : null;

        return new PortalLocation(
            $pageId,
            $baseUrl,
            $settings->getShopPage(),
            $relative ?? '',
            get_queried_object_id() === $pageId && $relative !== null,
        );
    }

    /** Read only after admission; no FluentCart models leave this boundary. */
    public function context(PortalLocation $location): PortalContext
    {
        $current = CustomerResource::getCurrentCustomer();
        $customer = $current instanceof Customer ? $current : null;
        $user = wp_get_current_user();
        $identity = new CustomerIdentity(
            $customer ? (string) $customer->getAttribute('full_name') : (string) $user->display_name,
            $customer ? (string) $customer->getAttribute('email') : (string) $user->user_email,
            $customer ? (string) $customer->getAttribute('photo') : (string) Helper::getUserAvatarUrl($user->ID, $user->user_email),
            $customer !== null && Subscription::query()->where('customer_id', $customer->getAttribute('id'))->exists(),
        );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentCart owns this extension contract.
        $endpoints = apply_filters('fluent_cart/customer_portal/custom_endpoints', []);
        $keys = is_array($endpoints) ? array_values(array_filter(array_keys($endpoints), 'is_string')) : [];

        return new PortalContext($location, $identity, new RouteContext(
            ModuleSettings::isActive('license') && App::isProActive(),
            (ProductReviewService::getReviewSettings()['reviews_enabled'] ?? '') === 'yes',
            false,
            $keys,
        ));
    }

    /**
     * @param list<NavItem> $items
     * @return list<NavItem>
     */
    public function navigation(array $items, string $baseUrl): array
    {
        $menu = [];
        foreach ($items as $item) {
            $menu[$item->key] = [
                'label' => $item->label, 'link' => $item->url, 'icon_svg' => $item->iconHtml,
                'icon_url' => $item->iconUrl, 'css_class' => $item->cssClass,
            ];
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentCart owns this extension contract.
        $filtered = apply_filters('fluent_cart/global_customer_menu_items', $menu, ['base_url' => $baseUrl]);
        $result = [];
        foreach (is_array($filtered) ? $filtered : [] as $key => $item) {
            if (!is_string($key) || !is_array($item) || !is_string($item['label'] ?? null) || !is_string($item['link'] ?? null)) {
                continue;
            }
            $result[] = new NavItem(
                $key,
                $item['label'],
                $item['link'],
                is_string($item['icon_svg'] ?? null) ? $item['icon_svg'] : '',
                is_string($item['icon_url'] ?? null) ? $item['icon_url'] : '',
                is_string($item['css_class'] ?? null) ? $item['css_class'] : '',
            );
        }

        return $result;
    }

    public function customContent(): CustomContent
    {
        $html = (string) (new CustomerProfileHandler())->maybeCustomEndpointContent();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentCart owns this extension contract.
        $activeTab = apply_filters('fluent_cart/customer_portal/active_tab', '');

        return new CustomContent($html, is_string($activeTab) ? $activeTab : '');
    }

    public function stockDashboard(): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $returned = CustomerProfileHandler::make()->render();
            return (string) ob_get_contents() . (is_string($returned) ? $returned : '');
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
