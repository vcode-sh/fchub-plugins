<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Controllers;

use FChubPaymentPlans\FluentCart\ProductPagePanelRenderer;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Support\Constants;

final class ProductPagePreviewController
{
    private RestResponseFactory $responses;

    public function __construct(
        private ProductPagePreviewBuilder $previewBuilder,
        private ProductPagePanelRenderer $renderer,
        ?RestResponseFactory $responses = null,
    ) {
        $this->responses = $responses ?? new RestResponseFactory();
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function show(\WP_REST_Request $request): array
    {
        $productId = max(1, absint($request->get_param('product_id')));
        $variationId = max(0, absint($request->get_param('variation_id')));

        if (! $this->isProductPubliclyPreviewable($productId)) {
            return $this->responses->success(['enabled' => false]);
        }

        $preview = $this->previewBuilder->buildForProduct($productId, $variationId);

        if (($preview['enabled'] ?? false) === true) {
            $preview['html'] = $this->renderer->render(
                $preview,
                rest_url(Constants::REST_NAMESPACE . '/product-preview/' . $productId),
            );
        }

        return $this->responses->success($preview);
    }

    private function isProductPubliclyPreviewable(int $productId): bool
    {
        if (! function_exists('get_post_status') || get_post_status($productId) === 'publish') {
            return true;
        }

        return function_exists('current_user_can') && current_user_can('edit_post', $productId);
    }
}
