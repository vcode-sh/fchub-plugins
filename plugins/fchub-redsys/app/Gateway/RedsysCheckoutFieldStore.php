<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;

final class RedsysCheckoutFieldStore
{
    /**
     * @param array<string, mixed> $updates
     */
    public function persistTransactionMeta(object $transaction, array $updates): void
    {
        $this->persistFieldValues($transaction, 'meta', $updates);
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function persistOrderConfig(object $order, array $updates): void
    {
        $this->persistFieldValues($order, 'config', $updates);
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function syncTransactionMeta(object $transaction, array $updates): void
    {
        $this->syncFieldValues($transaction, 'meta', $updates);
    }

    /**
     * @param array<string, mixed> $updates
     */
    public function syncOrderConfig(object $order, array $updates): void
    {
        $this->syncFieldValues($order, 'config', $updates);
    }

    /**
     * @param array<string, mixed> $updates
     */
    private function persistFieldValues(object $record, string $field, array $updates): void
    {
        $values = ObjectAccess::getArray($record, $field);

        foreach ($updates as $key => $value) {
            $values[$key] = $value;
        }

        ObjectAccess::setArray($record, $field, $values);
        $this->save($record);
    }

    /**
     * @param array<string, mixed> $updates
     */
    private function syncFieldValues(object $record, string $field, array $updates): void
    {
        $values = ObjectAccess::getArray($record, $field);
        $shouldSave = false;

        foreach ($updates as $key => $value) {
            if (($values[$key] ?? null) === $value) {
                continue;
            }

            $values[$key] = $value;
            $shouldSave = true;
        }

        if (!$shouldSave) {
            return;
        }

        ObjectAccess::setArray($record, $field, $values);
        $this->save($record);
    }

    private function save(object $record): void
    {
        if (method_exists($record, 'save')) {
            $record->save();
        }
    }
}
