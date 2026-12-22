<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use Closure;
use FChubRedsys\Support\ObjectAccess;

final class RedsysDiagnosticsEventStore
{
    private const LAST_ERROR_OPTION = 'fchub_redsys_diagnostics_last_error';

    private const LAST_NOTIFICATION_OPTION = 'fchub_redsys_diagnostics_last_notification';

    /** @var list<string> */
    private const RESERVED_EVENT_KEYS = [
        'type',
        'title',
        'message',
        'status',
        'code',
        'source',
        'details',
        'recorded_at',
        'order_id',
        'transaction_uuid',
    ];

    private readonly RedsysDiagnosticsRedactor $redactor;

    /** @var Closure(): string */
    private readonly Closure $clock;

    public function __construct(
        ?RedsysDiagnosticsRedactor $redactor = null,
        ?callable $clock = null
    ) {
        $this->redactor = $redactor ?? new RedsysDiagnosticsRedactor();
        $this->clock = $clock instanceof Closure
            ? $clock
            : Closure::fromCallable($clock ?? static fn (): string => gmdate(DATE_ATOM));
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function storeLastError(
        string $title,
        string $message,
        array $event = [],
        ?object $transaction = null
    ): array {
        return $this->store(
            self::LAST_ERROR_OPTION,
            'error',
            $title,
            $message,
            $event,
            $transaction
        );
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function storeLastNotification(
        string $title,
        string $message,
        array $event = [],
        ?object $transaction = null
    ): array {
        return $this->store(
            self::LAST_NOTIFICATION_OPTION,
            'received',
            $title,
            $message,
            $event,
            $transaction
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastError(): ?array
    {
        return $this->read(self::LAST_ERROR_OPTION);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastNotification(): ?array
    {
        return $this->read(self::LAST_NOTIFICATION_OPTION);
    }

    public function clearLastError(): void
    {
        delete_option(self::LAST_ERROR_OPTION);
    }

    public function clearLastNotification(): void
    {
        delete_option(self::LAST_NOTIFICATION_OPTION);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function store(
        string $optionName,
        string $defaultStatus,
        string $title,
        string $message,
        array $event,
        ?object $transaction
    ): array {
        $record = [
            'title' => $this->redactor->redactText($title),
            'message' => $this->redactor->redactText($message),
            'status' => $this->normaliseString($event['status'] ?? $defaultStatus, $defaultStatus),
            'recorded_at' => $this->currentTimestamp(),
        ];

        $code = $this->normaliseString($event['code'] ?? '', '');
        if ($code !== '') {
            $record['code'] = $code;
        }

        $source = $this->normaliseString($event['source'] ?? '', '');
        if ($source !== '') {
            $record['source'] = $source;
        }

        $details = $event['details'] ?? null;
        if (is_array($details) && $details !== []) {
            $record['details'] = $this->redactor->redact($details, 'details');
        }

        foreach ($event as $key => $value) {
            if (!is_string($key) || in_array($key, self::RESERVED_EVENT_KEYS, true) || $value === null) {
                continue;
            }

            $record[$key] = $this->redactor->redact($value, $key);
        }

        if ($transaction !== null) {
            $orderId = ObjectAccess::getInt($transaction, 'order_id');
            $transactionUuid = ObjectAccess::getString($transaction, 'uuid');

            if ($orderId > 0) {
                $record['order_id'] = $orderId;
            }

            if ($transactionUuid !== '') {
                $record['transaction_uuid'] = $transactionUuid;
            }
        }

        update_option($optionName, $record, false);

        return $record;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(string $optionName): ?array
    {
        $value = get_option($optionName, null);

        return is_array($value) ? $value : null;
    }

    private function currentTimestamp(): string
    {
        $clock = $this->clock;

        return (string) $clock();
    }

    private function normaliseString(mixed $value, string $default): string
    {
        $string = trim((string) $value);
        if ($string === '') {
            return $default;
        }

        return $this->redactor->redactText($string);
    }
}
