<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysGatewayIpnResponder
{
    public function ensurePostRequest(string $method): bool
    {
        if ($method === 'POST') {
            return true;
        }

        wp_send_json(['error' => 'Method not allowed'], 405);

        return false;
    }

    /**
     * @param array{status: 'OK'|'KO', response_code: string, transaction: object, payload: array<string, mixed>} $result
     */
    public function sendResult(array $result): void
    {
        if ($result['status'] === 'KO') {
            wp_send_json([
                'status' => 'KO',
                'response_code' => $result['response_code'],
            ], 200);

            return;
        }

        wp_send_json(['status' => 'OK'], 200);
    }

    public function sendNotificationFailure(RedsysNotificationException $exception): void
    {
        $message = $this->publicErrorMessage($exception->getMessage());
        $statusCode = $exception->getMessage() === 'Invalid signed response' ? 400 : ($exception->getCode() ?: 400);

        wp_send_json(['error' => $message], $statusCode);
    }

    public function sendInvalidRequest(\InvalidArgumentException $exception): void
    {
        unset($exception);

        wp_send_json(['error' => 'Invalid signed response'], 400);
    }

    private function publicErrorMessage(string $message): string
    {
        unset($message);

        return 'Invalid signed response';
    }
}
