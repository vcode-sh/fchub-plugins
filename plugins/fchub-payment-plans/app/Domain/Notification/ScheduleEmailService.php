<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Notification;

use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\FluentCart\EmailNotificationsRegistry;
use FChubPaymentPlans\FluentCart\PaymentPlanDisplay;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FluentCart\App\Services\Payments\PaymentHelper;

final readonly class ScheduleEmailService
{
    public function __construct(
        private ?BalanceOrderLinkService $links = null,
        private BalanceOrderSchedulePolicy $policy = new BalanceOrderSchedulePolicy(),
        private Clock $clock = new Clock(),
        private MoneyFormatter $money = new MoneyFormatter(),
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function sendPaymentLink(array $schedule, string $url): bool
    {
        $email = $this->emailForSchedule($schedule);
        if ($email === '') {
            return false;
        }

        $link = $this->deliveryLink($schedule, $url);
        if ($link === '') {
            return false;
        }

        $nativeResult = $this->sendViaFluentCartNotification(
            EmailNotificationsRegistry::NOTIFICATION_PAYMENT_LINK_READY,
            $email,
            $schedule,
            $link,
        );
        if ($nativeResult !== null) {
            return $nativeResult;
        }

        if (! function_exists('wp_mail')) {
            return false;
        }

        $subject = $this->paymentLinkSubject($schedule);
        $plainText = $this->paymentLinkPlainMessage($schedule, $link);
        $htmlInner = $this->renderPaymentLinkHtml($schedule, $link);

        return $this->deliver($email, $subject, $plainText, $htmlInner, $subject);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function sendReminder(array $schedule, string $kind, int $days): bool
    {
        $email = $this->emailForSchedule($schedule);
        if ($email === '') {
            return false;
        }

        $link = $this->paymentLinkForReminder($schedule);
        $notificationName = $kind === 'overdue'
            ? EmailNotificationsRegistry::NOTIFICATION_BALANCE_OVERDUE
            : EmailNotificationsRegistry::NOTIFICATION_BALANCE_REMINDER;

        $nativeResult = $this->sendViaFluentCartNotification(
            $notificationName,
            $email,
            $schedule,
            $link,
            $kind,
            $days,
        );
        if ($nativeResult !== null) {
            return $nativeResult;
        }

        if (! function_exists('wp_mail')) {
            return false;
        }

        $subject = $this->subject($kind);
        $plainText = $this->message($schedule, $kind, $days, $link);
        $htmlInner = $this->renderReminderHtml($schedule, $kind, $days, $link);

        return $this->deliver($email, $subject, $plainText, $htmlInner, $subject);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function sendBalancePaid(array $schedule): bool
    {
        $email = $this->emailForSchedule($schedule);
        if ($email === '') {
            return false;
        }

        $nativeResult = $this->sendViaFluentCartNotification(
            EmailNotificationsRegistry::NOTIFICATION_BALANCE_PAID,
            $email,
            $schedule,
            '',
        );
        if ($nativeResult !== null) {
            return $nativeResult;
        }

        if (! function_exists('wp_mail')) {
            return false;
        }

        $subject = $this->balancePaidSubject($schedule);
        $plainText = $this->balancePaidPlainMessage($schedule);
        $htmlInner = $this->renderBalancePaidHtml($schedule);

        return $this->deliver($email, $subject, $plainText, $htmlInner, $subject);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function sendScheduleCanceled(array $schedule, string $reason = ''): bool
    {
        $email = $this->emailForSchedule($schedule);
        if ($email === '') {
            return false;
        }

        $trimmedReason = trim($reason);
        $nativeResult = $this->sendViaFluentCartNotification(
            EmailNotificationsRegistry::NOTIFICATION_SCHEDULE_CANCELED,
            $email,
            $schedule,
            '',
            cancelReason: $trimmedReason,
        );
        if ($nativeResult !== null) {
            return $nativeResult;
        }

        if (! function_exists('wp_mail')) {
            return false;
        }

        $subject = $this->scheduleCanceledSubject($schedule);
        $plainText = $this->scheduleCanceledPlainMessage($schedule, $trimmedReason);
        $htmlInner = $this->renderScheduleCanceledHtml($schedule, $trimmedReason);

        return $this->deliver($email, $subject, $plainText, $htmlInner, $subject);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function renderPaymentLinkHtml(array $schedule, string $link): string
    {
        $amount = $this->formattedAmount($schedule);
        $due = $this->formattedDueDate($schedule);
        $target = $this->targetLabel($schedule);

        $intro = $due !== ''
            ? sprintf(
                /* translators: 1: target label, 2: balance amount, 3: due date. */
                __('Your remaining balance of %2$s for %1$s is ready to pay. Payment is due by %3$s.', Constants::TEXT_DOMAIN),
                $target,
                $amount,
                $due,
            )
            : sprintf(
                /* translators: 1: target label, 2: balance amount. */
                __('Your remaining balance of %2$s for %1$s is ready to pay.', Constants::TEXT_DOMAIN),
                $target,
                $amount,
            );

        return $this->buildEmailInnerHtml(
            __('Your remaining balance is ready', Constants::TEXT_DOMAIN),
            $intro,
            $this->summaryRows($schedule, $amount, $due, ''),
            $link,
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function renderReminderHtml(array $schedule, string $kind, int $days, string $link): string
    {
        $amount = $this->formattedAmount($schedule);
        $due = $this->formattedDueDate($schedule);
        $availableOn = $link === '' ? $this->availableOnText($schedule) : '';

        $heading = $kind === 'overdue'
            ? __('Your remaining balance is overdue', Constants::TEXT_DOMAIN)
            : __('Upcoming balance payment reminder', Constants::TEXT_DOMAIN);

        return $this->buildEmailInnerHtml(
            $heading,
            $this->reminderLeadSentence($schedule, $kind, $days, $amount, $due, $availableOn),
            $this->summaryRows($schedule, $amount, $due, $availableOn),
            $link,
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function renderBalancePaidHtml(array $schedule): string
    {
        $amount = $this->formattedAmount($schedule);
        $target = $this->targetLabel($schedule);
        $intro = sprintf(
            /* translators: 1: target label, 2: remaining balance amount. */
            __('We have received your remaining balance payment of %2$s for %1$s. Your payment plan is now complete.', Constants::TEXT_DOMAIN),
            $target,
            $amount,
        );

        $rows = [];
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);
        if ($productTitle !== '') {
            $rows[] = ['label' => __('Product', Constants::TEXT_DOMAIN), 'value' => $productTitle];
        }
        if ($orderRef !== '') {
            $rows[] = ['label' => __('Original order', Constants::TEXT_DOMAIN), 'value' => $orderRef];
        }
        $rows[] = ['label' => __('Remaining balance paid', Constants::TEXT_DOMAIN), 'value' => $amount];
        $rows[] = ['label' => __('Status', Constants::TEXT_DOMAIN), 'value' => $this->display->statusLabel('paid')];

        return $this->buildEmailInnerHtml(
            __('Balance payment confirmed', Constants::TEXT_DOMAIN),
            $intro,
            $rows,
            '',
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function renderScheduleCanceledHtml(array $schedule, string $reason = ''): string
    {
        $amount = $this->formattedAmount($schedule);
        $target = $this->targetLabel($schedule);
        $trimmedReason = trim($reason);
        $intro = sprintf(
            /* translators: %s: target label. */
            __('Your payment plan schedule for %s has been canceled. No further balance payments will be collected for this schedule.', Constants::TEXT_DOMAIN),
            $target,
        );

        $rows = [];
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);
        if ($productTitle !== '') {
            $rows[] = ['label' => __('Product', Constants::TEXT_DOMAIN), 'value' => $productTitle];
        }
        if ($orderRef !== '') {
            $rows[] = ['label' => __('Original order', Constants::TEXT_DOMAIN), 'value' => $orderRef];
        }
        $rows[] = ['label' => $this->display->remainingBalanceLabel(), 'value' => $amount];
        $rows[] = ['label' => __('Status', Constants::TEXT_DOMAIN), 'value' => $this->display->statusLabel('canceled')];
        if ($trimmedReason !== '') {
            $rows[] = ['label' => __('Reason', Constants::TEXT_DOMAIN), 'value' => $trimmedReason];
        }

        return $this->buildEmailInnerHtml(
            __('Payment plan schedule canceled', Constants::TEXT_DOMAIN),
            $intro,
            $rows,
            '',
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function emailForSchedule(array $schedule): string
    {
        $userId = (int) ($schedule['user_id'] ?? 0);
        if ($userId > 0 && function_exists('get_userdata')) {
            $user = get_userdata($userId);
            $email = is_object($user) && is_scalar($user->user_email ?? null) ? trim((string) $user->user_email) : '';
            if ($email !== '' && is_email($email)) {
                return $email;
            }
        }

        $customerId = (int) ($schedule['customer_id'] ?? 0);
        if ($customerId <= 0 || ! class_exists('\\FluentCart\\App\\Models\\Customer')) {
            return '';
        }

        $query = \FluentCart\App\Models\Customer::query();
        $finder = [$query, 'find'];
        $customer = is_callable($finder) ? $finder($customerId) : null;
        $email = is_object($customer) && is_scalar($customer->email ?? null) ? trim((string) $customer->email) : '';

        return is_email($email) ? $email : '';
    }

    /**
     * Dispatches through FluentCart's native EmailNotificationMailer when available.
     * Returns null when FluentCart's email notification system is unavailable or the
     * notification is not registered so callers can fall back to Mailer / wp_mail.
     *
     * @param array<string, mixed> $schedule
     */
    private function sendViaFluentCartNotification(
        string $notificationName,
        string $email,
        array $schedule,
        string $link,
        string $reminderKind = '',
        int $reminderDays = 0,
        string $cancelReason = '',
    ): ?bool {
        $notificationsClass = '\\FluentCart\\App\\Services\\Email\\EmailNotifications';
        $mailerClass = '\\FluentCart\\App\\Services\\Email\\EmailNotificationMailer';

        if (! class_exists($notificationsClass) || ! class_exists($mailerClass)) {
            return null;
        }

        $getNotification = [$notificationsClass, 'getNotification'];
        if (! is_callable($getNotification)) {
            return null;
        }

        $notification = $getNotification($notificationName);
        if (! is_array($notification)) {
            return null;
        }

        $settings = is_array($notification['settings'] ?? null) ? $notification['settings'] : [];
        if (($settings['active'] ?? 'yes') !== 'yes') {
            return false;
        }

        $mailer = new $mailerClass();
        $dispatch = [$mailer, 'mailByEmailName'];
        if (! is_callable($dispatch)) {
            return null;
        }

        $depositOrder = $this->depositOrderForSchedule($schedule);
        $customer = $this->customerForSchedule($schedule, $depositOrder);
        $viewData = $this->buildPaymentPlanViewData(
            $schedule,
            $email,
            $link,
            $depositOrder,
            $customer,
            $reminderKind,
            $reminderDays,
            $cancelReason,
        );

        $sent = $dispatch($notificationName, [
            'to' => $email,
            'order' => $depositOrder,
            'customer' => $customer,
            'schedule' => $schedule,
            'payment_plan' => $viewData,
        ]);

        return (bool) $sent;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function depositOrderForSchedule(array $schedule): ?object
    {
        $orderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($orderId <= 0 || ! class_exists('\\FluentCart\\App\\Models\\Order')) {
            return null;
        }

        $order = \FluentCart\App\Models\Order::find($orderId);

        return is_object($order) ? $order : null;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function customerForSchedule(array $schedule, ?object $depositOrder): ?object
    {
        if ($depositOrder !== null && is_object($depositOrder->customer ?? null)) {
            return $depositOrder->customer;
        }

        $customerId = (int) ($schedule['customer_id'] ?? 0);
        if ($customerId <= 0 || ! class_exists('\\FluentCart\\App\\Models\\Customer')) {
            return null;
        }

        $query = \FluentCart\App\Models\Customer::query();
        $finder = [$query, 'find'];
        $customer = is_callable($finder) ? $finder($customerId) : null;

        return is_object($customer) ? $customer : null;
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private function buildPaymentPlanViewData(
        array $schedule,
        string $email,
        string $link,
        ?object $depositOrder,
        ?object $customer,
        string $reminderKind,
        int $reminderDays,
        string $cancelReason = '',
    ): array {
        $currency = is_scalar($schedule['currency'] ?? null) && trim((string) $schedule['currency']) !== ''
            ? strtoupper(trim((string) $schedule['currency']))
            : 'EUR';
        $depositFormatted = $this->money->formatMinor((int) ($schedule['deposit_amount'] ?? 0), $currency);
        $balanceFormatted = $this->formattedAmount($schedule);
        $dueDate = $this->formattedDueDate($schedule);
        $availableOn = $link === '' && $reminderKind !== '' ? $this->availableOnText($schedule) : '';
        $statusKey = is_scalar($schedule['status'] ?? null) && trim((string) $schedule['status']) !== ''
            ? trim((string) $schedule['status'])
            : 'pending';
        $collectionMode = is_scalar($schedule['collection_mode'] ?? null) ? trim((string) $schedule['collection_mode']) : '';
        $collectionEngine = is_scalar($schedule['collection_engine'] ?? null) ? trim((string) $schedule['collection_engine']) : '';
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $planLabel = is_scalar($config['plan_label'] ?? null) && trim((string) $config['plan_label']) !== ''
            ? trim((string) $config['plan_label'])
            : __('Payment plan', Constants::TEXT_DOMAIN);

        $summary = $dueDate !== ''
            ? sprintf(
                /* translators: 1: formatted remaining balance, 2: localized due date. */
                __('%1$s due %2$s', Constants::TEXT_DOMAIN),
                $balanceFormatted,
                $dueDate,
            )
            : $balanceFormatted;

        return [
            'plan_label' => $planLabel,
            'product_title' => $this->sourceProductTitle($schedule),
            'order_ref' => $this->sourceOrderReference($schedule),
            'deposit_amount' => $depositFormatted,
            'balance_amount' => $balanceFormatted,
            'due_date' => $dueDate,
            'status' => $this->display->statusLabel($statusKey),
            'collection_method' => $this->display->collectionLabel($collectionMode, $collectionEngine),
            'pay_url' => $link,
            'schedule_summary' => $summary,
            'recipient_email' => $email,
            'customer_name' => $this->customerNameForSchedule($schedule, $depositOrder, $customer),
            'available_on' => $availableOn,
            'reminder_kind' => $reminderKind,
            'reminder_days' => max(0, $reminderDays),
            'cancel_reason' => trim($cancelReason),
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function customerNameForSchedule(array $schedule, ?object $depositOrder, ?object $customer): string
    {
        if ($depositOrder !== null && method_exists($depositOrder, 'getBuyerName')) {
            $buyerName = $depositOrder->getBuyerName();
            if (is_scalar($buyerName) && trim((string) $buyerName) !== '') {
                return trim((string) $buyerName);
            }
        }

        if ($customer !== null) {
            foreach (['full_name', 'first_name'] as $prop) {
                if (isset($customer->{$prop}) && is_scalar($customer->{$prop}) && trim((string) $customer->{$prop}) !== '') {
                    return trim((string) $customer->{$prop});
                }
            }
        }

        $userId = (int) ($schedule['user_id'] ?? 0);
        if ($userId > 0 && function_exists('get_userdata')) {
            $user = get_userdata($userId);
            if (is_object($user) && is_scalar($user->display_name ?? null) && trim((string) $user->display_name) !== '') {
                return trim((string) $user->display_name);
            }
        }

        return '';
    }

    private function deliver(
        string $email,
        string $subject,
        string $plainText,
        string $htmlInner,
        string $preheader,
    ): bool {
        if ($this->sendViaFluentCartMailer($email, $subject, $htmlInner, $preheader)) {
            return true;
        }

        if ($this->wpMailSupportsHeaders()) {
            $fullHtml = $this->wrapFallbackHtml($htmlInner, $preheader);

            return (bool) (new \ReflectionFunction('wp_mail'))->invoke(
                $email,
                $subject,
                $fullHtml,
                ['Content-Type: text/html; charset=UTF-8'],
            );
        }

        return wp_mail($email, $subject, $plainText);
    }

    private function sendViaFluentCartMailer(
        string $email,
        string $subject,
        string $htmlInner,
        string $preheader,
    ): bool {
        if (! class_exists('\\FluentCart\\App\\Services\\Email\\Mailer')) {
            return false;
        }

        $factory = ['\\FluentCart\\App\\Services\\Email\\Mailer', 'make'];
        if (! is_callable($factory)) {
            return false;
        }

        $fullHtml = $this->wrapWithFluentCartTemplate($htmlInner, $preheader);
        $mailer = $factory($email, $subject, $fullHtml);

        if (! is_object($mailer)) {
            return false;
        }

        $setHtml = [$mailer, 'setIsHtml'];
        if (is_callable($setHtml)) {
            $setHtml(true);
        }

        $sender = [$mailer, 'send'];

        return is_callable($sender) ? (bool) $sender() : false;
    }

    private function wrapWithFluentCartTemplate(string $htmlInner, string $preheader): string
    {
        if (class_exists('\\FluentCart\\App\\App')) {
            $appMake = ['\\FluentCart\\App\\App', 'make'];
            if (is_callable($appMake)) {
                try {
                    $view = $appMake('view');
                    if (is_object($view) && is_callable([$view, 'make'])) {
                        $rendered = (string) $view->make('emails.general_template', [
                            'emailBody' => $htmlInner,
                            'preheader' => $preheader,
                            'header' => $this->storeBrandHeaderHtml(),
                            'emailFooter' => $this->fluentCartFooterHtml(),
                        ]);

                        if (trim($rendered) !== '') {
                            return $rendered;
                        }
                    }
                } catch (\Throwable) {
                    // Fall back to clean standalone HTML layout when FluentCart view container is unavailable.
                }
            }
        }

        return $this->wrapFallbackHtml($htmlInner, $preheader);
    }

    private function wrapFallbackHtml(string $htmlInner, string $preheader): string
    {
        $brandHeader = $this->storeBrandHeaderHtml();

        return '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head>'
            . '<body style="background-color:#f1f3f6;margin:0;padding:32px 12px;font-family:ui-sans-serif,system-ui,-apple-system,sans-serif;">'
            . '<div style="display:none;overflow:hidden;line-height:1px;opacity:0;max-height:0;max-width:0">'
            . esc_html($preheader)
            . '</div>'
            . $brandHeader
            . '<table align="center" width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"'
            . ' style="background-color:#ffffff;margin:0 auto;max-width:620px;border:1px solid #e5e7eb;border-radius:12px;border-collapse:separate;">'
            . '<tbody><tr><td style="padding:32px;">'
            . $htmlInner
            . '</td></tr></tbody></table></body></html>';
    }

    private function storeBrandHeaderHtml(): string
    {
        $storeName = $this->storeName();
        if ($storeName === '') {
            return '';
        }

        return '<table align="center" width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"'
            . ' style="margin:0 auto 20px;max-width:620px;border:none;">'
            . '<tbody><tr><td>'
            . '<h1 style="font-size:20px;line-height:28px;font-weight:700;letter-spacing:-0.01em;color:#111827;margin:0;">'
            . esc_html($storeName)
            . '</h1>'
            . '</td></tr></tbody></table>';
    }

    private function fluentCartFooterHtml(): string
    {
        $mailerClass = '\\FluentCart\\App\\Services\\Email\\EmailNotificationMailer';
        if (! class_exists($mailerClass)) {
            return '';
        }

        try {
            $instance = new $mailerClass();
            $getter = [$instance, 'getEmailFooter'];
            if (is_callable($getter)) {
                $footer = $getter();

                return is_string($footer) ? $footer : '';
            }
        } catch (\Throwable) {
            return '';
        }

        return '';
    }

    private function storeName(): string
    {
        $settingsClass = '\\FluentCart\\Api\\StoreSettings';
        if (class_exists($settingsClass)) {
            try {
                $settings = new $settingsClass();
                $getter = [$settings, 'get'];
                if (is_callable($getter)) {
                    $name = $getter('store_name');
                    if (is_scalar($name) && trim((string) $name) !== '') {
                        return trim((string) $name);
                    }
                }
            } catch (\Throwable) {
                // Fall through to WordPress site title.
            }
        }

        if (function_exists('get_bloginfo')) {
            $name = (new \ReflectionFunction('get_bloginfo'))->invoke('name');

            return is_scalar($name) ? trim((string) $name) : '';
        }

        return '';
    }

    /**
     * @param list<array{label: string, value: string}> $rows
     */
    private function buildEmailInnerHtml(
        string $heading,
        string $leadParagraph,
        array $rows,
        string $link,
    ): string {
        $html = '<h2 style="margin:0 0 12px;font-size:20px;line-height:28px;font-weight:700;color:#111827;">'
            . esc_html($heading)
            . '</h2>'
            . '<p style="margin:0 0 20px;font-size:15px;line-height:24px;color:#374151;">'
            . esc_html($leadParagraph)
            . '</p>';

        if ($rows !== []) {
            $html .= '<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"'
                . ' style="width:100%;margin:0 0 24px;border:1px solid #e5e7eb;border-radius:8px;border-collapse:separate;overflow:hidden;">'
                . '<tbody>';

            foreach ($rows as $index => $row) {
                $borderTop = $index > 0 ? 'border-top:1px solid #e5e7eb;' : '';
                $html .= '<tr>'
                    . '<td style="padding:10px 14px;' . $borderTop . 'font-size:13px;line-height:20px;color:#4b5563;">'
                    . esc_html($row['label'])
                    . '</td>'
                    . '<td style="padding:10px 14px;' . $borderTop . 'font-size:14px;line-height:20px;font-weight:600;color:#111827;text-align:right;">'
                    . esc_html($row['value'])
                    . '</td>'
                    . '</tr>';
            }

            $html .= '</tbody></table>';
        }

        if ($link !== '') {
            $ctaStyle = 'display:inline-block;background-color:#111827;color:#ffffff;'
                . 'padding:12px 24px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;';
            $html .= '<table align="center" width="100%" border="0" cellpadding="0" cellspacing="0"'
                . ' role="presentation" style="text-align:center;margin:0 0 16px;">'
                . '<tbody><tr><td>'
                . '<a href="' . esc_url($link) . '" target="_blank" style="' . $ctaStyle . '">'
                . esc_html($this->display->payRemainingBalanceLabel())
                . '</a>'
                . '</td></tr></tbody></table>'
                . '<p style="margin:0;font-size:12px;line-height:18px;color:#6b7280;text-align:center;word-break:break-all;">'
                . esc_html__('If the button does not work, copy and open this link:', Constants::TEXT_DOMAIN)
                . ' <a href="' . esc_url($link) . '" style="color:#374151;">' . esc_html($link) . '</a>'
                . '</p>';
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $schedule
     * @return list<array{label: string, value: string}>
     */
    private function summaryRows(array $schedule, string $amount, string $due, string $availableOn): array
    {
        $rows = [];
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);

        if ($productTitle !== '') {
            $rows[] = [
                'label' => __('Product', Constants::TEXT_DOMAIN),
                'value' => $productTitle,
            ];
        }

        if ($orderRef !== '') {
            $rows[] = [
                'label' => __('Original order', Constants::TEXT_DOMAIN),
                'value' => $orderRef,
            ];
        }

        $rows[] = [
            'label' => $this->display->remainingBalanceLabel(),
            'value' => $amount,
        ];

        if ($due !== '') {
            $rows[] = [
                'label' => __('Due date', Constants::TEXT_DOMAIN),
                'value' => $due,
            ];
        }

        if ($availableOn !== '' && $availableOn !== $due) {
            $rows[] = [
                'label' => __('Available on', Constants::TEXT_DOMAIN),
                'value' => $availableOn,
            ];
        }

        return $rows;
    }

    private function wpMailSupportsHeaders(): bool
    {
        try {
            return (new \ReflectionFunction('wp_mail'))->getNumberOfParameters() >= 4;
        } catch (\Throwable) {
            return false;
        }
    }

    private function subject(string $kind): string
    {
        return $kind === 'overdue'
            ? __('Your remaining balance is overdue', Constants::TEXT_DOMAIN)
            : __('Your remaining balance is coming up', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function paymentLinkSubject(array $schedule): string
    {
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);

        if ($productTitle !== '' && $orderRef !== '') {
            return sprintf(
                /* translators: 1: product title, 2: original order reference. */
                __('Pay the remaining balance for %1$s (%2$s)', Constants::TEXT_DOMAIN),
                $productTitle,
                $orderRef,
            );
        }

        if ($productTitle !== '') {
            return sprintf(
                /* translators: %s: source product title. */
                __('Pay the remaining balance for %s', Constants::TEXT_DOMAIN),
                $productTitle,
            );
        }

        return __('Pay your remaining balance', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function balancePaidSubject(array $schedule): string
    {
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);

        if ($productTitle !== '' && $orderRef !== '') {
            return sprintf(
                /* translators: 1: product title, 2: original order reference. */
                __('Balance paid for %1$s (%2$s)', Constants::TEXT_DOMAIN),
                $productTitle,
                $orderRef,
            );
        }

        if ($productTitle !== '') {
            return sprintf(
                /* translators: %s: source product title. */
                __('Balance paid for %s', Constants::TEXT_DOMAIN),
                $productTitle,
            );
        }

        return __('Balance payment confirmed', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function balancePaidPlainMessage(array $schedule): string
    {
        return sprintf(
            /* translators: 1: target label, 2: balance amount. */
            __('We have received your remaining balance payment of %2$s for %1$s. Your payment plan is now complete.', Constants::TEXT_DOMAIN),
            $this->targetLabel($schedule),
            $this->formattedAmount($schedule),
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function scheduleCanceledSubject(array $schedule): string
    {
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);

        if ($productTitle !== '' && $orderRef !== '') {
            return sprintf(
                /* translators: 1: product title, 2: original order reference. */
                __('Payment plan canceled for %1$s (%2$s)', Constants::TEXT_DOMAIN),
                $productTitle,
                $orderRef,
            );
        }

        if ($productTitle !== '') {
            return sprintf(
                /* translators: %s: source product title. */
                __('Payment plan canceled for %s', Constants::TEXT_DOMAIN),
                $productTitle,
            );
        }

        return __('Payment plan schedule canceled', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function scheduleCanceledPlainMessage(array $schedule, string $reason): string
    {
        $message = sprintf(
            /* translators: %s: target label. */
            __('Your payment plan schedule for %s has been canceled. No further balance payments will be collected for this schedule.', Constants::TEXT_DOMAIN),
            $this->targetLabel($schedule),
        );

        if ($reason !== '') {
            return $message . ' ' . sprintf(
                /* translators: %s: cancellation reason. */
                __('Reason: %s', Constants::TEXT_DOMAIN),
                $reason,
            );
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function paymentLinkPlainMessage(array $schedule, string $link): string
    {
        $amount = $this->formattedAmount($schedule);
        $due = $this->formattedDueDate($schedule);
        $target = $this->targetLabel($schedule);

        $intro = $due !== ''
            ? sprintf(
                /* translators: 1: target label, 2: balance amount, 3: due date. */
                __('Your remaining balance of %2$s for %1$s is ready to pay (due %3$s).', Constants::TEXT_DOMAIN),
                $target,
                $amount,
                $due,
            )
            : sprintf(
                /* translators: 1: target label, 2: balance amount. */
                __('Your remaining balance of %2$s for %1$s is ready to pay.', Constants::TEXT_DOMAIN),
                $target,
                $amount,
            );

        return $intro . ' ' . sprintf(
            /* translators: %s: native FluentCart balance payment URL. */
            __('Pay it here: %s', Constants::TEXT_DOMAIN),
            $link,
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function message(array $schedule, string $kind, int $days, string $link): string
    {
        $amount = $this->formattedAmount($schedule);
        $due = $this->formattedDueDate($schedule);
        $availableOn = $link === '' ? $this->availableOnText($schedule) : '';
        $message = $this->reminderLeadSentence($schedule, $kind, $days, $amount, $due, $availableOn);

        if ($link !== '') {
            return $message . ' ' . sprintf(
                /* translators: %s: native FluentCart balance payment URL. */
                __('Pay it here: %s', Constants::TEXT_DOMAIN),
                $link,
            );
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function reminderLeadSentence(
        array $schedule,
        string $kind,
        int $days,
        string $amount,
        string $due,
        string $availableOn,
    ): string {
        $target = $this->targetLabel($schedule);
        $daysText = $this->pluralDays($days);

        if ($kind === 'overdue') {
            return sprintf(
                /* translators: 1: target label, 2: balance amount, 3: due date, 4: localized day count (e.g. "3 days"). */
                __('The remaining balance for %1$s of %2$s was due on %3$s and is now %4$s overdue.', Constants::TEXT_DOMAIN),
                $target,
                $amount,
                $due,
                $daysText,
            );
        }

        $message = sprintf(
            /* translators: 1: target label, 2: balance amount, 3: due date, 4: localized day count (e.g. "3 days"). */
            __('The remaining balance for %1$s of %2$s is due on %3$s (in %4$s).', Constants::TEXT_DOMAIN),
            $target,
            $amount,
            $due,
            $daysText,
        );

        if ($availableOn !== '') {
            return $message . ' ' . sprintf(
                /* translators: %s: balance payment availability date. */
                __('This balance becomes payable on %s.', Constants::TEXT_DOMAIN),
                $availableOn,
            );
        }

        return $message;
    }

    private function pluralDays(int $days): string
    {
        $count = max(0, $days);

        if (function_exists('_n')) {
            $rawTemplate = (new \ReflectionFunction('_n'))->invoke('%d day', '%d days', $count, Constants::TEXT_DOMAIN);
            $template = is_string($rawTemplate) ? $rawTemplate : ($count === 1 ? '%d day' : '%d days');
        } else {
            $template = $count === 1 ? '%d day' : '%d days';
        }

        return sprintf($template, $count);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function formattedAmount(array $schedule): string
    {
        return $this->money->formatMinor(
            (int) ($schedule['balance_amount'] ?? 0),
            (string) ($schedule['currency'] ?? 'EUR'),
        );
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function formattedDueDate(array $schedule): string
    {
        $local = is_scalar($schedule['due_at_local'] ?? null) ? trim((string) $schedule['due_at_local']) : '';
        $timezone = is_scalar($schedule['due_timezone'] ?? null) ? trim((string) $schedule['due_timezone']) : '';

        if ($local !== '') {
            return $this->display->formatDueDate($local, $timezone);
        }

        $gmt = is_scalar($schedule['due_at_gmt'] ?? null) ? trim((string) $schedule['due_at_gmt']) : '';

        return $gmt !== '' ? $this->display->formatUtcDate($gmt, $timezone !== '' ? $timezone : 'UTC') : '';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function targetLabel(array $schedule): string
    {
        $productTitle = $this->sourceProductTitle($schedule);
        $orderRef = $this->sourceOrderReference($schedule);

        if ($productTitle !== '') {
            return $productTitle . ($orderRef !== '' ? ' (' . $orderRef . ')' : '');
        }

        return $orderRef !== '' ? $orderRef : __('your original order', Constants::TEXT_DOMAIN);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function paymentLinkForReminder(array $schedule): string
    {
        if (! $this->policy->isPayable($schedule, $this->nowGmt())) {
            return '';
        }

        $baseUrl = $this->basePaymentLink($schedule);
        if ($baseUrl === '') {
            return '';
        }

        return $this->deliveryLink($schedule, $baseUrl);
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function basePaymentLink(array $schedule): string
    {
        if ($this->links instanceof BalanceOrderLinkService) {
            return $this->links->paymentLink($schedule);
        }

        $orderId = (int) ($schedule['balance_order_id'] ?? 0);
        if ($orderId <= 0 || ! class_exists('\\FluentCart\\App\\Models\\Order')) {
            return '';
        }

        $order = \FluentCart\App\Models\Order::find($orderId);

        return $order ? PaymentHelper::getCustomPaymentLink((string) $order->uuid) : '';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function deliveryLink(array $schedule, string $url): string
    {
        return $this->links instanceof BalanceOrderLinkService ? $this->links->withGuestToken($url, $schedule) : $url;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function availableOnText(array $schedule): string
    {
        $resolved = $this->policy->resolveForSchedule($schedule);
        $payableFromGmt = (string) ($resolved['payable_from_gmt'] ?? '');
        $timezone = (string) ($schedule['due_timezone'] ?? 'UTC');

        return $this->display->formatUtcDate($payableFromGmt, $timezone);
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function sourceProductTitle(array $schedule): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];
        $title = $balanceOrder['source_product_title'] ?? '';

        return is_scalar($title) ? trim((string) $title) : '';
    }

    /**
     * @param array<string, mixed> $schedule
     */
    private function sourceOrderReference(array $schedule): string
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];
        $invoice = $balanceOrder['source_order_invoice_no'] ?? '';

        if (! is_scalar($invoice) || trim((string) $invoice) === '') {
            return '';
        }

        $invoice = trim((string) $invoice);

        return str_starts_with($invoice, '#') ? $invoice : '#' . $invoice;
    }
}
