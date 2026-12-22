<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

final class Constants
{
    public const TEXT_DOMAIN = 'fchub-redsys';
    public const GATEWAY_SLUG = 'redsys';
    public const SETTINGS_HANDLER = 'fluent_cart_payment_settings_redsys';

    public const SIGNATURE_VERSION = 'HMAC_SHA512_V2';
    public const QUERY_ACTION = 'fchub_redsys';
    public const ACTION_HANDOFF = 'handoff';
    public const ACTION_RETURN_KO = 'return_ko';

    public const META_ORDER_REFERENCE = 'redsys_order_reference';
    public const META_ORDER_REFERENCE_ATTEMPT = 'redsys_order_reference_attempt';
    public const META_ISSUED_ORDER_REFERENCES = 'redsys_issued_order_references';
    public const META_TRANSACTION_UUID = 'redsys_transaction_uuid';
    public const META_PAYMENT_MODE = 'redsys_payment_mode';
    public const META_MERCHANT_CODE = 'redsys_merchant_code';
    public const META_TERMINAL = 'redsys_terminal';
    public const META_SIGNATURE_KEY_FINGERPRINT = 'redsys_signature_key_fingerprint';
    public const META_HANDOFF_AT = 'redsys_handoff_at';
    public const META_HANDOFF_RENDERED_AT = 'redsys_handoff_rendered_at';
    public const META_HANDOFF_TOKEN = 'redsys_handoff_token';
    public const META_REQUEST_FINGERPRINT = 'redsys_request_fingerprint';
    public const META_RESPONSE_CODE = 'redsys_response_code';
    public const META_FAILURE_REASON = 'redsys_failure_reason';
    public const META_PENDING_RETURN_NOTICE = 'redsys_pending_return_notice';
    public const META_AUTH_CODE = 'redsys_authorisation_code';
    public const META_PAY_METHOD = 'redsys_processed_pay_method';
    public const META_STORED_CREDENTIAL = 'redsys_stored_credential';
    public const META_NOTIFICATION_RECEIVED_AT = 'redsys_notification_received_at';
    public const META_NOTIFICATION_SNAPSHOT = 'redsys_notification_snapshot';
    public const META_GATEWAY_CONTEXT = 'redsys_gateway_context';
    public const CONFIG_ORDER_REFERENCE = 'redsys_order_reference';
    public const CONFIG_ORDER_REFERENCE_ATTEMPT = 'redsys_order_reference_attempt';
    public const CONFIG_TRANSACTION_UUID = 'redsys_transaction_uuid';
    public const CONFIG_PAYMENT_MODE = 'redsys_payment_mode';
    public const CONFIG_MERCHANT_CODE = 'redsys_merchant_code';
    public const CONFIG_TERMINAL = 'redsys_terminal';
    public const CONFIG_SIGNATURE_KEY_FINGERPRINT = 'redsys_signature_key_fingerprint';
    public const CONFIG_HANDOFF_AT = 'redsys_handoff_at';
    public const CONFIG_HANDOFF_TOKEN = 'redsys_handoff_token';
    public const CONFIG_REQUEST_FINGERPRINT = 'redsys_request_fingerprint';
    public const CONFIG_STORED_CREDENTIAL = 'redsys_stored_credential';
    public const CONFIG_NOTIFICATION_RECEIVED_AT = 'redsys_notification_received_at';
    public const CONFIG_NOTIFICATION_SNAPSHOT = 'redsys_notification_snapshot';
    public const CONFIG_GATEWAY_CONTEXT = 'redsys_gateway_context';

    public const REDIRECT_TEST_URL = 'https://sis-t.redsys.es:25443/sis/realizarPago';
    public const REDIRECT_LIVE_URL = 'https://sis.redsys.es/sis/realizarPago';
    public const HANDOFF_TOKEN_TTL_SECONDS = 900;
}
