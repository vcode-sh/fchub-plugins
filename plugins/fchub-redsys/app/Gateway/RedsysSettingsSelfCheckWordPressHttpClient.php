<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysSettingsSelfCheckWordPressHttpClient implements RedsysSettingsSelfCheckHttpClientInterface
{
    /**
     * @param array<string, mixed> $args
     */
    public function get(string $url, array $args = []): RedsysSettingsSelfCheckHttpResponse
    {
        $parsedScheme = wp_parse_url($url, PHP_URL_SCHEME);
        $scheme = is_string($parsedScheme) ? strtolower($parsedScheme) : '';
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Self-check HTTP client only supports HTTP and HTTPS URLs.');
        }

        $args['redirection'] = 0;

        $response = wp_remote_get($url, $args);

        if ($response instanceof \WP_Error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only; not direct HTML output.
            throw new \RuntimeException($response->get_error_message());
        }

        return new RedsysSettingsSelfCheckHttpResponse(
            wp_remote_retrieve_response_code($response),
            wp_remote_retrieve_body($response)
        );
    }
}
