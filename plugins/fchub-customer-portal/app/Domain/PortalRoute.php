<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

defined('ABSPATH') || exit;

/**
 * Turns a path relative to the profile page, plus the query string, into the View to render.
 *
 * Custom endpoints are checked first except for FluentCart's reserved slugs. That is
 * FluentCart's own precedence in `CustomerProfileHandler::maybeCustomEndpointContent()`.
 */
final readonly class PortalRoute
{
    public const QUERY_PAGE = 'fcp_page';
    public const QUERY_SEARCH = 'fcp_search';
    public const QUERY_MODE = 'fcp';
    public const MODE_MANAGE = 'manage';

    /** FluentCart's reserved list, copied from CustomerProfileHandler::maybeCustomEndpointContent(). */
    private const RESERVED = ['dashboard', 'purchase-history', 'subscriptions', 'licenses', 'downloads', 'profile'];

    /** FluentCart routes ids with `alphaNumDash`. */
    private const ID_PATTERN = '/\A[A-Za-z0-9_-]+\z/';

    private function __construct(
        public View $view,
        public string $id,
        public int $page,
        public string $search,
    ) {
    }

    /** @param array<array-key, mixed> $query usually `$_GET` */
    public static function resolve(string $relativePath, array $query, RouteContext $context): self
    {
        $segments = array_values(array_filter(explode('/', trim($relativePath, '/')), static fn (string $s): bool => $s !== ''));
        $first = $segments[0] ?? '';
        $page = max(1, (int) (is_string($query[self::QUERY_PAGE] ?? null) && ctype_digit($query[self::QUERY_PAGE]) ? $query[self::QUERY_PAGE] : 1));
        $search = is_string($query[self::QUERY_SEARCH] ?? null) ? trim($query[self::QUERY_SEARCH]) : '';
        $manage = ($query[self::QUERY_MODE] ?? null) === self::MODE_MANAGE;

        $route = static fn (View $view, string $id = ''): self => new self($view, $id, $page, $search);
        $idAt = static fn (int $i): ?string => isset($segments[$i]) && preg_match(self::ID_PATTERN, $segments[$i]) === 1 ? $segments[$i] : null;

        if ($first !== '' && !in_array($first, self::RESERVED, true) && in_array($first, $context->customEndpoints, true)) {
            return $route(View::Custom, $first);
        }

        $count = count($segments);

        return match (true) {
            $count === 0 => $route(View::Home),
            $first === 'purchase-history' && $count === 1 => $route(View::Orders),
            $first === 'order' && $count === 2 && $idAt(1) !== null => $route(View::Order, (string) $idAt(1)),
            $first === 'subscriptions' && $count === 1 => $route(View::Subscriptions),
            $first === 'subscription' && $count === 2 && $idAt(1) !== null
                => $route($manage ? View::FluentCart : View::Subscription, (string) $idAt(1)),
            $first === 'downloads' && $count === 1 => $route(View::Downloads),
            $first === 'licenses' && $count === 1 && $context->licensesEnabled => $route(View::Licenses),
            $first === 'licenses' && $count === 3 && ($segments[2] ?? '') === 'view' && $idAt(1) !== null && $context->licensesEnabled
                => $route(View::FluentCart, (string) $idAt(1)),
            $first === 'reviews' && $count === 1 && $context->reviewsEnabled => $route(View::FluentCart),
            $first === 'profile' && $count === 1 => $route($context->profileHasSections ? View::FluentCart : View::Profile),
            default => $route(View::NotFound),
        };
    }
}
