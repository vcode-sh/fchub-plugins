<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRestClient implements RedsysRestClientInterface
{
    /** @var callable(string, string, array<string, string>): RedsysRestHttpResponse */
    private $transport;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport ?? $this->defaultTransport(...);
    }

    public function send(RedsysRestRequest $request): RedsysRestHttpResponse
    {
        try {
            $body = $request->body();
        } catch (\JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestException('Failed to encode Redsys REST request body.', 0, $exception);
        }

        $transport = $this->transport;

        return $transport(
            $request->endpoint(),
            $body,
            [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function defaultTransport(string $url, string $body, array $headers): RedsysRestHttpResponse
    {
        if (
            !function_exists('wp_remote_post')
            || !function_exists('is_wp_error')
            || !function_exists('wp_remote_retrieve_response_code')
            || !function_exists('wp_remote_retrieve_body')
        ) {
            throw new RedsysRestTransportException('Redsys REST transport failed: WordPress HTTP API is unavailable.');
        }

        $response = wp_remote_post($url, [
            'headers' => $headers,
            'body' => $body,
            'timeout' => 30,
            'redirection' => 0,
            'httpversion' => '1.1',
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            throw new RedsysRestTransportException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Error message becomes exception context, not direct output.
                'Redsys REST transport failed: ' . $response->get_error_message()
            );
        }

        $statusCode = (int) wp_remote_retrieve_response_code($response);
        if ($statusCode <= 0) {
            throw new RedsysRestTransportException('Redsys REST transport failed: Unable to determine the HTTP status code.');
        }

        $responseBody = (string) wp_remote_retrieve_body($response);

        return new RedsysRestHttpResponse($statusCode, $responseBody);
    }
}
