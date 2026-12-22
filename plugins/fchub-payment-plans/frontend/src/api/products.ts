import { apiClient } from "@/api/client";
import type { ProductPlanConfig, ProductPlanPayload } from "@/api/schemas";
import { minorUnitsToMajorInput } from "@/app/money-controls";

type ProductPlanSaveConfig = ProductPlanConfig & {
	deposit_amount_major: string;
	fixed_balance_amount_major: string;
};

export function fetchProductPlan(productId: number) {
	return apiClient.get<ProductPlanPayload>(`products/${productId}`);
}

export function updateProductPlan(productId: number, config: ProductPlanConfig) {
	return apiClient.put<ProductPlanPayload>(`products/${productId}`, { config: saveConfig(config) });
}

function saveConfig(config: ProductPlanConfig): ProductPlanSaveConfig {
	return {
		...config,
		deposit_amount_major: minorUnitsToMajorInput(config.deposit_amount),
		fixed_balance_amount_major: minorUnitsToMajorInput(config.fixed_balance_amount),
	};
}
