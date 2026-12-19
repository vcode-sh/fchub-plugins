<?php

declare(strict_types=1);

namespace FluentCart\App\Hooks\Handlers\ShortCodes {
    final class CustomerProfileHandler
    {
        public static string $echoHtml = '';
        public static bool $echoOnly = false;
        public static string $customHtml = '';
        public static int $customCalls = 0;
        public static int $renderCalls = 0;
        public static int $appCalls = 0;
        public static ?\Closure $renderApp = null;
        public static string $loginHtml = '<div class="fct_auth_wrap">login</div>';

        public function __construct() {}

        public static function make(mixed $attributes = null): self
        {
            return new self();
        }

        public function render(?array $viewData = null): ?string
        {
            self::$renderCalls++;
            echo self::$echoHtml;
            return self::$echoOnly ? null : self::$loginHtml;
        }

        public function renderCustomerApp(): void
        {
            self::$appCalls++;
            if (self::$renderApp !== null) {
                (self::$renderApp)();
                return;
            }
            echo '<div data-fluent-cart-customer-profile-app><app/></div>';
        }

        public function maybeCustomEndpointContent(): string
        {
            self::$customCalls++;
            return self::$customHtml;
        }
    }
}

namespace FluentCart\App\Services\CustomerIdentity {
    final class EmailVerificationService
    {
        public static bool $enabled = false;
        /** @var list<bool> answers for successive isRequired() calls; the last one repeats */
        public static array $required = [false];
        public static int $requiredCalls = 0;

        public static function isEnabled(): bool
        {
            return self::$enabled;
        }

        public static function isRequired(int $userId): bool
        {
            $answer = self::$required[min(self::$requiredCalls, count(self::$required) - 1)];
            self::$requiredCalls++;

            return $answer;
        }
    }

    final class EmailClaimPortal
    {
        public static string $html = '';
        /** @var list<bool> */
        public static array $linkCallsAtRender = [];
        public static int $requiredCallsAtRender = 0;

        public static function render(): string
        {
            self::$linkCallsAtRender = \FluentCart\Api\Resource\CustomerResource::$linkCalls;
            self::$requiredCallsAtRender = EmailVerificationService::$requiredCalls;

            return self::$html;
        }
    }
}

namespace FluentCart\Api\Resource {
    final class CustomerResource
    {
        /** @var list<bool> */
        public static array $linkCalls = [];
        public static ?object $customer = null;

        public static function getCurrentCustomer(bool $createIfNotExists = false): ?object
        {
            self::$linkCalls[] = $createIfNotExists;

            return self::$customer;
        }
    }
}

namespace FluentCart\App\Modules\Templating {
    final class AssetLoader
    {
        public static function loadCustomerDashboardGlobalAssets(): void
        {
            $GLOBALS['fchub_cp_test_asset_events'][] = 'native-global';
        }

        public static function loadCustomerDashboardAssets(): void
        {
            $GLOBALS['fchub_cp_test_asset_events'][] = 'native-app';
            \wp_enqueue_script('fluentcart-customer-js');
            \do_action('fluent_cart/customer_dashboard/enqueue_assets');
        }
    }
}

namespace FluentCart\Api {
    final class StoreSettings
    {
        public static int $pageId = 0;
        public static string $shopUrl = '';
        public function getCustomerProfilePageId(): int { return self::$pageId; }
        public function getShopPage(): string { return self::$shopUrl; }
    }
    final class ModuleSettings
    {
        public static bool $license = false;
        public static function isActive(string $module): bool { return self::$license; }
    }
}
namespace FluentCart\App {
    final class App
    {
        public static bool $pro = false;
        public static function isProActive(): bool { return self::$pro; }
    }
}
namespace FluentCart\App\Services {
    final class TemplateService
    {
        public static string $profileUrl = '';
        public static function getCustomerProfileUrl(string $extension = ''): string
        {
            return rtrim(self::$profileUrl, '/') . ($extension === '' ? '' : '/' . rtrim($extension, '/'));
        }
    }
    final class ProductReviewService
    {
        public static string $enabled = 'no';
        public static function getReviewSettings(): array { return ['reviews_enabled' => self::$enabled]; }
    }
}
namespace FluentCart\App\Helpers {
    final class Helper
    {
        public static array $moneyCalls = [];
        public static string $formatted = '&euro; 12.34';
        public static function getUserAvatarUrl(int $id, string $email): string { return 'https://example.test/avatar/' . $id; }
        public static function toDecimal(int $amount, bool $currency, string $code): string
        {
            self::$moneyCalls[] = [$amount, $currency, $code];
            return self::$formatted;
        }
    }
}
namespace FluentCart\App\Models {
    final class Customer
    {
        public function __construct(public int $id, public string $full_name, public string $email, public string $photo) {}
        public function getAttribute(string $key): mixed { return $this->$key; }
    }

    final class Subscription
    {
        public static bool $exists = false;
        public static array $where = [];
        public static function query(): self { return new self(); }
        public function where(string $key, mixed $value): self { self::$where = [$key, $value]; return $this; }
        public function exists(): bool { return self::$exists; }
    }
}

namespace FluentCart\App\Services\Localization {
    final class LocalizationManager
    {
        public static array $countries = [['value' => 'GB', 'name' => 'United Kingdom']];
        public static int $countriesCalls = 0;
        public static array $states = [];
        public static array $locale = [];
        public static function getInstance(): self { return new self(); }
        public function countriesOptions(): array { self::$countriesCalls++; return self::$countries; }
        public function statesOptions(?string $country = null): array { return self::$states; }
        public function addressLocales(?string $country = null): array { return self::$locale; }
    }
}
namespace FluentCart\App\Services\Renderer {
    final class CheckoutFieldsSchema
    {
        public static array $enabled = [];
        public static array $required = [];
        public static function isCompanyNameEnabled(): bool { return in_array('company_name', self::$enabled, true); }
        public static function isCompanyNameRequired(): bool { return in_array('company_name', self::$required, true); }
        public static function isVatNumberEnabled(): bool { return in_array('vat_number', self::$enabled, true); }
        public static function isVatNumberRequired(): bool { return in_array('vat_number', self::$required, true); }
        public static function isLegalRegistrationIdEnabled(): bool { return in_array('legal_registration_id', self::$enabled, true); }
        public static function isLegalRegistrationIdRequired(): bool { return in_array('legal_registration_id', self::$required, true); }
    }
}
