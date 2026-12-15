<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Views;

use FChubCustomerPortal\Domain\Data\{Fields, Subscription};
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\FluentCart\PortalFormatting;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use FChubCustomerPortal\Views\{Display, SubscriptionView};
use PHPUnit\Framework\TestCase;

final class SubscriptionActionsTest extends TestCase
{
    public function testCancellationUsesStockRawStatusAndBillingCondition(): void
    {
        foreach ([[0, 'active', true], [1, 'active', true], [3, 'active', false], [0, 'canceled', false],
            [1, 'paused', true], [0, 'completed', true]] as [$times, $status, $visible]) {
            $override = $status === 'canceled' ? 'active' : 'canceled';
            $raw = ApiFixtures::subscription($override)['subscription'];
            $raw['bill_times'] = (string) $times;
            $raw['status'] = $status;
            $subscription = Subscription::fromApi(Fields::of($raw, 'subscription'), []);
            self::assertSame($visible, $subscription->actions->canCancelAutoRenew);
            self::assertSame($override, $subscription->status);
            self::assertSame($times, $subscription->billTimes);
            self::assertTrue($subscription->actions->canUpgrade);
            self::assertFalse($subscription->actions->canSwitchPaymentMethod);
            self::assertTrue($subscription->actions->canUpdatePaymentMethod);
        }
    }

    public function testFormsOwnOperationIdentityAndConfirmationWhileManageStaysPlain(): void
    {
        $raw = ApiFixtures::subscription()['subscription'];
        $raw['uuid'] = 'sub-actual';
        $raw['can_pause'] = $raw['can_resume'] = $raw['can_early_pay'] = true;
        $html = $this->render($raw);
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form');
        self::assertCount(4, $forms);
        $operations = [];
        foreach ($forms as $form) {
            $context = json_decode($form->getAttribute('data-wp-context'), true, 512, JSON_THROW_ON_ERROR);
            $operations[] = $context['operation'];
            self::assertSame('sub-actual', $context['id']);
            self::assertSame('actions.submit', $form->getAttribute('data-wp-on--submit'));
            self::assertSame('context.busy', $form->getAttribute('data-wp-bind--aria-busy'));
            self::assertSame('post', $form->getAttribute('method'));
            self::assertNotSame('', $form->getAttribute('data-wp-key'));
            self::assertSame($context['operation'] === 'cancel-auto-renew', $context['confirmation'] !== '');
            self::assertStringContainsString('state.actionDisabled', $document->saveHTML($form));
        }
        self::assertSame(['cancel-auto-renew', 'pause', 'resume', 'initiate-early-payment'], $operations);
        self::assertStringContainsString('Pay early', $html);
        self::assertStringContainsString('data-wp-bind--hidden="!context.ready"', $html);
        self::assertStringContainsString('<noscript>', $html);
        $manage = $xpath->query('//a[contains(@href,"fcp=manage")]')->item(0);
        self::assertFalse($manage->hasAttribute('data-wp-on--click'));
        self::assertSame(1, substr_count($html, '<aside>extension</aside>'));
        self::assertStringContainsString('Transactions', $html);
    }

    public function testServerFlagsAloneControlPauseResumeAndEarlyPayment(): void
    {
        $raw = ApiFixtures::subscription()['subscription'];
        $raw['bill_times'] = '3';
        self::assertStringNotContainsString('<form', $this->render($raw));
        foreach (['can_pause' => 'pause', 'can_resume' => 'resume', 'can_early_pay' => 'initiate-early-payment'] as $flag => $operation) {
            $record = $raw;
            $record[$flag] = true;
            $record['status'] = 'canceled';
            $html = html_entity_decode($this->render($record));
            self::assertSame(1, substr_count($html, '<form'));
            self::assertStringContainsString('"operation":"' . $operation . '"', $html);
        }
    }

    private function render(array $raw): string
    {
        return (new SubscriptionView(new Display(new PortalFormatting()), new PortalUrls('https://example.test/account')))
            ->render(Subscription::fromApi(Fields::of($raw, 'subscription'), ['end_of_subscription' => '<aside>extension</aside>']));
    }
}
