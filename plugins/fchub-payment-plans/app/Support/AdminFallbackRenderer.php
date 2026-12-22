<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class AdminFallbackRenderer
{
    public function render(): void
    {
        echo '<h1>' . esc_html__('Payment Plans', Constants::TEXT_DOMAIN) . '</h1>';
        echo '<p>' . esc_html__(
            'The built admin app is missing, so the reliable old fallback form is doing the job instead.',
            Constants::TEXT_DOMAIN
        ) . '</p>';
        $this->renderForm();
        $this->renderScript([
            'restBase' => rest_url(Constants::REST_NAMESPACE . '/products/'),
            'nonce' => wp_create_nonce('wp_rest'),
            'hashProductId' => $this->hashProductId(),
        ]);
    }

    private function renderForm(): void
    {
        ?>
        <form id="fchub-payment-plans-form" class="fchub-payment-plans-form">
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="fchub-payment-plans-product-id"><?php esc_html_e('Product ID', Constants::TEXT_DOMAIN); ?></label></th>
                        <td><input id="fchub-payment-plans-product-id" name="product_id" type="number" min="1" class="regular-text" required></td>
                    </tr>
                    <?php $this->selectRow('enabled', __('Payment plan', Constants::TEXT_DOMAIN), [0 => 'Disabled', 1 => 'Enabled']); ?>
                    <?php $this->textRow('plan_label', __('Plan label', Constants::TEXT_DOMAIN)); ?>
                    <?php $this->selectRow('due_rule_type', __('Due rule', Constants::TEXT_DOMAIN), $this->dueRuleOptions()); ?>
                    <?php $this->textRow('due_rule_value', __('Due rule value', Constants::TEXT_DOMAIN)); ?>
                    <?php $this->selectRow(
                        'deposit_type',
                        __('Deposit type', Constants::TEXT_DOMAIN),
                        ['fixed' => 'Fixed amount', 'percent' => 'Percentage'],
                    ); ?>
                    <?php $this->numberRow('deposit_amount', __('Deposit amount', Constants::TEXT_DOMAIN)); ?>
                    <?php $this->numberRow('deposit_percent', __('Deposit percent', Constants::TEXT_DOMAIN), '1', '1', '99'); ?>
                    <?php $this->selectRow('collection_mode', __('Collection mode', Constants::TEXT_DOMAIN), $this->collectionModeOptions()); ?>
                    <?php $this->textareaRow('customer_consent_text', __('Customer consent text', Constants::TEXT_DOMAIN)); ?>
                    <?php $this->textareaRow('checkout_disclosure', __('Checkout disclosure', Constants::TEXT_DOMAIN)); ?>
                </tbody>
            </table>
            <p class="submit">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save payment plan', Constants::TEXT_DOMAIN); ?></button>
                <button type="button" class="button" id="fchub-payment-plans-load"><?php esc_html_e('Reload', Constants::TEXT_DOMAIN); ?></button>
            </p>
            <div id="fchub-payment-plans-message" aria-live="polite"></div>
        </form>
        <?php
    }

    /**
     * @param array<string, string> $settings
     */
    private function renderScript(array $settings): void
    {
        $json = wp_json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ?>
        <script>
        (() => {
            const settings = <?php echo $json ?: '{}'; ?>;
            const form = document.getElementById('fchub-payment-plans-form');
            const productInput = document.getElementById('fchub-payment-plans-product-id');
            const message = document.getElementById('fchub-payment-plans-message');
            const fields = [
                'enabled', 'plan_label', 'due_rule_type', 'due_rule_value',
                'deposit_type', 'deposit_amount', 'deposit_percent', 'collection_mode', 'customer_consent_text',
                'checkout_disclosure'
            ];

            const hashId = () => (window.location.hash.match(/products\/(\d+)/) || [])[1] || settings.hashProductId || '';
            const notice = (text, type = 'info') => {
                message.className = `notice notice-${type}`;
                message.innerHTML = `<p>${String(text).replace(/[<>&"]/g, (char) => ({'<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;'}[char]))}</p>`;
            };
            const payload = () => fields.reduce((values, field) => {
                const input = form.elements[field];
                values[field] = input && input.type === 'number' ? Number(input.value || 0) : input?.value || '';
                return values;
            }, {});
            const fill = (config) => fields.forEach((field) => {
                const input = form.elements[field];
                if (!input || config[field] === undefined) {
                    return;
                }
                input.value = field === 'enabled' ? (config[field] ? '1' : '0') : config[field];
            });
            const request = async (method) => {
                const id = productInput.value;
                if (!id) {
                    notice('Enter a FluentCart product ID first.', 'error');
                    return null;
                }
                const response = await fetch(`${settings.restBase}${id}`, {
                    method,
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'X-WP-Nonce': settings.nonce},
                    body: method === 'PUT' ? JSON.stringify({config: payload()}) : undefined,
                });
                const body = await response.json();
                if (!response.ok) {
                    notice(body.message || 'The request failed.', 'error');
                    return null;
                }
                return body.data || null;
            };

            productInput.value = hashId();
            document.getElementById('fchub-payment-plans-load').addEventListener('click', async () => {
                const data = await request('GET');
                if (data?.config) {
                    fill(data.config);
                    notice('Payment plan settings loaded.', 'success');
                }
            });
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const data = await request('PUT');
                if (data?.config) {
                    fill(data.config);
                    notice('Payment plan settings saved.', 'success');
                }
            });
        })();
        </script>
        <?php
    }

    /**
     * @param array<int|string, string> $options
     */
    private function selectRow(string $name, string $label, array $options): void
    {
        echo '<tr><th scope="row"><label for="fchub-payment-plans-' . esc_attr($name) . '">' . esc_html($label) . '</label></th><td>';
        echo '<select id="fchub-payment-plans-' . esc_attr($name) . '" name="' . esc_attr($name) . '">';
        foreach ($options as $value => $text) {
            echo '<option value="' . esc_attr((string) $value) . '">' . esc_html($text) . '</option>';
        }

        echo '</select></td></tr>';
    }

    private function textRow(string $name, string $label): void
    {
        echo '<tr><th scope="row"><label for="fchub-payment-plans-' . esc_attr($name) . '">' . esc_html($label) . '</label></th>';
        echo '<td><input id="fchub-payment-plans-' . esc_attr($name) . '" name="' . esc_attr($name) . '" type="text" class="regular-text"></td></tr>';
    }

    private function numberRow(string $name, string $label, string $step = '1', string $min = '0', string $max = ''): void
    {
        echo '<tr><th scope="row"><label for="fchub-payment-plans-' . esc_attr($name) . '">' . esc_html($label) . '</label></th>';
        echo '<td><input id="fchub-payment-plans-' . esc_attr($name) . '" name="' . esc_attr($name);
        echo '" type="number" min="' . esc_attr($min) . '" step="' . esc_attr($step) . '"';
        echo $max !== '' ? ' max="' . esc_attr($max) . '"' : '';
        echo ' class="regular-text"></td></tr>';
    }

    private function textareaRow(string $name, string $label): void
    {
        echo '<tr><th scope="row"><label for="fchub-payment-plans-' . esc_attr($name) . '">' . esc_html($label) . '</label></th>';
        echo '<td><textarea id="fchub-payment-plans-' . esc_attr($name) . '" name="' . esc_attr($name) . '" rows="4" class="large-text"></textarea></td></tr>';
    }

    /**
     * @return array<string, string>
     */
    private function dueRuleOptions(): array
    {
        return ['fixed_date' => 'Fixed date', 'days_after_purchase' => 'Days after purchase'];
    }

    /**
     * @return array<string, string>
     */
    private function collectionModeOptions(): array
    {
        return ['manual_only' => 'Manual only', 'prefer_auto' => 'Prefer automatic', 'require_auto' => 'Require automatic'];
    }

    private function hashProductId(): string
    {
        return isset($_GET['product_id']) ? (string) absint(wp_unslash($_GET['product_id'])) : '';
    }
}
