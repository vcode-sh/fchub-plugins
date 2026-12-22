import { getAppContext } from "@/app/context";

export function fluentCartProductsUrl(): string {
	return `${fluentCartAdminUrl()}#/products`;
}

export function fluentCartProductUrl(
	productId: number | string | null | undefined,
): string {
	const numericId = Number(productId ?? 0);

	if (!Number.isInteger(numericId) || numericId <= 0) {
		return fluentCartProductsUrl();
	}

	return `${fluentCartAdminUrl()}#/products/${numericId}`;
}

export function fluentCartProductPaymentPlanUrl(
	productId: number | string | null | undefined,
): string {
	const numericId = Number(productId ?? 0);

	if (!Number.isInteger(numericId) || numericId <= 0) {
		return fluentCartProductsUrl();
	}

	return `${fluentCartAdminUrl()}#/products/${numericId}/payment-plan`;
}

export function fluentCartOrderUrl(
	orderId: number | string | null | undefined,
): string {
	const numericId = Number(orderId ?? 0);

	if (!Number.isInteger(numericId) || numericId <= 0) {
		return `${fluentCartAdminUrl()}#/orders`;
	}

	return `${fluentCartAdminUrl()}#/orders/${numericId}/view`;
}

export function fluentCartPaymentSettingsUrl(): string {
	return `${fluentCartAdminUrl()}#/settings/payments`;
}

function fluentCartAdminUrl(): string {
	const context = getAppContext();
	const fallback = `${window.location.origin}/wp-admin/admin.php?page=fluent-cart`;

	try {
		const url = new URL(
			context.adminPageUrl || fallback,
			window.location.origin,
		);
		url.searchParams.set("page", "fluent-cart");
		url.hash = "";

		return url.toString();
	} catch {
		return fallback;
	}
}
