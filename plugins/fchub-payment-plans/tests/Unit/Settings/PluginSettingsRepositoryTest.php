<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Settings;

use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class PluginSettingsRepositoryTest extends PluginTestCase
{
    public function testDefaultsToUpfrontEnabledAndRecoversFromCorruptStoredOption(): void
    {
        $repository = new PluginSettingsRepository();

        self::assertSame(['allow_full_payment_upfront' => true], $repository->all());
        self::assertTrue($repository->allowFullPaymentUpfront());

        // Corrupt non-array option value must fall back to safe default without throwing.
        update_option(Constants::OPTION_SETTINGS, 'corrupt-string', false);
        self::assertSame(['allow_full_payment_upfront' => true], $repository->all());
    }

    public function testSaveNormalizesBooleanLikeInputsStripsUnknownKeysAndInvalidatesTransient(): void
    {
        $repository = new PluginSettingsRepository();
        set_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES, ['10' => 20], 300);

        $savedFalse = $repository->save([
            'allow_full_payment_upfront' => '0',
            'unknown_key' => 'ignored',
        ]);
        self::assertSame(['allow_full_payment_upfront' => false], $savedFalse);
        self::assertFalse($repository->allowFullPaymentUpfront());
        self::assertFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));

        self::assertSame(
            ['allow_full_payment_upfront' => true],
            $repository->save(['allow_full_payment_upfront' => '1']),
        );
        self::assertSame(
            ['allow_full_payment_upfront' => false],
            $repository->save(['allow_full_payment_upfront' => 0]),
        );
        self::assertSame(
            ['allow_full_payment_upfront' => false],
            $repository->save(['allow_full_payment_upfront' => false]),
        );
    }
}
