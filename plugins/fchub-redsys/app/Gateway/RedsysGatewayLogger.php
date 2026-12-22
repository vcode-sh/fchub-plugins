<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;

final class RedsysGatewayLogger
{
    private readonly RedsysDiagnosticsRedactor $redactor;

    public function __construct(?RedsysDiagnosticsRedactor $redactor = null)
    {
        $this->redactor = $redactor ?? new RedsysDiagnosticsRedactor();
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(
        string $title,
        mixed $content,
        ?object $transaction = null,
        string $status = 'error',
        array $context = []
    ): void {
        if (!function_exists('fluent_cart_add_log')) {
            return;
        }

        $orderId = $this->resolveOrderId($transaction);
        $status = trim($status) !== '' ? $status : 'error';

        fluent_cart_add_log(
            $this->redactor->redactText($title),
            $this->formatContent($content, $context),
            $status,
            [
                'module_name' => $orderId > 0 ? 'order' : 'payment',
                'module_id' => $orderId > 0 ? $orderId : null,
                'log_type' => 'payment',
            ]
        );
    }

    private function resolveOrderId(?object $transaction): int
    {
        if (!is_object($transaction)) {
            return 0;
        }

        $orderId = ObjectAccess::getInt($transaction, 'order_id');
        if ($orderId > 0) {
            return $orderId;
        }

        $order = ObjectAccess::get($transaction, 'order');

        return is_object($order) ? ObjectAccess::getInt($order, 'id') : 0;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function formatContent(mixed $content, array $context): string
    {
        $message = $this->stringify($content);
        if ($context === []) {
            return $message;
        }

        $redactedContext = $this->redactor->redact($context, 'context');
        $contextPairs = is_array($redactedContext) ? $this->flattenReadablePairs($redactedContext) : [];

        if ($contextPairs === []) {
            return $message;
        }

        $suffix = implode('; ', $contextPairs);

        if ($message === '') {
            return $suffix;
        }

        return sprintf('%s (%s)', rtrim($message), $suffix);
    }

    private function stringify(mixed $content): string
    {
        if ($content === null) {
            return '';
        }

        if (is_string($content)) {
            return trim($this->redactor->redactText($content));
        }

        if (is_bool($content)) {
            return $content ? 'true' : 'false';
        }

        if (is_scalar($content)) {
            return trim($this->redactor->redactText((string) $content));
        }

        $redacted = $this->redactor->redact($content);
        if (is_array($redacted)) {
            return implode('; ', $this->flattenReadablePairs($redacted));
        }

        return is_scalar($redacted) ? trim((string) $redacted) : '';
    }

    /**
     * @param array<mixed, mixed> $data
     * @return list<string>
     */
    private function flattenReadablePairs(array $data, string $prefix = ''): array
    {
        $pairs = [];

        foreach ($data as $key => $value) {
            $label = $this->humanizeKey(is_string($key) ? $key : (string) $key);
            $fullLabel = $prefix !== '' ? $prefix . ' ' . strtolower($label) : $label;

            if (is_array($value)) {
                foreach ($this->flattenReadablePairs($value, $fullLabel) as $nested) {
                    $pairs[] = $nested;
                }
                continue;
            }

            if ($value === null || $value === '') {
                continue;
            }

            if (is_bool($value)) {
                $formattedValue = $value ? 'yes' : 'no';
            } elseif (is_scalar($value)) {
                $formattedValue = $this->humanizeValue(is_string($key) ? $key : '', (string) $value);
            } else {
                continue;
            }

            if ($formattedValue !== '') {
                $pairs[] = sprintf('%s: %s', $fullLabel, $formattedValue);
            }
        }

        return $pairs;
    }

    private function humanizeKey(string $key): string
    {
        $normalized = trim(str_replace(['_', '-'], ' ', $key));

        return $normalized !== '' ? ucfirst($normalized) : 'Detail';
    }

    private function humanizeValue(string $key, string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if ($key === 'source') {
            return match ($value) {
                'checkout_start' => 'checkout start',
                'handoff' => 'payment redirect',
                'browser_return' => 'browser return',
                'ipn' => 'gateway notification',
                default => str_replace('_', ' ', $value),
            };
        }

        return $value;
    }
}
