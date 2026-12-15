<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

defined('ABSPATH') || exit;

final readonly class MessageView
{
    public static function notFound(): string
    {
        return '<section class="fcp-message">' . Parts::heading(__('Not found', 'fchub-customer-portal'))
            . '<p>' . esc_html__('This item is unavailable or does not belong to your account.', 'fchub-customer-portal') . '</p></section>';
    }

    public static function error(): string
    {
        return '<section class="fcp-message">' . Parts::heading(__('Unable to load your account', 'fchub-customer-portal'))
            . '<p>' . esc_html__('Please try again in a moment.', 'fchub-customer-portal') . '</p></section>';
    }
}
