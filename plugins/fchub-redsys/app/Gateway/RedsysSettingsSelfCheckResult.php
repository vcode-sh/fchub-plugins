<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysSettingsSelfCheckResult
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_ERROR = 'error';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * @param list<array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }> $checks
     */
    public function __construct(
        private readonly string $mode,
        private readonly string $callbackUrl,
        private readonly array $checks
    ) {
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getCallbackUrl(): string
    {
        return $this->callbackUrl;
    }

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     status: string,
     *     message: string,
     *     context: array<string, mixed>
     * }>
     */
    public function getChecks(): array
    {
        return $this->checks;
    }

    public function hasErrors(): bool
    {
        return $this->hasStatus(self::STATUS_ERROR);
    }

    public function hasWarnings(): bool
    {
        return $this->hasStatus(self::STATUS_WARNING);
    }

    /**
     * @return list<string>
     */
    public function getMissingCredentialFields(): array
    {
        $fields = [];

        foreach ($this->checks as $check) {
            if ($check['status'] !== self::STATUS_ERROR) {
                continue;
            }

            $settingKey = $check['context']['setting_key'] ?? null;
            $isMissing = $check['context']['missing'] ?? false;

            if ($isMissing !== true || !is_string($settingKey) || $settingKey === '') {
                continue;
            }

            $fields[] = $settingKey;
        }

        return array_values(array_unique($fields));
    }

    /**
     * @return array{
     *     mode: string,
     *     callback_url: string,
     *     has_errors: bool,
     *     has_warnings: bool,
     *     missing_fields: list<string>,
     *     checks: list<array{
     *         key: string,
     *         label: string,
     *         status: string,
     *         message: string,
     *         context: array<string, mixed>
     *     }>
     * }
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode,
            'callback_url' => $this->callbackUrl,
            'has_errors' => $this->hasErrors(),
            'has_warnings' => $this->hasWarnings(),
            'missing_fields' => $this->getMissingCredentialFields(),
            'checks' => $this->checks,
        ];
    }

    /**
     * @return array{
     *     status: 'success'|'failed',
     *     message: string,
     *     details: array{
     *         mode: string,
     *         callback_url: string,
     *         has_errors: bool,
     *         has_warnings: bool,
     *         missing_fields: list<string>,
     *         checks: list<array{
     *             key: string,
     *             label: string,
     *             status: string,
     *             message: string,
     *             context: array<string, mixed>
     *         }>
     *     }
     * }
     */
    public function toValidationResponse(): array
    {
        return [
            'status' => $this->hasErrors() ? 'failed' : 'success',
            'message' => $this->buildSummaryMessage(),
            'details' => $this->toArray(),
        ];
    }

    private function hasStatus(string $status): bool
    {
        foreach ($this->checks as $check) {
            if ($check['status'] === $status) {
                return true;
            }
        }

        return false;
    }

    private function buildSummaryMessage(): string
    {
        $mode = $this->mode;

        if ($this->hasErrors()) {
            return sprintf(
                'Redsys %s settings failed validation: %s',
                $mode,
                implode(' ', $this->messagesForStatus(self::STATUS_ERROR))
            );
        }

        if ($this->hasWarnings()) {
            return sprintf(
                'Redsys %s settings validated with warnings: %s',
                $mode,
                implode(' ', $this->messagesForStatus(self::STATUS_WARNING))
            );
        }

        return sprintf('Redsys %s settings validated successfully.', $mode);
    }

    /**
     * @return list<string>
     */
    private function messagesForStatus(string $status): array
    {
        $messages = [];

        foreach ($this->checks as $check) {
            if ($check['status'] !== $status) {
                continue;
            }

            $messages[] = $check['message'];
        }

        return $messages;
    }
}
