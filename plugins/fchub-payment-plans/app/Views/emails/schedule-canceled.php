<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Customer email template: Payment plan schedule canceled.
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
$status = is_scalar($plan['status'] ?? null) ? trim((string) $plan['status']) : '';
$cancelReason = is_scalar($plan['cancel_reason'] ?? null) ? trim((string) $plan['cancel_reason']) : '';

$target = $productTitle !== ''
    ? $productTitle . ($orderRef !== '' ? ' (' . $orderRef . ')' : '')
    : ($orderRef !== '' ? $orderRef : __('your original order', 'fchub-payment-plans'));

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
if ($status !== '') {
    $rows[] = ['label' => __('Status', 'fchub-payment-plans'), 'value' => $status];
}
if ($cancelReason !== '') {
    $rows[] = ['label' => __('Reason', 'fchub-payment-plans'), 'value' => $cancelReason];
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
    <p><?php
        echo esc_html(sprintf(
            /* translators: %s: product/order target. */
            __('Your payment plan schedule for %s has been canceled. No further balance payments will be collected for this schedule.', 'fchub-payment-plans'),
            $target,
        ));
        ?></p>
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
