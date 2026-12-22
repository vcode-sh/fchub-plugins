<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\FluentCart\EmailNotificationsRegistry;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ScheduleEmailServiceTest extends PluginTestCase
{
    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new Clock(new DateTimeImmutable('2026-09-14 07:30:00', new DateTimeZone('UTC')));
        $GLOBALS['_fchub_payment_plans_test_users'][401] = ['user_email' => 'customer@example.test'];
    }

    public function testReminderFormatsSingularAndPluralDaysAndHumanReadableDate(): void
    {
        $service = new ScheduleEmailService(clock: $this->clock);
        $schedule = $this->schedule();

        self::assertTrue($service->sendReminder($schedule, 'upcoming', 1));
        self::assertTrue($service->sendReminder($schedule, 'overdue', 3));

        $upcoming = $GLOBALS['_fchub_payment_plans_test_mail'][0]['message'];
        $overdue = $GLOBALS['_fchub_payment_plans_test_mail'][1]['message'];

        self::assertStringContainsString('Sep 15, 2026', $upcoming);
        self::assertStringNotContainsString('2026-09-15 09:30:00', $upcoming);
        self::assertStringContainsString('in 1 day', $upcoming);
        self::assertStringNotContainsString('day(s)', $upcoming);

        self::assertStringContainsString('Sep 15, 2026', $overdue);
        self::assertStringContainsString('3 days overdue', $overdue);
        self::assertStringNotContainsString('day(s)', $overdue);
    }

    public function testReturnsFalseWithoutSendingWhenRecipientOrPaymentLinkIsMissing(): void
    {
        $service = new ScheduleEmailService(clock: $this->clock);
        $orphanSchedule = $this->schedule();
        $orphanSchedule['user_id'] = 999999;
        $orphanSchedule['customer_id'] = 999999;

        self::assertFalse($service->sendPaymentLink($orphanSchedule, 'https://example.com/?order_hash=abc'));
        self::assertFalse($service->sendReminder($orphanSchedule, 'upcoming', 1));
        self::assertFalse($service->sendPaymentLink($this->schedule(), ''));
        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_mail']);
    }

    public function testPaymentLinkEmailAndHtmlTemplatesEscapeUntrustedData(): void
    {
        $service = new ScheduleEmailService(clock: $this->clock);
        $schedule = $this->schedule();
        $schedule['config'][Constants::BALANCE_ORDER_CONFIG_KEY]['source_product_title'] = 'Retreat <script>alert(1)</script>';
        $url = 'https://example.com/?fluent-cart=custom_checkout&order_hash=bal-123';

        self::assertTrue($service->sendPaymentLink($schedule, $url));

        $sent = $GLOBALS['_fchub_payment_plans_test_mail'][0];
        self::assertSame('customer@example.test', $sent['to']);
        self::assertStringContainsString('250.00 EUR', $sent['message']);
        self::assertStringContainsString('Sep 15, 2026', $sent['message']);
        self::assertStringContainsString($url, $sent['message']);

        $paymentHtml = $service->renderPaymentLinkHtml($schedule, $url);
        self::assertStringNotContainsString('<script>', $paymentHtml);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $paymentHtml);
        self::assertStringContainsString('#INV-501', $paymentHtml);
        self::assertStringContainsString('250.00 EUR', $paymentHtml);
        self::assertStringContainsString(esc_url($url), $paymentHtml);

        $reminderHtml = $service->renderReminderHtml($schedule, 'overdue', 2, $url);
        self::assertStringNotContainsString('<script>', $reminderHtml);
        self::assertStringContainsString('2 days overdue', $reminderHtml);
        self::assertStringContainsString(esc_url($url), $reminderHtml);

        self::assertTrue($service->sendBalancePaid($schedule));
        self::assertTrue($service->sendScheduleCanceled($schedule, 'Refund <script>alert(2)</script>'));
        self::assertCount(3, $GLOBALS['_fchub_payment_plans_test_mail']);
        self::assertStringContainsString('250.00 EUR', $GLOBALS['_fchub_payment_plans_test_mail'][1]['message']);
        self::assertStringContainsString('canceled', strtolower($GLOBALS['_fchub_payment_plans_test_mail'][2]['message']));

        $paidHtml = $service->renderBalancePaidHtml($schedule);
        self::assertStringNotContainsString('<script>', $paidHtml);
        self::assertStringContainsString('250.00 EUR', $paidHtml);

        $canceledHtml = $service->renderScheduleCanceledHtml($schedule, 'Refund <script>alert(2)</script>');
        self::assertStringNotContainsString('<script>', $canceledHtml);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt;', $canceledHtml);
    }

    #[RunInSeparateProcess]
    public function testDispatchesViaFluentCartEmailNotificationMailerAndRespectsDisabledSetting(): void
    {
        eval(<<<'PHP'
namespace FluentCart\App\Services\Email {
    final class EmailNotifications
    {
        /** @var array<string, array<string, mixed>> */
        public static array $notifications = [];

        public static function getNotification(string $name): ?array
        {
            return self::$notifications[$name] ?? null;
        }
    }

    final class EmailNotificationMailer
    {
        /** @var list<array{name: string, data: array<string, mixed>}> */
        public static array $sent = [];

        /** @param array<string, mixed> $data */
        public function mailByEmailName(string $name, array $data): bool
        {
            self::$sent[] = ['name' => $name, 'data' => $data];

            return true;
        }
    }
}
PHP);

        $registry = new EmailNotificationsRegistry(clock: $this->clock);
        \FluentCart\App\Services\Email\EmailNotifications::$notifications = $registry->registerNotifications([]);

        $depositOrder = new Order([
            'id' => 501,
            'invoice_no' => 'INV-501',
            'currency' => 'EUR',
            'customer' => (object) ['email' => 'customer@example.test', 'full_name' => 'Alex Buyer'],
        ]);

        $schedule = $this->schedule();
        $schedule['deposit_order_id'] = 501;
        $schedule['deposit_amount'] = 10000;
        $schedule['status'] = 'manual_required';

        $service = new ScheduleEmailService(clock: $this->clock);
        $url = 'https://example.com/?fluent-cart=custom_checkout&order_hash=bal-123';

        self::assertTrue($service->sendPaymentLink($schedule, $url));
        self::assertTrue($service->sendReminder($schedule, 'upcoming', 1));
        self::assertTrue($service->sendReminder($schedule, 'overdue', 3));
        self::assertTrue($service->sendBalancePaid($schedule));
        self::assertTrue($service->sendScheduleCanceled($schedule, 'Deposit refunded.'));

        // wp_mail fallback must not have been used when native mailer succeeded.
        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_mail']);

        $sent = \FluentCart\App\Services\Email\EmailNotificationMailer::$sent;
        self::assertCount(5, $sent);

        self::assertSame(EmailNotificationsRegistry::NOTIFICATION_PAYMENT_LINK_READY, $sent[0]['name']);
        self::assertSame('customer@example.test', $sent[0]['data']['to']);
        self::assertSame($depositOrder, $sent[0]['data']['order']);
        self::assertSame('Photography Retreat', $sent[0]['data']['payment_plan']['product_title']);
        self::assertSame('#INV-501', $sent[0]['data']['payment_plan']['order_ref']);
        self::assertSame('250.00 EUR', $sent[0]['data']['payment_plan']['balance_amount']);
        self::assertSame($url, $sent[0]['data']['payment_plan']['pay_url']);

        self::assertSame(EmailNotificationsRegistry::NOTIFICATION_BALANCE_REMINDER, $sent[1]['name']);
        self::assertSame('upcoming', $sent[1]['data']['payment_plan']['reminder_kind']);
        self::assertSame(1, $sent[1]['data']['payment_plan']['reminder_days']);

        self::assertSame(EmailNotificationsRegistry::NOTIFICATION_BALANCE_OVERDUE, $sent[2]['name']);
        self::assertSame('overdue', $sent[2]['data']['payment_plan']['reminder_kind']);
        self::assertSame(3, $sent[2]['data']['payment_plan']['reminder_days']);

        self::assertSame(EmailNotificationsRegistry::NOTIFICATION_BALANCE_PAID, $sent[3]['name']);
        self::assertSame('customer@example.test', $sent[3]['data']['to']);
        self::assertSame('250.00 EUR', $sent[3]['data']['payment_plan']['balance_amount']);

        self::assertSame(EmailNotificationsRegistry::NOTIFICATION_SCHEDULE_CANCELED, $sent[4]['name']);
        self::assertSame('customer@example.test', $sent[4]['data']['to']);
        self::assertSame('Deposit refunded.', $sent[4]['data']['payment_plan']['cancel_reason']);

        // Disabling a notification in FluentCart settings must suppress sending and return false cleanly.
        $overdueKey = EmailNotificationsRegistry::NOTIFICATION_BALANCE_OVERDUE;
        \FluentCart\App\Services\Email\EmailNotifications::$notifications[$overdueKey]['settings']['active'] = 'no';
        self::assertFalse($service->sendReminder($schedule, 'overdue', 4));
        self::assertCount(5, \FluentCart\App\Services\Email\EmailNotificationMailer::$sent);
        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_mail']);
    }

    /**
     * @return array<string, mixed>
     */
    private function schedule(): array
    {
        return [
            'id' => 11,
            'uuid' => 'sched-email-11',
            'user_id' => 401,
            'customer_id' => 301,
            'balance_amount' => 25000,
            'currency' => 'EUR',
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'config' => [
                Constants::BALANCE_ORDER_CONFIG_KEY => [
                    'source_product_title' => 'Photography Retreat',
                    'source_order_invoice_no' => 'INV-501',
                    'payable_from_gmt' => '2026-09-15 07:30:00',
                ],
            ],
        ];
    }
}
