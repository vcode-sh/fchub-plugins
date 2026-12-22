<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FluentCart\App\Models\Order;

final class BalanceOrderIdentity
{
    /**
     * @param array<string, mixed> $schedule
     * @return array{product_title: string, item_title: string, invoice_no: string, order_uuid: string}
     */
    public function contextFromSchedule(array $schedule): array
    {
        $context = [
            'product_title' => '',
            'item_title' => '',
            'invoice_no' => '',
            'order_uuid' => '',
        ];

        $depositOrderId = (int) ($schedule['deposit_order_id'] ?? 0);
        if ($depositOrderId <= 0 || ! class_exists(Order::class)) {
            return $context;
        }

        $depositOrder = Order::find($depositOrderId);
        if (! $depositOrder instanceof Order) {
            return $context;
        }

        $context['invoice_no'] = $this->stringValue($depositOrder->invoice_no ?? '');
        $context['order_uuid'] = $this->stringValue($depositOrder->uuid ?? '');

        foreach ($depositOrder->order_items ?? [] as $item) {
            $paymentType = is_object($item) && isset($item->payment_type) ? (string) $item->payment_type : '';
            if (in_array($paymentType, ['fee', 'signup_fee'], true)) {
                continue;
            }

            $context['product_title'] = is_object($item) && isset($item->post_title)
                ? trim((string) $item->post_title)
                : '';
            $title = is_object($item) && isset($item->title) ? trim((string) $item->title) : '';
            $context['item_title'] = $title !== $context['product_title'] ? $title : '';
            break;
        }

        return $context;
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $context
     */
    public function settlementPostTitle(array $context): string
    {
        return $context['product_title'] !== ''
            ? $context['product_title']
            : 'Remaining balance payment';
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $context
     */
    public function settlementLineTitle(array $context): string
    {
        unset($context);

        return 'Remaining balance';
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $context
     */
    public function settlementInvoiceNo(array $context): string
    {
        return $context['invoice_no'] !== '' ? $context['invoice_no'] . '-BAL' : '';
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $context
     */
    public function sourceOrderReference(array $context): string
    {
        return $context['invoice_no'] !== '' ? '#' . $context['invoice_no'] : '';
    }

    /**
     * @param array{product_title: string, item_title: string, invoice_no: string, order_uuid: string} $context
     */
    public function settlementOrderNote(array $context): string
    {
        if ($context['product_title'] !== '' && $context['invoice_no'] !== '') {
            return sprintf(
                'Remaining balance for %s from order #%s.',
                $context['product_title'],
                $context['invoice_no'],
            );
        }

        if ($context['product_title'] !== '') {
            return sprintf('Remaining balance for %s.', $context['product_title']);
        }

        return 'Remaining balance payment.';
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
