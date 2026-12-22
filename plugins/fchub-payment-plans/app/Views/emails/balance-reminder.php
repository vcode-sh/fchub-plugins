<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Customer email template: Upcoming balance reminder.
 *
 * @var array<string, mixed> $payment_plan
 * @var object|null $order
 */
$plan = isset($payment_plan) && is_array($payment_plan) ? $payment_plan : [];
$customerName = is_scalar($plan['customer_name'] ?? null) ? trim((string) $plan['customer_name']) : '';
if ($customerName === '' && isset($order) && is_object($order) && method_exists($order, 'getBuyerName')) {
    $buyerName = $order->getBuyerName();
    $customerName = is_scalar($buyerName) ? trim((string) $buyerName) : '';
}

$productTitle = is_scalar($plan['product_title'] ?? null) ? trim((string) $plan['product_title']) : '';
$orderRef = is_scalar($plan['order_ref'] ?? null) ? trim((string) $plan['order_ref']) : '';
$balanceAmount = is_scalar($plan['balance_amount'] ?? null) ? trim((string) $plan['balance_amount']) : '';
$dueDate = is_scalar($plan['due_date'] ?? null) ? trim((string) $plan['due_date']) : '';
$availableOn = is_scalar($plan['available_on'] ?? null) ? trim((string) $plan['available_on']) : '';
$payUrl = is_scalar($plan['pay_url'] ?? null) ? trim((string) $plan['pay_url']) : '';
$days = is_numeric($plan['reminder_days'] ?? null) ? max(0, (int) $plan['reminder_days']) : 0;

$target = $productTitle !== ''
    ? $productTitle . ($orderRef !== '' ? ' (' . $orderRef . ')' : '')
    : ($orderRef !== '' ? $orderRef : __('your original order', 'fchub-payment-plans'));

if (function_exists('_n')) {
    $rawDaysTemplate = (new \ReflectionFunction('_n'))->invoke('%d day', '%d days', $days, 'fchub-payment-plans');
    $daysTemplate = is_string($rawDaysTemplate) ? $rawDaysTemplate : ($days === 1 ? '%d day' : '%d days');
} else {
    $daysTemplate = $days === 1 ? '%d day' : '%d days';
}
$daysText = sprintf($daysTemplate, $days);

$lead = $days > 0
    ? sprintf(
        /* translators: 1: product/order target, 2: remaining balance amount, 3: due date, 4: localized day count. */
        __('The remaining balance for %1$s of %2$s is due on %3$s (in %4$s).', 'fchub-payment-plans'),
        $target,
        $balanceAmount,
        $dueDate,
        $daysText,
    )
    : sprintf(
        /* translators: 1: product/order target, 2: remaining balance amount, 3: due date. */
        __('The remaining balance for %1$s of %2$s is due on %3$s.', 'fchub-payment-plans'),
        $target,
        $balanceAmount,
        $dueDate,
    );

if ($payUrl === '' && $availableOn !== '') {
    $lead .= ' ' . sprintf(
        /* translators: %s: balance payment availability date. */
        __('This balance becomes payable on %s.', 'fchub-payment-plans'),
        $availableOn,
    );
}

$rows = [];
if ($productTitle !== '') {
    $rows[] = ['label' => __('Product', 'fchub-payment-plans'), 'value' => $productTitle];
}
if ($orderRef !== '') {
    $rows[] = ['label' => __('Original order', 'fchub-payment-plans'), 'value' => $orderRef];
}
if ($balanceAmount !== '') {
    $rows[] = ['label' => __('Remaining balance', 'fchub-payment-plans'), 'value' => $balanceAmount];
}
if ($dueDate !== '') {
    $rows[] = ['label' => __('Due date', 'fchub-payment-plans'), 'value' => $dueDate];
}
if ($payUrl === '' && $availableOn !== '' && $availableOn !== $dueDate) {
    $rows[] = ['label' => __('Available on', 'fchub-payment-plans'), 'value' => $availableOn];
}
?>
<div class="space_bottom_30">
    <p class="fct-email-greeting"><?php
        echo esc_html($customerName !== ''
            ? sprintf(
                /* translators: %s: customer name. */
                __('Hello %s,', 'fchub-payment-plans'),
                $customerName,
            )
            : __('Hello,', 'fchub-payment-plans'));
        ?></p>
    <p><?php echo esc_html($lead); ?></p>
</div>

<?php if ($rows !== []) : ?>
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"
       style="width:100%;margin:0 0 24px;border:1px solid #e5e7eb;border-radius:8px;border-collapse:separate;overflow:hidden;">
    <tbody>
    <?php foreach ($rows as $index => $row) : ?>
        <?php $borderTop = $index > 0 ? 'border-top:1px solid #e5e7eb;' : ''; ?>
        <tr>
            <td style="padding:10px 14px;<?php echo esc_attr($borderTop); ?>font-size:13px;line-height:20px;color:#4b5563;">
                <?php echo esc_html($row['label']); ?>
            </td>
            <td style="padding:10px 14px;<?php echo esc_attr($borderTop); ?>font-size:14px;line-height:20px;font-weight:600;color:#111827;text-align:right;">
                <?php echo esc_html($row['value']); ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if ($payUrl !== '') : ?>
<table align="center" width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation"
       style="text-align:center;margin:0 0 16px;">
    <tbody>
    <tr>
        <td>
            <a href="<?php echo esc_url($payUrl); ?>" target="_blank"
               style="display:inline-block;background-color:#111827;color:#ffffff;padding:12px 24px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;">
                <?php esc_html_e('Pay remaining balance', 'fchub-payment-plans'); ?>
            </a>
        </td>
    </tr>
    </tbody>
</table>
<p style="margin:0;font-size:12px;line-height:18px;color:#6b7280;text-align:center;word-break:break-all;">
    <?php esc_html_e('If the button does not work, copy and open this link:', 'fchub-payment-plans'); ?>
    <a href="<?php echo esc_url($payUrl); ?>" style="color:#374151;"><?php echo esc_html($payUrl); ?></a>
</p>
<?php endif; ?>
