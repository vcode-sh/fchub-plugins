<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\FluentCart;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\FluentCart\EmailNotificationsRegistry;
use FChubPaymentPlans\FluentCart\OrderEmailEntitlementsHooks;
use FChubPaymentPlans\FluentCart\PaymentPlanSmartCodes;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;

final class EmailNotificationsAndSmartCodesTest extends PluginTestCase
{
    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new Clock(new DateTimeImmutable('2026-04-10 10:00:00', new DateTimeZone('UTC')));
    }

    public function testRegistersThreePaymentPlanNotificationsAndResolvesTemplatePathsSafely(): void
    {
        $registry = new EmailNotificationsRegistry(new MoneyFormatter(), $this->clock);

        $registered = $registry->registerNotifications([
            'order_paid_customer' => ['group' => 'order', 'title' => 'Purchase receipt to customer'],
        ]);

        self::assertArrayHasKey('order_paid_customer', $registered);
        foreach (
            [
            EmailNotificationsRegistry::NOTIFICATION_PAYMENT_LINK_READY => EmailNotificationsRegistry::TEMPLATE_PAYMENT_LINK_READY,
            EmailNotificationsRegistry::NOTIFICATION_BALANCE_REMINDER => EmailNotificationsRegistry::TEMPLATE_BALANCE_REMINDER,
            EmailNotificationsRegistry::NOTIFICATION_BALANCE_OVERDUE => EmailNotificationsRegistry::TEMPLATE_BALANCE_OVERDUE,
            EmailNotificationsRegistry::NOTIFICATION_BALANCE_PAID => EmailNotificationsRegistry::TEMPLATE_BALANCE_PAID,
            EmailNotificationsRegistry::NOTIFICATION_SCHEDULE_CANCELED => EmailNotificationsRegistry::TEMPLATE_SCHEDULE_CANCELED,
            ] as $name => $templatePath
        ) {
            self::assertArrayHasKey($name, $registered);
            self::assertSame('payment_plans', $registered[$name]['group']);
            self::assertSame('{{payment_plan.recipient_email}}', $registered[$name]['to']);
            self::assertSame($templatePath, $registered[$name]['template_path']);

            $resolved = $registry->resolveTemplateViewPath('emails.' . $templatePath, [
                'template_path' => $templatePath,
                'view_data' => [],
            ]);
            self::assertIsString($resolved);
            self::assertFileExists($resolved);
        }

        // Core FluentCart template paths must pass through untouched.
        self::assertSame(
            'emails.order.paid.customer',
            $registry->resolveTemplateViewPath('emails.order.paid.customer', ['template_path' => 'order.paid.customer']),
        );
    }

    public function testInjectsPreviewDataRendersTemplatesWithEscapingAndOmitsCtaWhenPayUrlIsEmpty(): void
    {
        $registry = new EmailNotificationsRegistry(new MoneyFormatter(), $this->clock);
        $basePreview = [
            'customer' => (object) [
                'full_name' => 'Jane <script>alert(1)</script> Doe',
                'email' => 'jane@example.test',
            ],
        ];

        // Core template preview data must not be modified.
        $untouched = $registry->injectPreviewData($basePreview, ['template' => 'order.paid.customer']);
        self::assertArrayNotHasKey('payment_plan', $untouched);

        foreach (
            [
            EmailNotificationsRegistry::TEMPLATE_PAYMENT_LINK_READY,
            EmailNotificationsRegistry::TEMPLATE_BALANCE_REMINDER,
            EmailNotificationsRegistry::TEMPLATE_BALANCE_OVERDUE,
            ] as $templatePath
        ) {
            $previewData = $registry->injectPreviewData($basePreview, ['template' => $templatePath]);
            $file = $registry->resolveTemplateViewPath('emails.' . $templatePath, ['template_path' => $templatePath]);
            self::assertIsString($file);

            $html = $this->renderTemplate($file, $previewData);

            self::assertStringNotContainsString('<script>', $html);
            self::assertStringContainsString('800.00 EUR', $html);
            self::assertStringContainsString('May 10, 2026', $html);
            self::assertStringContainsString('sample-balance-preview', $html);
        }

        // Omitting pay_url must omit CTA button and show availability date instead.
        $noPayUrlData = $registry->injectPreviewData($basePreview, [
            'template' => EmailNotificationsRegistry::TEMPLATE_BALANCE_REMINDER,
        ]);
        $noPayUrlData['payment_plan']['pay_url'] = '';
        $noPayUrlData['payment_plan']['available_on'] = 'May 5, 2026';

        $reminderHtml = $this->renderTemplate(
            FCHUB_PAYMENT_PLANS_PATH . 'app/Views/emails/balance-reminder.php',
            $noPayUrlData,
        );
        self::assertStringNotContainsString('Pay remaining balance', $reminderHtml);
        self::assertStringContainsString('May 5, 2026', $reminderHtml);

        // Balance paid and schedule canceled templates escape untrusted data and omit pay CTA.
        foreach (
            [
            EmailNotificationsRegistry::TEMPLATE_BALANCE_PAID => 'payment plan is now complete',
            EmailNotificationsRegistry::TEMPLATE_SCHEDULE_CANCELED => 'has been canceled',
            ] as $templatePath => $expectedPhrase
        ) {
            $previewData = $registry->injectPreviewData($basePreview, ['template' => $templatePath]);
            $file = $registry->resolveTemplateViewPath('emails.' . $templatePath, ['template_path' => $templatePath]);
            self::assertIsString($file);

            $html = $this->renderTemplate($file, $previewData);

            self::assertStringNotContainsString('<script>', $html);
            self::assertStringNotContainsString('Pay remaining balance', $html);
            self::assertStringContainsString('800.00 EUR', $html);
            self::assertStringContainsString($expectedPhrase, $html);
        }
    }

    public function testEveryEmailedLinkOfACustomerWithAnAccountCarriesTheSameTokenAndPaysSignedOut(): void
    {
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'buyer@example.com'];
        $schedules = new ScheduleRepository(new FakeWpdb());
        $links = new BalanceOrderLinkService($schedules);
        $balanceOrder = new Order([
            'id' => 912,
            'uuid' => 'bal-order-uuid-912',
            'currency' => 'EUR',
            'payment_status' => 'pending',
            'total_amount' => 80000,
            'total_paid' => 0,
        ]);
        $scheduleId = $schedules->insert([
            'uuid' => 'sched-account',
            'status' => 'manual_required',
            'customer_id' => 50,
            'user_id' => 401,
            'deposit_order_id' => 911,
            'balance_order_id' => 912,
            'currency' => 'EUR',
            'deposit_amount' => 20000,
            'balance_amount' => 80000,
            'created_at_gmt' => '2026-03-01 12:00:00',
            'due_at_gmt' => '2026-04-09 12:00:00',
            'due_at_local' => '2026-04-09 14:00:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $depositOrder = new Order(['id' => 911, 'currency' => 'EUR', 'meta' => [Constants::ORDER_META_SCHEDULE_ID => $scheduleId]]);
        $emails = new ScheduleEmailService($links, clock: $this->clock);

        self::assertTrue($emails->sendPaymentLink((array) $schedules->find($scheduleId), $links->paymentLink((array) $schedules->find($scheduleId))));
        self::assertTrue($emails->sendReminder((array) $schedules->find($scheduleId), 'overdue', 1));
        $texts = array_column($GLOBALS['_fchub_payment_plans_test_mail'], 'message');
        $texts[] = (string) (new PaymentPlanSmartCodes($schedules, $links))->resolveFallback('payment_plan.pay_url', ['order' => $depositOrder]);
        $texts[] = (new OrderEmailEntitlementsHooks($schedules, links: $links, clock: $this->clock))->renderHtml($depositOrder);

        self::assertCount(4, $texts);
        $tokens = [];
        foreach ($texts as $text) {
            self::assertSame(1, preg_match('/' . Constants::BALANCE_GUEST_TOKEN_QUERY_ARG . '=([a-f0-9]{48})/', $text, $match), $text);
            $tokens[] = $match[1];
        }
        self::assertCount(1, array_unique($tokens));
        self::assertStringNotContainsString($tokens[0], (string) json_encode($schedules->find($scheduleId)), 'Only the hash is stored.');

        self::assertSame(912, (new NativeBalancePaymentLinkGuard($schedules))->guardCustomCheckout($balanceOrder, [
            'now_gmt' => '2026-04-10 10:00:00',
            'customer_id' => 0,
            'user_id' => 0,
            'guest_token' => $tokens[0],
        ])->orderId());
    }

    public function testSmartCodesRegisterIdempotentlyAndResolveFromScheduleSnapshotAndFallbacks(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $links = new BalanceOrderLinkService($schedules, new BalanceOrderSchedulePolicy());
        $smartCodes = new PaymentPlanSmartCodes($schedules, $links);

        // Editor & confirmation shortcode registration is idempotent.
        $editor = $smartCodes->registerEditorShortcodes(['order' => ['title' => 'Order', 'key' => 'order', 'shortcodes' => []]]);
        self::assertArrayHasKey('payment_plan', $editor);
        self::assertArrayHasKey('{{payment_plan.pay_url}}', $editor['payment_plan']['shortcodes']);

        $confirmation = $smartCodes->registerConfirmationShortcodes([['title' => 'Order', 'key' => 'order', 'shortcodes' => []]]);
        self::assertCount(2, $confirmation);
        self::assertCount(2, $smartCodes->registerConfirmationShortcodes($confirmation));

        // 1. Guest schedule resolves all fields and appends guest token to pay_url.
        new Order(['id' => 902, 'uuid' => 'bal-order-uuid-902', 'currency' => 'EUR', 'payment_status' => 'pending']);
        $scheduleId = $schedules->insert([
            'uuid' => 'sched-sc-1',
            'status' => 'manual_required',
            'customer_id' => 50,
            'user_id' => 0,
            'deposit_order_id' => 901,
            'balance_order_id' => 902,
            'product_id' => 77,
            'variation_id' => 78,
            'currency' => 'EUR',
            'deposit_amount' => 20000,
            'balance_amount' => 80000,
            'due_at_gmt' => '2026-05-10 12:00:00',
            'due_at_local' => '2026-05-10 14:00:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'plan_label' => 'Early Bird Deposit',
                Constants::BALANCE_ORDER_CONFIG_KEY => [
                    'source_product_title' => 'Summer Camp',
                    'source_order_invoice_no' => 'INV-1042',
                ],
            ],
        ]);
        $depositOrder = new Order([
            'id' => 901,
            'invoice_no' => 'INV-1042',
            'currency' => 'EUR',
            'customer' => (object) ['email' => 'guest@example.test'],
            'meta' => [Constants::ORDER_META_SCHEDULE_ID => $scheduleId],
        ]);
        $context = ['order' => $depositOrder];

        self::assertSame('Early Bird Deposit', $smartCodes->resolveFallback('payment_plan.plan_label', $context));
        self::assertSame('Summer Camp', $smartCodes->resolveFallback('payment_plan.product_title', $context));
        self::assertSame('#INV-1042', $smartCodes->resolveFallback('payment_plan.order_ref', $context));

        // Without a stored title the plan's own product names the email, not a fee that happens to come first.
        $feeFirstId = $schedules->insert(array_replace($schedules->find($scheduleId) ?? [], ['id' => null, 'uuid' => 'fee-first', 'deposit_order_id' => 903, 'product_id' => 77, 'config' => []]));
        $feeFirst = new Order([
            'id' => 903,
            'meta' => [Constants::ORDER_META_SCHEDULE_ID => $feeFirstId],
            'order_items' => [(object) ['post_id' => 0, 'title' => 'Handling fee'], (object) ['post_id' => 77, 'post_title' => 'Pottery class']],
        ]);
        self::assertSame('Pottery class', $smartCodes->resolveFallback('payment_plan.product_title', ['order' => $feeFirst]));
        self::assertSame('200.00 EUR', $smartCodes->resolveFallback('payment_plan.deposit_amount', $context));
        self::assertSame('800.00 EUR', $smartCodes->resolveFallback('payment_plan.balance_amount', $context));
        self::assertSame('May 10, 2026', $smartCodes->resolveFallback('payment_plan.due_date', $context));
        self::assertSame('800.00 EUR due May 10, 2026', $smartCodes->resolveFallback('payment_plan.schedule_summary', $context));
        self::assertSame('guest@example.test', $smartCodes->resolveFallback('payment_plan.recipient_email', $context));

        $payUrl = $smartCodes->resolveFallback('payment_plan.pay_url', $context);
        self::assertIsString($payUrl);
        self::assertStringContainsString('order_hash=bal-order-uuid-902', $payUrl);
        self::assertStringContainsString(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG . '=', $payUrl);

        // Terminal or automatic schedules must not emit pay_url or mint guest tokens.
        $schedules->update($scheduleId, ['status' => 'paid']);
        self::assertSame('', $smartCodes->resolveFallback('payment_plan.pay_url', $context));
        $schedules->update($scheduleId, ['status' => 'canceled']);
        self::assertSame('', $smartCodes->resolveFallback('payment_plan.pay_url', $context));
        $schedules->update($scheduleId, ['status' => 'auto_scheduled', 'collection_engine' => 'fluentcart_subscription']);
        self::assertSame('', $smartCodes->resolveFallback('payment_plan.pay_url', $context));

        // 2. Order with snapshot only (no schedule row yet).
        $snapshotOrder = new Order([
            'id' => 950,
            'invoice_no' => 'INV-950',
            'currency' => 'USD',
            'order_items' => [(object) ['post_title' => 'Workshop Pass']],
            'meta' => [
                Constants::ORDER_META_SNAPSHOT => [
                    'plan_label' => 'Split 50/50',
                    'deposit_amount' => 15000,
                    'balance_amount' => 15000,
                    'currency' => 'USD',
                    'due_at_local' => '2026-08-01 09:00:00',
                    'due_timezone' => 'UTC',
                    'collection_mode' => 'prefer_auto',
                    'collection_engine' => 'fluentcart_subscription',
                ],
            ],
        ]);
        self::assertSame('Split 50/50', $smartCodes->resolveFallback('payment_plan.plan_label', ['order' => $snapshotOrder]));
        self::assertSame('150.00 USD', $smartCodes->resolveFallback('payment_plan.balance_amount', ['order' => $snapshotOrder]));
        self::assertSame('Automatic collection', $smartCodes->resolveFallback('payment_plan.collection_method', ['order' => $snapshotOrder]));

        // 3. Plain order never leaks raw tags and supports |default fallback.
        $plainOrder = new Order(['id' => 999, 'invoice_no' => 'INV-999']);
        self::assertSame('', $smartCodes->resolveFallback('payment_plan.schedule_summary', ['order' => $plainOrder]));
        self::assertSame('None', $smartCodes->resolveFallback('payment_plan.schedule_summary|None', ['order' => $plainOrder]));

        // 4. Unrelated and unknown keys pass through untouched.
        self::assertSame('order.invoice_no', $smartCodes->resolveFallback('order.invoice_no', $context));
        self::assertSame('payment_plan.nonexistent', $smartCodes->resolveFallback('payment_plan.nonexistent', $context));
        self::assertSame('', $smartCodes->resolveFallback('', $context));
    }

    /**
     * @param array<string, mixed> $viewData
     */
    private function renderTemplate(string $file, array $viewData): string
    {
        extract($viewData, EXTR_SKIP);
        ob_start();
        include $file;

        return (string) ob_get_clean();
    }
}
