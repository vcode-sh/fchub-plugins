<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Tests\Unit\Frontend;

use FChubMultiCurrency\Bootstrap\Modules\FrontendModule;
use FChubMultiCurrency\Frontend\CurrencySwitcherRenderer;
use FChubMultiCurrency\Support\Constants;
use FChubMultiCurrency\Tests\Support\TestCase;
use FluentCart\Api\CurrencySettings;
use PHPUnit\Framework\Attributes\Test;

final class CurrencySwitcherRendererTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetResolvedContext();
        CurrencySettings::setMock(['currency' => 'EUR']);

        $this->setOption('fchub_mc_settings', [
            'enabled'             => 'yes',
            'base_currency'       => 'EUR',
            'display_currencies'  => [
                ['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimals' => 2, 'position' => 'left'],
                ['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'decimals' => 2, 'position' => 'left'],
            ],
            'show_rate_freshness_badge' => 'yes',
            'switcher_defaults' => [
                'show_symbol' => 'yes',
                'show_code' => 'no',
                'dropdown_position' => 'auto',
                'dropdown_direction' => 'auto',
                'favorite_currencies' => ['GBP'],
                'show_favorites_first' => 'yes',
            ],
        ]);

        $this->setWpdbMockRow([
            'base_currency' => 'EUR',
            'quote_currency' => 'USD',
            'rate' => '1.10000000',
            'provider' => 'manual',
            'fetched_at' => current_time('mysql'),
        ]);

        FrontendModule::registerAssets();
    }

    /**
     * The switcher markup goes into cached documents too, so it must name nobody.
     *
     * The noscript nonce is excluded and only that: it is per visitor by design, it
     * is consumed solely by the no-JavaScript form, and `wp_verify_nonce` fails
     * closed when a cached one is replayed.
     */
    #[Test]
    public function testSwitcherMarkupIsIdenticalForGuestsWithDifferentCookies(): void
    {
        $_COOKIE[Constants::COOKIE_KEY] = 'USD';
        $this->resetResolvedContext();
        $first = self::withoutNonce(FrontendModule::renderSwitcher([]));

        $_COOKIE[Constants::COOKIE_KEY] = 'GBP';
        $this->resetResolvedContext();
        $second = self::withoutNonce(FrontendModule::renderSwitcher([]));

        $this->assertSame($first, $second);
    }

    private static function withoutNonce(string $html): string
    {
        return (string) preg_replace('/value="[^"]*nonce[^"]*"/', 'value="NONCE"', $html);
    }

    #[Test]
    public function testRenderShortcodeEnqueuesAssetsAndIncludesNoscriptFallback(): void
    {
        $html = FrontendModule::renderSwitcher(['label' => 'Currency']);

        $this->assertScriptEnqueued('fchub-mc-switcher');
        $this->assertStyleEnqueued('fchub-mc-switcher');
        $this->assertStringContainsString('fchub-mc-switcher-fallback-form', $html);
        $this->assertStringContainsString(CurrencySwitcherRenderer::NOSCRIPT_NONCE, $html);
        $this->assertStringContainsString('Currency', $html);
    }

    #[Test]
    public function testRendererEscapesMaliciousLabelInput(): void
    {
        $html = FrontendModule::renderSwitcher([
            'label' => '<script>alert("x")</script><b>Currency</b>',
        ]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('Currency', $html);
    }

    #[Test]
    public function testRendererKeepsCurrencyCodeVisibleWhenAllTriggerTextOptionsAreDisabled(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_code' => 'no',
            'show_name' => 'no',
            'show_symbol' => 'no',
        ]);

        $this->assertStringContainsString('class="fchub-mc-switcher__code">EUR</span>', $html);
    }

    #[Test]
    public function testRendererCanShowCurrentCurrencyNameInTrigger(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_code' => 'no',
            'show_name' => 'yes',
        ]);

        $this->assertStringContainsString('class="fchub-mc-switcher__name">Euro</span>', $html);
        $this->assertStringNotContainsString('class="fchub-mc-switcher__code">USD</span>', $html);
    }

    #[Test]
    public function testRendererCanHideRateBadgePerInstance(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_rate_badge' => 'no',
        ]);

        $this->assertStringNotContainsString('fchub-mc-rate-badge', $html);
    }

    #[Test]
    public function testBaseCurrencyKeepsAHiddenFooterPlaceholderForCacheRecovery(): void
    {
        $this->setWpdbMockRow(null);
        \FChubMultiCurrency\Domain\Services\CurrencyContextService::reset();

        $html = FrontendModule::renderSwitcher([
            'show_rate_badge' => 'yes',
            'show_rate_value' => 'no',
            'show_context_note' => 'no',
        ]);

        $this->assertStringContainsString(
            'class="fchub-mc-switcher__footer" data-fchub-mc-switcher-footer hidden></span>',
            $html,
        );
    }

    #[Test]
    public function testRendererSupportsSymbolAndDropdownDirectionConfiguration(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_code' => 'no',
            'show_symbol' => 'yes',
            'dropdown_direction' => 'up',
        ]);

        $this->assertStringContainsString('class="fchub-mc-switcher__symbol">€</span>', $html);
        $this->assertStringContainsString('fchub-mc-switcher--direction-up', $html);
    }

    #[Test]
    public function testRendererSupportsOptionVisibilityControlsAndActiveIndicator(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_option_flags' => 'no',
            'show_option_codes' => 'no',
            'show_option_symbols' => 'yes',
            'show_option_names' => 'yes',
            'show_active_indicator' => 'yes',
        ]);

        $this->assertStringContainsString('class="fchub-mc-switcher__option-symbol">$</span>', $html);
        $this->assertStringNotContainsString('class="fchub-mc-switcher__option-code">USD</span>', $html);
        $this->assertStringContainsString('class="fchub-mc-switcher__option-check" aria-hidden="true">&#10003;</span>', $html);
    }

    #[Test]
    public function testRendererCanRenderRateValueAndCheckoutContextFooter(): void
    {
        $html = FrontendModule::renderSwitcher([
            'show_rate_value' => 'yes',
            'show_context_note' => 'yes',
        ]);

        $this->assertStringContainsString('Base currency currently in use.', $html);
        $this->assertStringContainsString('You are viewing the store base currency.', $html);
        $this->assertStringContainsString('data-fchub-mc-show-rate-badge="1"', $html);
        $this->assertStringContainsString('data-fchub-mc-show-rate-value="1"', $html);
        $this->assertStringContainsString('data-fchub-mc-show-context-note="1"', $html);
        $this->assertStringContainsString('data-fchub-mc-switcher-footer', $html);
    }

    #[Test]
    public function testRendererSupportsExpandedLabelPositionModel(): void
    {
        $html = FrontendModule::renderSwitcher([
            'label' => 'Currency',
            'label_position' => 'below',
        ]);

        $this->assertStringContainsString('fchub-mc-switcher-stage--label-below', $html);
    }

    #[Test]
    public function testShortcodeInheritsGlobalSwitcherDefaults(): void
    {
        $html = FrontendModule::renderSwitcher([]);

        $this->assertStringContainsString('class="fchub-mc-switcher__symbol">€</span>', $html);
        $this->assertStringNotContainsString('class="fchub-mc-switcher__code">USD</span>', $html);
    }

    #[Test]
    public function testMultipleSwitchersRenderUniqueFallbackSelectIds(): void
    {
        $first = FrontendModule::renderSwitcher([]);
        $second = FrontendModule::renderSwitcher([]);

        $this->assertStringContainsString('id="fchub-mc-switcher-fallback-select-1"', $first);
        $this->assertStringContainsString('for="fchub-mc-switcher-fallback-select-1"', $first);
        $this->assertStringContainsString('id="fchub-mc-switcher-fallback-select-2"', $second);
        $this->assertStringContainsString('for="fchub-mc-switcher-fallback-select-2"', $second);
    }

    #[Test]
    public function testSelectorButtonsBlockRendersFlagImages(): void
    {
        $html = \FChubMultiCurrency\Blocks\CurrencySelectorButtonsBlock::render();

        $this->assertStringContainsString('<img src="', $html);
        $this->assertStringContainsString('class="fchub-mc-flag"', $html);
    }
}
