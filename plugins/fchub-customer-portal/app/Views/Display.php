<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\Data\Money;
use FChubCustomerPortal\FluentCart\PortalFormatting;

defined('ABSPATH') || exit;

/** Escaped presentation values: callers must not escape these results again. */
final readonly class Display
{
    public function __construct(private PortalFormatting $formatting)
    {
    }

    /** Returns escaped plain text, never trusted formatter HTML. */
    public function money(Money $money): string
    {
        return esc_html($this->formatting->money($money));
    }

    /** Returns escaped date text. Unzoned API timestamps are UTC; calendar dates retain their day. */
    public function date(string $value): string
    {
        if (trim($value) === '') {
            return '—';
        }
        try {
            $calendar = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1;
            $date = new \DateTimeImmutable($value, $calendar ? wp_timezone() : new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return '—';
            }
            $formatted = wp_date((string) get_option('date_format', 'F j, Y'), $date->getTimestamp(), wp_timezone());
            return $formatted === false ? '—' : esc_html($formatted);
        } catch (\Exception) {
            return '—';
        }
    }

    /** Returns badge markup containing escaped human-readable text; do not escape the markup. */
    public function status(string $status): string
    {
        $tone = match (strtolower($status)) {
            'active', 'paid', 'completed', 'succeeded', 'licensed' => 'positive',
            'pending', 'on-hold', 'paused', 'trialing', 'intended', 'processing' => 'warning',
            'failed', 'cancelled', 'canceled', 'expired', 'revoked', 'refunded' => 'negative',
            default => 'neutral',
        };
        return '<span class="fcp-status fcp-status--' . esc_attr($tone) . '">'
            . esc_html(ucfirst(str_replace('_', ' ', $status))) . '</span>';
    }
}
