<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;

final readonly class PaymentPlanSnapshotExtractor
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function fromDraftData(array $data): array
    {
        $cart = $data['cart'] ?? null;
        $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data) ? $cart->checkout_data : [];
        $snapshot = $checkoutData['fchub_payment_plan'] ?? null;

        return is_array($snapshot) ? $snapshot : $this->fromItems($data['cart_items'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    public function fromOrder(object $order): array
    {
        if (method_exists($order, 'getMeta')) {
            $snapshot = $order->getMeta(Constants::ORDER_META_SNAPSHOT, []);
            if (is_array($snapshot) && $snapshot !== []) {
                return $snapshot;
            }
        }

        return $this->fromItems($this->property($order, 'order_items'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fromItems(mixed $items): array
    {
        if (! is_iterable($items)) {
            return [];
        }

        foreach ($items as $item) {
            $snapshot = $this->fromItem($item);
            if ($snapshot !== []) {
                return $snapshot;
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function fromItem(mixed $item): array
    {
        $otherInfo = $this->arrayProperty($item, 'other_info');
        if (is_array($otherInfo['fchub_payment_plan'] ?? null)) {
            return $otherInfo['fchub_payment_plan'];
        }

        $lineMeta = $this->arrayProperty($item, 'line_meta');
        if (is_array($lineMeta['fchub_payment_plan'] ?? null)) {
            return $lineMeta['fchub_payment_plan'];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayProperty(mixed $object, string $property): array
    {
        $value = $this->property($object, $property);

        return is_array($value) ? $value : [];
    }

    private function property(mixed $object, string $property): mixed
    {
        if (is_object($object) && isset($object->{$property})) {
            return $object->{$property};
        }

        if (is_array($object) && array_key_exists($property, $object)) {
            return $object[$property];
        }

        return null;
    }
}
