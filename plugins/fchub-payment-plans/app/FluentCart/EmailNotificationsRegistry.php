<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use DateTimeZone;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;

/**
 * Registers payment plan customer email notifications, template path resolution,
 * and preview sample payloads with FluentCart's native email notification system.
 */
final readonly class EmailNotificationsRegistry
{
    public const NOTIFICATION_PAYMENT_LINK_READY = 'fchub_pp_payment_link_ready';
    public const NOTIFICATION_BALANCE_REMINDER = 'fchub_pp_balance_reminder';
    public const NOTIFICATION_BALANCE_OVERDUE = 'fchub_pp_balance_overdue';
    public const NOTIFICATION_BALANCE_PAID = 'fchub_pp_balance_paid';
    public const NOTIFICATION_SCHEDULE_CANCELED = 'fchub_pp_schedule_canceled';

    public const TEMPLATE_PAYMENT_LINK_READY = 'fchub-payment-plans/payment-link-ready';
    public const TEMPLATE_BALANCE_REMINDER = 'fchub-payment-plans/balance-reminder';
    public const TEMPLATE_BALANCE_OVERDUE = 'fchub-payment-plans/balance-overdue';
    public const TEMPLATE_BALANCE_PAID = 'fchub-payment-plans/balance-paid';
    public const TEMPLATE_SCHEDULE_CANCELED = 'fchub-payment-plans/schedule-canceled';

    /** @var array<string, string> */
    private const TEMPLATE_FILES = [
        self::TEMPLATE_PAYMENT_LINK_READY => 'app/Views/emails/payment-link-ready.php',
        self::TEMPLATE_BALANCE_REMINDER => 'app/Views/emails/balance-reminder.php',
        self::TEMPLATE_BALANCE_OVERDUE => 'app/Views/emails/balance-overdue.php',
        self::TEMPLATE_BALANCE_PAID => 'app/Views/emails/balance-paid.php',
        self::TEMPLATE_SCHEDULE_CANCELED => 'app/Views/emails/schedule-canceled.php',
    ];

    public function __construct(
        private MoneyFormatter $money = new MoneyFormatter(),
        private Clock $clock = new Clock(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/email_notifications', [$this, 'registerNotifications']);
        add_filter('fluent_cart/email/template_view_path', [$this, 'resolveTemplateViewPath'], 10, 2);
        add_filter('fluent_cart/email/preview_data', [$this, 'injectPreviewData'], 10, 2);
    }

    /**
     * @param mixed $notifications
     * @return array<string, mixed>
     */
    public function registerNotifications(mixed $notifications): array
    {
        $items = is_array($notifications) ? $notifications : [];
        $groupLabel = __('Payment Plans', Constants::TEXT_DOMAIN);

        $items[self::NOTIFICATION_PAYMENT_LINK_READY] = [
            'event' => self::NOTIFICATION_PAYMENT_LINK_READY,
            'group' => 'payment_plans',
            'group_label' => $groupLabel,
            'title' => __('Balance payment link ready', Constants::TEXT_DOMAIN),
            'description' => __('Sent to the customer when their remaining balance payment link is ready to pay.', Constants::TEXT_DOMAIN),
            'recipient' => 'customer',
            'to' => '{{payment_plan.recipient_email}}',
            'smartcode_groups' => [],
            'template_path' => self::TEMPLATE_PAYMENT_LINK_READY,
            'is_async' => false,
            'pre_header' => __('Your remaining balance payment link is ready.', Constants::TEXT_DOMAIN),
            'settings' => [
                'active' => 'yes',
                'subject' => __('Pay the remaining balance for {{payment_plan.product_title}} ({{payment_plan.order_ref}})', Constants::TEXT_DOMAIN),
                'is_default_body' => 'yes',
                'email_body' => '',
                'attach_pdf_template' => '',
            ],
        ];

        $items[self::NOTIFICATION_BALANCE_REMINDER] = [
            'event' => self::NOTIFICATION_BALANCE_REMINDER,
            'group' => 'payment_plans',
            'group_label' => $groupLabel,
            'title' => __('Upcoming balance reminder', Constants::TEXT_DOMAIN),
            'description' => __('Sent to the customer ahead of their scheduled remaining balance due date.', Constants::TEXT_DOMAIN),
            'recipient' => 'customer',
            'to' => '{{payment_plan.recipient_email}}',
            'smartcode_groups' => [],
            'template_path' => self::TEMPLATE_BALANCE_REMINDER,
            'is_async' => false,
            'pre_header' => __('A friendly reminder that your remaining balance is coming up.', Constants::TEXT_DOMAIN),
            'settings' => [
                'active' => 'yes',
                'subject' => __('Reminder: remaining balance due {{payment_plan.due_date}}', Constants::TEXT_DOMAIN),
                'is_default_body' => 'yes',
                'email_body' => '',
                'attach_pdf_template' => '',
            ],
        ];

        $items[self::NOTIFICATION_BALANCE_OVERDUE] = [
            'event' => self::NOTIFICATION_BALANCE_OVERDUE,
            'group' => 'payment_plans',
            'group_label' => $groupLabel,
            'title' => __('Overdue balance notice', Constants::TEXT_DOMAIN),
            'description' => __('Sent to the customer when their remaining balance is past its due date.', Constants::TEXT_DOMAIN),
            'recipient' => 'customer',
            'to' => '{{payment_plan.recipient_email}}',
            'smartcode_groups' => [],
            'template_path' => self::TEMPLATE_BALANCE_OVERDUE,
            'is_async' => false,
            'pre_header' => __('Your remaining balance is past due. Pay now to keep your booking on track.', Constants::TEXT_DOMAIN),
            'settings' => [
                'active' => 'yes',
                'subject' => __('Overdue: remaining balance for {{payment_plan.product_title}}', Constants::TEXT_DOMAIN),
                'is_default_body' => 'yes',
                'email_body' => '',
                'attach_pdf_template' => '',
            ],
        ];

        $items[self::NOTIFICATION_BALANCE_PAID] = [
            'event' => self::NOTIFICATION_BALANCE_PAID,
            'group' => 'payment_plans',
            'group_label' => $groupLabel,
            'title' => __('Balance payment confirmed', Constants::TEXT_DOMAIN),
            'description' => __(
                'Sent to the customer when their remaining balance payment is confirmed and the payment plan is complete.',
                Constants::TEXT_DOMAIN,
            ),
            'recipient' => 'customer',
            'to' => '{{payment_plan.recipient_email}}',
            'smartcode_groups' => [],
            'template_path' => self::TEMPLATE_BALANCE_PAID,
            'is_async' => false,
            'pre_header' => __('Your remaining balance has been paid and your payment plan is complete.', Constants::TEXT_DOMAIN),
            'settings' => [
                'active' => 'yes',
                'subject' => __('Balance paid for {{payment_plan.product_title}} ({{payment_plan.order_ref}})', Constants::TEXT_DOMAIN),
                'is_default_body' => 'yes',
                'email_body' => '',
                'attach_pdf_template' => '',
            ],
        ];

        $items[self::NOTIFICATION_SCHEDULE_CANCELED] = [
            'event' => self::NOTIFICATION_SCHEDULE_CANCELED,
            'group' => 'payment_plans',
            'group_label' => $groupLabel,
            'title' => __('Payment plan schedule canceled', Constants::TEXT_DOMAIN),
            'description' => __(
                'Sent to the customer when their payment plan schedule is canceled before the remaining balance is paid.',
                Constants::TEXT_DOMAIN,
            ),
            'recipient' => 'customer',
            'to' => '{{payment_plan.recipient_email}}',
            'smartcode_groups' => [],
            'template_path' => self::TEMPLATE_SCHEDULE_CANCELED,
            'is_async' => false,
            'pre_header' => __('Your payment plan schedule has been canceled.', Constants::TEXT_DOMAIN),
            'settings' => [
                'active' => 'yes',
                'subject' => __('Payment plan canceled for {{payment_plan.product_title}} ({{payment_plan.order_ref}})', Constants::TEXT_DOMAIN),
                'is_default_body' => 'yes',
                'email_body' => '',
                'attach_pdf_template' => '',
            ],
        ];

        return $items;
    }

    /**
     * @param mixed $viewPath
     * @param mixed $context
     */
    public function resolveTemplateViewPath(mixed $viewPath, mixed $context = []): mixed
    {
        $templatePath = is_array($context) && is_string($context['template_path'] ?? null)
            ? $context['template_path']
            : '';

        if ($templatePath === '' || ! isset(self::TEMPLATE_FILES[$templatePath])) {
            return $viewPath;
        }

        return FCHUB_PAYMENT_PLANS_PATH . self::TEMPLATE_FILES[$templatePath];
    }

    /**
     * @param mixed $data
     * @param mixed $context
     * @return array<string, mixed>
     */
    public function injectPreviewData(mixed $data, mixed $context = []): array
    {
        $previewData = is_array($data) ? $data : [];
        $template = is_array($context) && is_string($context['template'] ?? null)
            ? $context['template']
            : '';

        if ($template === '' || ! isset(self::TEMPLATE_FILES[$template])) {
            return $previewData;
        }

        $dueDateObj = $this->clock->now()
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('+1 month');
        $dueGmt = $dueDateObj->format('Y-m-d 12:00:00');
        $dueFormatted = $this->display->formatDueDate($dueGmt, 'UTC');

        $currency = 'EUR';
        $depositFormatted = $this->money->formatMinor(20000, $currency);
        $balanceFormatted = $this->money->formatMinor(80000, $currency);
        $payUrl = in_array($template, [self::TEMPLATE_BALANCE_PAID, self::TEMPLATE_SCHEDULE_CANCELED], true)
            ? ''
            : $this->samplePayUrl();
        $customerName = $this->previewCustomerName($previewData);
        $recipientEmail = $this->previewRecipientEmail($previewData);

        $statusKey = match ($template) {
            self::TEMPLATE_BALANCE_OVERDUE => 'overdue',
            self::TEMPLATE_BALANCE_REMINDER => 'pending',
            self::TEMPLATE_BALANCE_PAID => 'paid',
            self::TEMPLATE_SCHEDULE_CANCELED => 'canceled',
            default => 'manual_required',
        };

        $reminderKind = $template === self::TEMPLATE_BALANCE_OVERDUE ? 'overdue' : 'upcoming';
        $reminderDays = 3;
        $cancelReason = $template === self::TEMPLATE_SCHEDULE_CANCELED
            ? __('Deposit order canceled before balance completion.', Constants::TEXT_DOMAIN)
            : '';

        $previewData['schedule'] = [
            'id' => 1042,
            'uuid' => 'sample-payment-plan-schedule',
            'status' => $statusKey,
            'deposit_order_id' => 1042,
            'balance_order_id' => 1043,
            'currency' => $currency,
            'deposit_amount' => 20000,
            'balance_amount' => 80000,
            'due_at_gmt' => $dueGmt,
            'due_at_local' => $dueGmt,
            'due_timezone' => 'UTC',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'plan_label' => __('Deposit Plan', Constants::TEXT_DOMAIN),
                Constants::BALANCE_ORDER_CONFIG_KEY => [
                    'source_product_title' => 'Sample product',
                    'source_order_invoice_no' => 'INV-1042',
                ],
            ],
        ];

        $previewData['payment_plan'] = [
            'plan_label' => __('Deposit Plan', Constants::TEXT_DOMAIN),
            'product_title' => 'Sample product',
            'order_ref' => '#INV-1042',
            'deposit_amount' => $depositFormatted,
            'balance_amount' => $balanceFormatted,
            'due_date' => $dueFormatted,
            'status' => $this->display->statusLabel($statusKey),
            'collection_method' => $this->display->collectionLabel('manual_only', 'native_payment_link'),
            'pay_url' => $payUrl,
            'schedule_summary' => sprintf(
                /* translators: 1: formatted balance amount, 2: formatted due date. */
                __('%1$s due %2$s', Constants::TEXT_DOMAIN),
                $balanceFormatted,
                $dueFormatted,
            ),
            'recipient_email' => $recipientEmail,
            'customer_name' => $customerName,
            'available_on' => '',
            'reminder_kind' => $reminderKind,
            'reminder_days' => $reminderDays,
            'cancel_reason' => $cancelReason,
        ];

        return $previewData;
    }

    private function samplePayUrl(): string
    {
        if (function_exists('home_url')) {
            $url = home_url('/?fluent-cart=custom_checkout&order_hash=sample-balance-preview');
            if (trim($url) !== '') {
                return $url;
            }
        }

        return 'https://example.com/?fluent-cart=custom_checkout&order_hash=sample-balance-preview';
    }

    /**
     * @param array<string, mixed> $previewData
     */
    private function previewCustomerName(array $previewData): string
    {
        $order = $previewData['order'] ?? null;
        if (is_object($order) && method_exists($order, 'getBuyerName')) {
            $name = $order->getBuyerName();
            if (is_scalar($name) && trim((string) $name) !== '') {
                return trim((string) $name);
            }
        }

        $customer = $previewData['customer'] ?? null;
        if (is_object($customer)) {
            $fullName = is_scalar($customer->full_name ?? null) ? trim((string) $customer->full_name) : '';
            if ($fullName !== '') {
                return $fullName;
            }
        }

        return __('Customer', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $previewData
     */
    private function previewRecipientEmail(array $previewData): string
    {
        $customer = $previewData['customer'] ?? null;
        if (is_object($customer) && is_scalar($customer->email ?? null)) {
            $email = trim((string) $customer->email);
            if ($email !== '') {
                return $email;
            }
        }

        return 'customer@example.com';
    }
}
