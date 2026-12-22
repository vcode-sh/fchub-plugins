<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysHandoffPageRenderer
{
    /**
     * @param array<string, string> $fields
     */
    public function render(string $actionUrl, array $fields, string $returnUrl = ''): string
    {
        $inputs = '';

        foreach ($fields as $name => $value) {
            $inputs .= sprintf(
                '<input type="hidden" name="%s" value="%s" />',
                esc_attr($name),
                esc_attr($value)
            );
        }

        $returnUrl = $this->normalizeHttpUrl($returnUrl);
        $returnLink = $returnUrl !== ''
            ? '<p id="fchub-redsys-return" style="display:none;"><a href="' . esc_url($returnUrl) . '">'
                . esc_html__('Return to checkout', Constants::TEXT_DOMAIN)
                . '</a></p>'
            : '';

        $encodedReturnUrl = wp_json_encode(
            $returnUrl,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) ?: '""';
        $script = '(function(){'
            . 'var form=document.getElementById("fchub-redsys-handoff");'
            . 'var returnUrl=' . $encodedReturnUrl . ';'
            . 'var submitted=false;'
            . 'window.addEventListener("pageshow",function(e){'
            . 'if(e&&e.persisted){'
            . 'if(returnUrl){window.location.replace(returnUrl);return;}'
            . 'var el=document.getElementById("fchub-redsys-return");'
            . 'if(el){el.style.display="block";}'
            . '}'
            . '});'
            . 'if(!form||!form.getAttribute("action")){return;}'
            . 'form.addEventListener("submit",function(e){if(submitted){e.preventDefault();return;}submitted=true;});'
            . 'if(!submitted){submitted=true;form.submit();}'
            . '})();';

        $html = [
            '<!doctype html>',
            '<html lang="en"><head><meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>' . esc_html__('Redirecting to Redsys', Constants::TEXT_DOMAIN) . '</title></head><body>',
            '<main><p>' . esc_html__('One moment. Sending the payment request to Redsys.', Constants::TEXT_DOMAIN) . '</p>',
            '<form id="fchub-redsys-handoff" action="' . esc_url($actionUrl) . '" method="POST">',
            $inputs,
            '<noscript><button type="submit">' . esc_html__('Continue to Redsys', Constants::TEXT_DOMAIN) . '</button></noscript>',
            '</form>',
            $returnLink,
            '</main>',
            '<script>' . $script . '</script>',
            '</body></html>',
        ];

        return implode('', $html);
    }

    private function normalizeHttpUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $parsedScheme = wp_parse_url($url, PHP_URL_SCHEME);
        $parsedHost = wp_parse_url($url, PHP_URL_HOST);
        $scheme = is_string($parsedScheme) ? strtolower($parsedScheme) : '';
        $host = is_string($parsedHost) ? trim($parsedHost) : '';

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }

        return $url;
    }
}
