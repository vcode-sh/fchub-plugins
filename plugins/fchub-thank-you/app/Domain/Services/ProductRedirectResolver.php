<?php

declare(strict_types=1);

namespace FchubThankYou\Domain\Services;

use FchubThankYou\Domain\Contracts\ConflictResolverContract;
use FchubThankYou\Domain\Enums\RedirectType;
use FchubThankYou\Support\ProductMetaStore;

final class ProductRedirectResolver implements ConflictResolverContract
{
    public function __construct(private readonly ProductMetaStore $store)
    {
    }

    /** @param list<int> $productIds */
    public function resolve(array $productIds): ?string
    {
        if (count($productIds) > 1 && function_exists('update_meta_cache')) {
            update_meta_cache('post', $productIds);
        }

        foreach ($productIds as $productId) {
            $settings = $this->store->find($productId);
            if (! $settings->enabled || ! $settings->hasValidTarget()) {
                continue;
            }

            $url = match ($settings->type) {
                RedirectType::Page, RedirectType::Post, RedirectType::Cpt
                    => $this->resolvePostUrl($settings->targetId),
                RedirectType::Url => $settings->url,
            };

            if ($url !== null && $url !== '') {
                return $url;
            }
        }
        return null;
    }

    private function resolvePostUrl(?int $targetId): ?string
    {
        if ($targetId === null || get_post_status($targetId) !== 'publish') {
            return null;
        }

        return get_permalink($targetId) ?: null;
    }
}
