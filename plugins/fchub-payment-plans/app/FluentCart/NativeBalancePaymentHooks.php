<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;

final readonly class NativeBalancePaymentHooks
{
    public function __construct(
        ScheduleRepository $schedules,
        EventRepository $events,
        private Clock $clock,
        NativeBalanceOrderFactory $orders,
        private NativeBalancePaymentLinkGuard $guard,
        private BalanceCompletionService $completion,
        private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta(),
        private CheckoutRuntimeContext $runtimeContext = new CheckoutRuntimeContext(),
    ) {
        unset($schedules, $events, $orders);
    }

    public function register(): void
    {
        add_action('fluent_cart_action_custom_checkout', [$this, 'guardCustomCheckoutLink'], 5, 1);
        add_filter('fluent_cart/checkout/validate_before_process', [$this, 'refuseClosedPlanCheckout'], 15, 1);
        add_action('fluent_cart/order_paid_done', [$this, 'handlePaidBalanceOrder'], 30, 1);
        add_action('fluent_cart/order_fully_refunded', [$this, 'handleRefundedBalanceOrder'], 20, 1);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function guardCustomCheckoutLink(array $data): void
    {
        $orderHash = is_scalar($data['order_hash'] ?? null) ? trim((string) $data['order_hash']) : '';
        $order = $this->findOrderByUuid($orderHash);
        if (! $order instanceof Order || ! $this->isBalanceOrder($order)) {
            return;
        }

        try {
            $this->guard->guardCustomCheckout($order, $this->requestContext());
        } catch (\DomainException $exception) {
            wp_die(
                esc_html($exception->getMessage()),
                esc_html__('Payment plan balance checkout blocked', 'fchub-payment-plans'),
                ['response' => 403],
            );
        }
    }

    /**
     * FluentCart accepts another payment for a canceled balance order, so a checkout left open in the customer's
     * browser has to be checked again when it is submitted.
     */
    public function refuseClosedPlanCheckout(mixed $validation): mixed
    {
        if ($validation instanceof \WP_Error) {
            return $validation;
        }

        $cart = $this->runtimeContext->currentCart();
        $orderId = is_object($cart) && is_numeric($cart->order_id ?? null) ? (int) $cart->order_id : 0;
        $order = $orderId > 0 ? Order::find($orderId) : null;
        if (! $order instanceof Order || $this->orderMeta->role($order) !== PaymentPlanOrderRole::Balance) {
            return $validation;
        }

        try {
            $this->guard->guardOpenCheckout($order);
        } catch (\DomainException $exception) {
            return new \WP_Error('fchub_payment_plan_closed', $exception->getMessage(), ['status' => 403]);
        }

        return $validation;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handlePaidBalanceOrder(array $data): void
    {
        $order = $data['order'] ?? null;
        if (! $order instanceof Order) {
            return;
        }

        $this->completion->recordPaidBalanceOrder($order, $data['transaction'] ?? null, $this->nowGmt());
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleRefundedBalanceOrder(array $data): void
    {
        $order = $data['order'] ?? null;
        if (! $order instanceof Order) {
            return;
        }

        $this->completion->recordRefundedBalanceOrder($order, $this->nowGmt());
    }

    private function isBalanceOrder(Order $order): bool
    {
        if ($this->orderMeta->role($order) === PaymentPlanOrderRole::Balance) {
            return true;
        }

        if (array_key_exists(Constants::BALANCE_ORDER_SETTLEMENT_KEY, $order->config)) {
            return true;
        }

        $checkoutMeta = $order->getMeta(Constants::BALANCE_ORDER_META_CHECKOUT, null);

        return is_array($checkoutMeta) && $checkoutMeta !== [];
    }

    private function findOrderByUuid(string $uuid): ?Order
    {
        if ($uuid === '') {
            return null;
        }

        $query = Order::query();
        $where = [$query, 'where'];
        if (! is_callable($where)) {
            return null;
        }

        $query = $where('uuid', $uuid);
        $first = [$query, 'first'];
        if (! is_callable($first)) {
            return null;
        }

        $order = $first();

        return $order instanceof Order ? $order : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestContext(): array
    {
        $userId = get_current_user_id();

        return [
            'now_gmt' => $this->nowGmt(),
            'customer_id' => $this->currentCustomerId($userId),
            'user_id' => $userId,
            'guest_token' => isset($_GET[Constants::BALANCE_GUEST_TOKEN_QUERY_ARG]) && is_scalar($_GET[Constants::BALANCE_GUEST_TOKEN_QUERY_ARG])
                ? sanitize_text_field(wp_unslash((string) $_GET[Constants::BALANCE_GUEST_TOKEN_QUERY_ARG]))
                : '',
        ];
    }

    private function currentCustomerId(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        if (class_exists(CustomerResource::class)) {
            $customer = CustomerResource::getCurrentCustomer(false);
            if (is_object($customer) && isset($customer->id) && is_numeric($customer->id)) {
                return (int) $customer->id;
            }
        }

        if (class_exists(Customer::class)) {
            $query = Customer::query();
            $where = [$query, 'where'];
            if (is_callable($where)) {
                $filtered = $where('user_id', $userId);
                $first = [$filtered, 'first'];
                if (is_callable($first)) {
                    $customer = $first();
                    if (is_object($customer) && isset($customer->id) && is_numeric($customer->id)) {
                        return (int) $customer->id;
                    }
                }
            }
        }

        return 0;
    }

    private function nowGmt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
