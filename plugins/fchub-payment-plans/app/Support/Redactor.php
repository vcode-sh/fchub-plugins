<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Redactor
{
    private const REDACTED = '[redacted]';

    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'authorization',
        'auth_header',
        'bearer',
        'card',
        'cookie',
        'crc',
        'gateway_payload',
        'gateway_ref',
        'headers',
        'key',
        'merchant_key',
        'nonce',
        'password',
        'payload',
        'raw',
        'raw_ref',
        'request',
        'response',
        'secret',
        'signature',
        'token',
    ];

    /**
     * @return array<string, mixed>|list<mixed>|string|int|float|bool|null
     */
    public function redact(mixed $value): array|string|int|float|bool|null
    {
        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $key => $item) {
                if (is_string($key) && $this->isSensitiveKey($key)) {
                    $redacted[$key] = self::REDACTED;
                    continue;
                }

                $redacted[$key] = $this->redact($item);
            }

            return $redacted;
        }

        if (is_object($value)) {
            return $this->redact(get_object_vars($value));
        }

        if (is_string($value)) {
            return $this->redactString($value);
        }

        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        return self::REDACTED;
    }

    public function text(mixed $value): string
    {
        $redacted = $this->redactString(is_scalar($value) ? (string) $value : '');

        return $redacted === '' ? '' : $redacted;
    }

    /**
     * @return array<string, mixed>|list<mixed>|string|int|float|bool|null
     */
    public function value(mixed $value): array|string|int|float|bool|null
    {
        return $this->redact($value);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function event(array $event): array
    {
        return [
            'id' => isset($event['id']) ? (int) $event['id'] : 0,
            'schedule_id' => isset($event['schedule_id']) ? (int) $event['schedule_id'] : null,
            'event_type' => $this->text($event['event_type'] ?? ''),
            'severity' => $this->text($event['severity'] ?? 'info'),
            'actor_type' => $this->text($event['actor_type'] ?? 'system'),
            'actor_id' => isset($event['actor_id']) ? (int) $event['actor_id'] : null,
            'message' => $this->text($event['message'] ?? ''),
            'context' => $this->redact($event['context'] ?? []),
            'created_at_gmt' => $this->text($event['created_at_gmt'] ?? ''),
        ];
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalised = strtolower(str_replace(['-', ' '], '_', $key));

        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($normalised, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function redactString(string $value): string
    {
        $value = trim(strip_tags($value));
        if ($value === '') {
            return '';
        }

        $value = preg_replace(
            '/([?&](?:token|secret|key|signature|authorization|order_hash|nonce)=)[^&\s]+/i',
            '$1' . self::REDACTED,
            $value,
        ) ?? $value;

        $value = preg_replace(
            '/\b(authorization|token|secret|api[_-]?key|signature|password)\s*[:=]\s*[^\s,;&]+/i',
            '$1=' . self::REDACTED,
            $value,
        ) ?? $value;

        return $value;
    }
}
