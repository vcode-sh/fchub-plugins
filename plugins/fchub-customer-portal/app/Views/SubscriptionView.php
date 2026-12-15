<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\Data\Subscription;

defined('ABSPATH') || exit;

final readonly class SubscriptionView
{
    public function __construct(private Display $display, private PortalUrls $urls)
    {
    }

    public function render(Subscription $subscription): string
    {
        $html = '<section class="fcp-view">' . Parts::heading($subscription->title) . '<p>' . esc_html($subscription->subtitle)
            . '</p>' . $this->display->status($subscription->status) . '<dl class="fcp-meta">'
            . Parts::meta(__('Next billing', 'fchub-customer-portal'), $this->display->date($subscription->nextBillingDate))
            . Parts::meta(__('Recurring amount', 'fchub-customer-portal'), $this->display->money($subscription->recurring))
            . Parts::meta(__('Payments made', 'fchub-customer-portal'), esc_html((string) $subscription->billCount))
            . Parts::meta(__('Scheduled payments', 'fchub-customer-portal'), esc_html($subscription->billTimes === 0
                ? __('Until cancelled', 'fchub-customer-portal') : (string) $subscription->billTimes))
            . Parts::meta(__('Payment method', 'fchub-customer-portal'), esc_html($subscription->paymentMethodTitle ?: '—'));
        if ($subscription->cardBrand !== '' || $subscription->cardLastFour !== '') {
            $html .= Parts::meta(__('Card', 'fchub-customer-portal'), esc_html(trim($subscription->cardBrand
                . ($subscription->cardLastFour !== '' ? ' •••• ' . $subscription->cardLastFour : ''))));
        }
        $html .= '</dl><p><a href="' . esc_url($this->urls->url('order/' . rawurlencode($subscription->orderUuid))) . '"' . Interactivity::ownedLink() . '>'
            . esc_html__('View order', 'fchub-customer-portal') . '</a></p><p class="fcp-actions"><a class="wp-element-button" href="'
            . esc_url($this->urls->url('subscription/' . rawurlencode($subscription->uuid), ['fcp' => 'manage'])) . '">'
            . esc_html__('Manage subscription', 'fchub-customer-portal') . '</a></p>'
            . $this->actions($subscription)
            . Parts::transactions($subscription->transactions, $this->display)
            . Parts::slots($subscription->sectionParts, ['end_of_subscription'])
            . Parts::remaining($subscription->sectionParts, ['end_of_subscription']);
        return $html . '</section>';
    }

    private function actions(Subscription $subscription): string
    {
        $actions = $subscription->actions;
        $controls = [
            ['cancel-auto-renew', $actions->canCancelAutoRenew, __('Cancel auto-renewal', 'fchub-customer-portal')],
            ['pause', $actions->canPause, __('Pause subscription', 'fchub-customer-portal')],
            ['resume', $actions->canResume, __('Resume subscription', 'fchub-customer-portal')],
            ['initiate-early-payment', $actions->canEarlyPay, __('Pay early', 'fchub-customer-portal')],
        ];
        $html = '';
        foreach ($controls as [$operation, $visible, $label]) {
            if (!$visible) {
                continue;
            }
            $record = ['id' => $subscription->uuid];
            if ($operation === 'cancel-auto-renew') {
                $record['confirmation'] = __('Cancel auto-renewal for this subscription?', 'fchub-customer-portal');
            }
            $html .= '<form class="fcp-action-form"' . ActionForm::attributes($operation, $record) . '>'
                . '<button type="submit" class="wp-element-button" data-wp-bind--disabled="state.actionDisabled">'
                . esc_html($label) . '</button>' . ActionForm::status() . '</form>';
        }
        if ($html === '') {
            return '';
        }
        return '<div class="fcp-actions" hidden data-wp-bind--hidden="!context.ready">' . $html . '</div>'
            . '<noscript><p>' . esc_html__('Use Manage subscription to make changes without JavaScript.', 'fchub-customer-portal')
            . '</p></noscript>';
    }
}
