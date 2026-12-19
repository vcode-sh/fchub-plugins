<?php

namespace FChubMemberships\Frontend;

defined('ABSPATH') || exit;

use FChubMemberships\Domain\ContentProtection;
use FChubMemberships\Domain\AccessEvaluator;
use FChubMemberships\Frontend\FrontendAssets;
use FChubMemberships\Storage\PlanRepository;
use FChubMemberships\Storage\PlanRuleRepository;
use FChubMemberships\Storage\GrantRepository;
use FChubMemberships\Storage\ProtectionRuleRepository;
use FChubMemberships\Adapters\WordPressContentAdapter;

class Shortcodes
{
    public static function register(): void
    {
        add_shortcode('fchub_restrict', [self::class, 'renderRestrict']);
        add_shortcode('fchub_membership_status', [self::class, 'renderMembershipStatus']);
        add_shortcode('fchub_drip_progress', [self::class, 'renderDripProgress']);
        add_shortcode('fchub_my_memberships', [self::class, 'renderMyMemberships']);

        add_action('wp_enqueue_scripts', [self::class, 'enqueueAssets']);
    }

    public static function enqueueAssets(): void
    {
        wp_register_style(
            'fchub-memberships-frontend',
            FCHUB_MEMBERSHIPS_URL . 'assets/css/frontend.css',
            [],
            FCHUB_MEMBERSHIPS_VERSION
        );
    }

    /**
     * [fchub_restrict] - Wrapping shortcode that restricts inner content.
     */
    public static function renderRestrict(array $atts, ?string $content = null): string
    {
        wp_enqueue_style('fchub-memberships-frontend');

        $atts = shortcode_atts([
            'plan'          => '',
            'resource_type' => '',
            'resource_id'   => '',
            'message'       => '',
            'show_login'    => 'yes',
            'drip_message'  => '',
        ], $atts, 'fchub_restrict');

        // Not logged in
        if (!is_user_logged_in()) {
            return self::renderRestrictionMessage(
                $atts['message'] ?: self::getDefaultMessage('logged_out'),
                $atts['show_login'] === 'yes'
            );
        }

        $userId = get_current_user_id();
        $explicitResourceType = trim((string) $atts['resource_type']);
        $explicitResourceId = trim((string) $atts['resource_id']);
        $planSlugs = array_values(array_filter(array_map('trim', explode(',', (string) $atts['plan']))));

        // Admin bypass matches AccessEvaluator behavior
        $settings = get_option('fchub_memberships_settings', []);
        if (($settings['admin_bypass'] ?? 'yes') === 'yes' && user_can($userId, 'manage_options')) {
            return do_shortcode($content ?? '');
        }

        if (!empty($planSlugs)) {
            // Only filter by resource when explicitly specified; otherwise plan membership alone grants access
            $result = self::checkPlanAccess($userId, $planSlugs, $explicitResourceType, $explicitResourceId);
        } else {
            $resourceType = $explicitResourceType;
            $resourceId = $explicitResourceId;
            if ($resourceType === '' || $resourceId === '') {
                $post = get_post();
                if ($post) {
                    $resourceType = $post->post_type;
                    $resourceId = (string) $post->ID;
                }
            }
            $result = self::checkResourceAccess($userId, $resourceType, $resourceId);
        }

        if ($result['status'] === 'granted') {
            return do_shortcode($content ?? '');
        }

        if ($result['status'] === 'drip_locked') {
            $dripMessage = $atts['drip_message'] ?: self::getDefaultMessage('drip_locked');
            $dripMessage = str_replace(
                '{date}',
                wp_date(get_option('date_format'), strtotime($result['drip_available_at'])),
                $dripMessage
            );
            return self::renderRestrictionMessage($dripMessage, false, 'drip');
        }

        // Access denied
        return self::renderRestrictionMessage(
            $atts['message'] ?: self::getDefaultMessage('restricted'),
            false
        );
    }

