<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Constants
{
    public const PLUGIN_SLUG = 'fchub-payment-plans';
    public const REST_NAMESPACE = 'fchub-payment-plans/v1';
    public const TEXT_DOMAIN = 'fchub-payment-plans';
    public const OPTION_DB_VERSION = 'fchub_payment_plans_db_version';
    public const OPTION_SETTINGS = 'fchub_payment_plans_settings';
    public const DB_VERSION = '1.1.1';
    public const TRANSIENT_ENABLED_PRODUCTS = 'fchub_pp_enabled_products';
    public const TRANSIENT_SHOP_CARD_CHOICES = 'fchub_pp_shop_card_choices';
    public const PRODUCT_META_KEY = '_fchub_payment_plan_config';
    public const PRODUCT_META_OBJECT_TYPE = 'fchub_payment_plans';
    public const ORDER_META_SCHEDULE_ID = '_fchub_payment_plan_schedule_id';
    public const ORDER_META_SNAPSHOT = '_fchub_payment_plan_snapshot';
    public const ORDER_META_ROLE = '_fchub_payment_plan_order_role';
    public const BALANCE_ORDER_META_CHECKOUT = '_fchub_payment_plan_balance_checkout';
    public const BALANCE_ORDER_CONFIG_KEY = 'balance_order';
    public const BALANCE_ORDER_SETTLEMENT_KEY = 'fchub_payment_plan_settlement';
    public const BALANCE_GUEST_TOKEN_QUERY_ARG = 'fchub_payment_plan_token';
    public const ACTION_GROUP = 'fchub-payment-plans';
    public const ACTION_PROCESS_DUE = 'fchub_payment_plans/process_due_schedule';
    public const ACTION_SEND_REMINDER = 'fchub_payment_plans/send_reminder';
    public const ACTION_PROCESS_RETRY = 'fchub_payment_plans/process_retry';
}
