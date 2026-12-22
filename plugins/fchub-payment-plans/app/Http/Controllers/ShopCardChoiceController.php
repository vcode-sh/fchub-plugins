<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;

final class ShopCardChoiceController
{
    private RestResponseFactory $responses;

    public function __construct(
        private ProductPagePreviewBuilder $previewBuilder,
        ?RestResponseFactory $responses = null,
    ) {
        $this->responses = $responses ?? new RestResponseFactory();
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function show(\WP_REST_Request $request): array
    {
        $variationId = max(1, absint($request->get_param('variation_id')));
        $choice = $this->previewBuilder->choiceForVariation($variationId);
        $productId = is_numeric($choice['product_id'] ?? null) ? (int) $choice['product_id'] : 0;

        if ($productId > 0 && ! $this->isProductPubliclyAccessible($productId)) {
            return $this->responses->success([
                'requires_choice' => false,
                'product_id' => null,
                'variation_id' => $variationId,
            ]);
        }

        return $this->responses->success($choice);
    }

    private function isProductPubliclyAccessible(int $productId): bool
    {
        if (! function_exists('get_post_status') || get_post_status($productId) === 'publish') {
            return true;
        }

        return function_exists('current_user_can') && current_user_can('edit_post', $productId);
    }
}