    /**
     * [fchub_membership_status] - Shows current user's membership status.
     */
    public static function renderMembershipStatus(array $atts): string
    {
        wp_enqueue_style('fchub-memberships-frontend');

        $atts = shortcode_atts([
            'display' => 'compact',
        ], $atts, 'fchub_membership_status');

        if (!is_user_logged_in()) {
            return '';
        }

        $userId = get_current_user_id();
        $plans = $atts['display'] === 'full'
            ? (AccountPage::getAccessData($userId)['plans'] ?? [])
            : self::getCompactActivePlans($userId);

        if (empty($plans)) {
            return '<div class="fchub-membership-status fchub-membership-status--empty">'
                . '<p>' . esc_html__('You do not have any active memberships.', 'fchub-memberships') . '</p>'
                . '</div>';
        }

        $html = '<div class="fchub-membership-status fchub-membership-status--' . esc_attr($atts['display']) . '">';

        foreach ($plans as $plan) {
            $html .= '<div class="fchub-plan-item">';
            $html .= '<span class="fchub-plan-badge">' . esc_html($plan['title']) . '</span>';

            if ($atts['display'] === 'full') {
                if (!empty($plan['expires_at'])) {
                    $html .= '<span class="fchub-plan-expiry">';
                    $html .= sprintf(
                        /* translators: Placeholder values are runtime membership details included in this message. */
                        esc_html__('Expires: %s', 'fchub-memberships'),
                        wp_date(get_option('date_format'), strtotime($plan['expires_at']))
                    );
                    $html .= '</span>';
                } else {
                    $html .= '<span class="fchub-plan-expiry">'
                        . esc_html__('Lifetime access', 'fchub-memberships')
                        . '</span>';
                }

                if (isset($plan['drip_progress'])) {
                    $html .= self::buildProgressBar(
                        $plan['drip_progress']['unlocked'],
                        $plan['drip_progress']['total']
                    );
                }
            }

            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * [fchub_drip_progress] - Shows drip progress bar for a plan.
     */
    public static function renderDripProgress(array $atts): string
    {
        wp_enqueue_style('fchub-memberships-frontend');

        $atts = shortcode_atts([
            'plan' => '',
        ], $atts, 'fchub_drip_progress');

        if (!is_user_logged_in() || empty($atts['plan'])) {
            return '';
        }

        $userId = get_current_user_id();
        $planRepo = new PlanRepository();
        $plan = $planRepo->findBySlug($atts['plan']);

        if (!$plan) {
            return '';
        }

        $grantRepo = new GrantRepository();
        $grants = self::effectivePlanMemberships($grantRepo, $userId, (int) $plan['id']);

        if (empty($grants)) {
            return '';
        }

        $progress = (new AccessEvaluator())->getDripProgress($userId, (int) $plan['id']);

        return self::buildProgressBar(
            (int) $progress['unlocked'],
            (int) $progress['total'],
            $plan['title']
        );
    }

    /**
     * [fchub_my_memberships] - Full membership account page.
     */
    public static function renderMyMemberships(array $atts): string
    {
        if (!is_user_logged_in()) {
            wp_enqueue_style('fchub-memberships-frontend');

            return self::renderRestrictionMessage(
                self::getDefaultMessage('logged_out'),
                true
            );
        }

        FrontendAssets::enqueue();

        return '<div id="fchub-membership-portal"></div>';
    }

    /**
     * Lightweight active plan list for display="compact" without loading full portal/drip/order payloads.
     *
     * @return list<array{id: int, title: string, slug: string}>
     */
    private static function getCompactActivePlans(int $userId): array
    {
        $grantRepo = new GrantRepository();
        $memberships = $grantRepo->getEffectivePlanMembershipsForUser($userId);
        if ($memberships === []) {
            return [];
        }

        $planIds = array_values(array_unique(array_filter(array_map(
            static fn(array $membership): int => (int) ($membership['plan_id'] ?? 0),
            $memberships
        ))));
        if ($planIds === []) {
            return [];
        }

        $planRepo = new PlanRepository();
        $plans = [];
        foreach ($planRepo->findMany($planIds) as $plan) {
            $plans[] = [
                'id' => (int) $plan['id'],
                'title' => (string) $plan['title'],
                'slug' => (string) ($plan['slug'] ?? ''),
            ];
        }

        return $plans;
    }

    /**
     * Check whether the user has access via specific plan slugs (including parent plans via hierarchy).
     */
    private static function checkPlanAccess(int $userId, array $planSlugs, string $resourceType, string $resourceId): array
    {
        $planRepo = new PlanRepository();
        $grantRepo = new GrantRepository();
        $ruleResolver = new \FChubMemberships\Domain\Plan\PlanRuleResolver($planRepo);
        $now = current_time('mysql');
        $dripLocked = null;

        $targetPlanIds = [];
        foreach ($planSlugs as $slug) {
            $plan = $planRepo->findBySlug($slug);
            if ($plan && $plan['status'] === 'active') {
                $targetPlanIds[] = (int) $plan['id'];
            }
        }

        if ($targetPlanIds === []) {
            return ['status' => 'denied'];
        }

        // Any active plan that includes one of the target plans also satisfies the plan requirement
        $eligiblePlanIds = $ruleResolver->findPlansIncluding($targetPlanIds);

        foreach ($eligiblePlanIds as $eligiblePlanId) {
            $grants = self::effectivePlanMemberships($grantRepo, $userId, (int) $eligiblePlanId);

            foreach ($grants as $grant) {
                // If checking a specific resource, match it (or wildcard)
                if ($resourceType !== '' && $resourceId !== '') {
                    $grantType = (string) ($grant['resource_type'] ?? '');
                    $grantResourceId = (string) ($grant['resource_id'] ?? '');
                    if ($grantType !== $resourceType
                        || ($grantResourceId !== $resourceId && $grantResourceId !== '*')
                    ) {
                        continue;
                    }
                }

                // Check drip availability
                if (!empty($grant['drip_available_at']) && $grant['drip_available_at'] > $now) {
                    $candidate = [
                        'status'           => 'drip_locked',
                        'drip_available_at' => $grant['drip_available_at'],
                    ];
                    if ($dripLocked === null
                        || $candidate['drip_available_at'] < $dripLocked['drip_available_at']
                    ) {
                        $dripLocked = $candidate;
                    }
                    continue;
                }

                return ['status' => 'granted'];
            }
        }

        return $dripLocked ?? ['status' => 'denied'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function effectivePlanMemberships(
        GrantRepository $grantRepo,
        int $userId,
        int $planId
    ): array {
        return $grantRepo->getEffectivePlanMembershipsForUserByPlan($userId, $planId);
    }

    /**
     * Check whether the user has access to a specific resource (any plan).
     */
    private static function checkResourceAccess(int $userId, string $resourceType, string $resourceId): array
    {
        if (empty($resourceType) || empty($resourceId)) {
            return ['status' => 'denied'];
        }

        $result = (new AccessEvaluator())->evaluate($userId, 'wordpress_core', $resourceType, $resourceId);
        if ($result['allowed']) {
            return ['status' => 'granted'];
        }

        if (!empty($result['drip_locked']) && !empty($result['drip_available_at'])) {
            return [
                'status'           => 'drip_locked',
                'drip_available_at' => $result['drip_available_at'],
            ];
        }

        return ['status' => 'denied'];
    }

    private static function renderRestrictionMessage(string $message, bool $showLogin, string $type = 'restricted'): string
    {
        // Try to use ContentProtection's renderRestrictionBlock for current post context
        $post = get_post();
        if ($post) {
            $protectionRepo = new ProtectionRuleRepository();
            $rule = $protectionRepo->findByResource($post->post_type, (string) $post->ID);
            if ($rule) {
                $context = $showLogin && !is_user_logged_in() ? 'logged_out' : 'no_access';
                $contentProtection = new ContentProtection();
                return $contentProtection->renderRestrictionBlock($rule, $context, $post->post_type, (string) $post->ID);
            }
        }

        // Fallback for shortcodes without a post context
        $html = '<div class="fchub-membership-restricted fchub-membership-restricted--' . esc_attr($type) . '">';
        $html .= '<p>' . wp_kses_post($message) . '</p>';

        if ($showLogin && !is_user_logged_in()) {
            $loginUrl = wp_login_url(get_permalink());
            $html .= '<p class="fchub-login-link">';
            $html .= '<a href="' . esc_url($loginUrl) . '" class="fchub-btn fchub-btn-login">';
            $html .= esc_html__('Log in to access this content', 'fchub-memberships');
            $html .= '</a></p>';
        }

        $html .= '</div>';
        return $html;
    }

    private static function buildProgressBar(int $unlocked, int $total, string $label = ''): string
    {
        if ($total <= 0) {
            return '';
        }

        $percent = round(($unlocked / $total) * 100);

        $html = '<div class="fchub-drip-progress">';

        if ($label) {
            $html .= '<div class="fchub-drip-progress-label">' . esc_html($label) . '</div>';
        }

        $html .= '<div class="fchub-drip-progress-track">';
        $html .= '<div class="fchub-drip-progress-bar" style="width: ' . esc_attr($percent) . '%"></div>';
        $html .= '</div>';
        $html .= '<div class="fchub-drip-progress-text">';
        $html .= sprintf(
            /* translators: Placeholder values are runtime membership details included in this message. */
            esc_html__('%1$d of %2$d items unlocked (%3$d%%)', 'fchub-memberships'),
            $unlocked,
            $total,
            $percent
        );
        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    private static function getDefaultMessage(string $type): string
    {
        $settings = get_option('fchub_memberships_settings', []);

        $defaults = [
            'logged_out'  => __('This content is available to members only. Please log in to access it.', 'fchub-memberships'),
            'restricted'  => __('This content is restricted to members with an active plan.', 'fchub-memberships'),
            'drip_locked' => __('This content will be available on {date}.', 'fchub-memberships'),
        ];

        return $settings['messages'][$type] ?? $defaults[$type] ?? $defaults['restricted'];
    }
}
