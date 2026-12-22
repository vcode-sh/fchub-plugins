import type { ProductPlanConfig, ProductPlanProduct, ProductPlanVariation } from "@/api/schemas";
import { collectionModeLabel } from "@/app/collection-copy-controls";
import { formatDate, formatMoney } from "@/app/intl";
import { __, sprintf } from "@/app/wp-i18n";

export interface PlanPreviewRow {
	label: string;
	value: string;
}

export interface PlanPreview {
	headline: string;
	rows: PlanPreviewRow[];
	warning?: string;
	note?: string;
}

export function buildPlanPreview(
	config: ProductPlanConfig,
	locale: string,
	product?: ProductPlanProduct,
	selectedVariationId?: number,
): PlanPreview {
	const currency = product?.currency || "EUR";
	const selectedVariation = findSelectedVariation(product, selectedVariationId);
	const minPrice = positivePrice(product?.min_price ?? product?.price ?? null);
	const maxPrice = positivePrice(product?.max_price ?? minPrice) ?? minPrice;

	const { deposit, balance, warning } = selectedVariation
		? formatVariationAmounts(config, currency, locale, selectedVariation)
		: formatAmounts(config, currency, locale, minPrice, maxPrice);
	const note = pastDueDateNote(config);

	const preview: PlanPreview = {
		headline:
			config.plan_label.trim() !== ""
				? config.plan_label.trim()
				: __("Payment plan", "fchub-payment-plans"),
		rows: [
			{
				label: __("Deposit today", "fchub-payment-plans"),
				value: deposit,
			},
			{
				label: __("Balance", "fchub-payment-plans"),
				value: balance,
			},
			{
				label: __("Due rule", "fchub-payment-plans"),
				value: formatDueRule(config, locale),
			},
			{
				label: __("Balance collection", "fchub-payment-plans"),
				value: collectionModeLabel(config.collection_mode),
			},
			...(config.collection_mode !== "require_auto"
				? [
						{
							label: __("Balance access", "fchub-payment-plans"),
							value: config.allow_early_payment
								? __("Payable immediately after deposit", "fchub-payment-plans")
								: __("Blocked until the due date", "fchub-payment-plans"),
						},
						{
							label: __("Link expiry", "fchub-payment-plans"),
							value:
								config.payment_link_ttl_days === 1
									? __("1 day", "fchub-payment-plans")
									: sprintf(
											/* translators: %s: payment link TTL in days. */
											__("%s days", "fchub-payment-plans"),
											String(config.payment_link_ttl_days),
										),
						},
					]
				: []),
		],
	};

	if (warning) {
		preview.warning = warning;
	}

	if (note) {
		preview.note = note;
	}

	return preview;
}

function findSelectedVariation(
	product: ProductPlanProduct | undefined,
	selectedVariationId: number | undefined,
): ProductPlanVariation | undefined {
	if (!selectedVariationId || selectedVariationId <= 0 || !Array.isArray(product?.variations)) {
		return undefined;
	}

	return product.variations.find((item) => item.id === selectedVariationId);
}

function formatVariationAmounts(
	config: ProductPlanConfig,
	currency: string,
	locale: string,
	variation: ProductPlanVariation,
): { deposit: string; balance: string; warning?: string } {
	if (variation.payment_type.toLowerCase() === "subscription") {
		return {
			deposit: __("Not applicable", "fchub-payment-plans"),
			balance: __("Skipped (subscription)", "fchub-payment-plans"),
			warning: __(
				"Subscription variations cannot use a payment plan and are skipped at checkout.",
				"fchub-payment-plans",
			),
		};
	}

	const price = positivePrice(variation.price);
	if (price === null) {
		return formatAmounts(config, currency, locale, null, null);
	}

	const depositMinor = depositForPrice(config, price);
	const balanceMinor = balanceForPrice(config, price, depositMinor);

	const deposit =
		config.deposit_type === "percent"
			? `${formatMoney(depositMinor, currency, locale)} (${config.deposit_percent}%)`
			: formatMoney(config.deposit_amount, currency, locale);
	const balance = formatMoney(balanceMinor, currency, locale);
	const warning =
		config.enabled && depositMinor >= price
			? __("Deposit meets or exceeds the selected variation price.", "fchub-payment-plans")
			: undefined;

	return { deposit, balance, warning };
}

function positivePrice(value: number | null | undefined): number | null {
	return typeof value === "number" && Number.isFinite(value) && value > 0 ? value : null;
}

function depositForPrice(config: ProductPlanConfig, priceMinor: number): number {
	if (config.deposit_type === "percent") {
		return Math.floor((priceMinor * config.deposit_percent) / 100);
	}

	return config.deposit_amount;
}

function balanceForPrice(config: ProductPlanConfig, priceMinor: number, depositMinor: number): number {
	if (config.balance_mode === "fixed") {
		return config.fixed_balance_amount;
	}

	return Math.max(0, priceMinor - depositMinor);
}

function formatAmounts(
	config: ProductPlanConfig,
	currency: string,
	locale: string,
	minPrice: number | null,
	maxPrice: number | null,
): { deposit: string; balance: string; warning?: string } {
	if (minPrice === null || maxPrice === null) {
		const deposit =
			config.deposit_type === "percent"
				? sprintf(
						/* translators: %s: configured deposit percentage. */
						__("%s%% of product price", "fchub-payment-plans"),
						String(config.deposit_percent),
					)
				: formatMoney(config.deposit_amount, currency, locale);
		const balance =
			config.balance_mode === "fixed"
				? formatMoney(config.fixed_balance_amount, currency, locale)
				: __("Remaining balance", "fchub-payment-plans");

		return { deposit, balance };
	}

	const isVariable = minPrice !== maxPrice;
	const depMin = depositForPrice(config, minPrice);
	const depMax = depositForPrice(config, maxPrice);
	const balMin = balanceForPrice(config, minPrice, depMin);
	const balMax = balanceForPrice(config, maxPrice, depMax);

	let deposit: string;
	if (config.deposit_type === "percent") {
		const amountPart = isVariable
			? `${formatMoney(depMin, currency, locale)} – ${formatMoney(depMax, currency, locale)}`
			: formatMoney(depMin, currency, locale);
		deposit = `${amountPart} (${config.deposit_percent}%)`;
	} else {
		deposit = formatMoney(config.deposit_amount, currency, locale);
	}

	const balance =
		isVariable && balMin !== balMax
			? `${formatMoney(balMin, currency, locale)} – ${formatMoney(balMax, currency, locale)}`
			: formatMoney(balMin, currency, locale);

	const warning =
		config.enabled && depMin >= minPrice
			? isVariable
				? __("Deposit meets or exceeds the lowest variation price.", "fchub-payment-plans")
				: __("Deposit meets or exceeds the product price.", "fchub-payment-plans")
			: undefined;

	return { deposit, balance, warning };
}

function formatDueRule(config: ProductPlanConfig, locale: string): string {
	if (config.due_rule_type === "fixed_date") {
		return config.due_rule_value
			? formatDate(config.due_rule_value, locale)
			: __("Not set", "fchub-payment-plans");
	}

	if (config.due_rule_type === "days_after_purchase") {
		const days = Number.parseInt(config.due_rule_value, 10);
		if (!Number.isFinite(days) || days <= 0) {
			return __("Not set", "fchub-payment-plans");
		}

		return days === 1
			? __("1 day after purchase", "fchub-payment-plans")
			: sprintf(
					/* translators: %s: number of days after purchase. */
					__("%s days after purchase", "fchub-payment-plans"),
					String(days),
				);
	}

	return config.due_rule_value || __("Not set", "fchub-payment-plans");
}

function pastDueDateNote(config: ProductPlanConfig): string | undefined {
	if (config.due_rule_type !== "fixed_date") {
		return undefined;
	}

	const dueDate = config.due_rule_value.trim().match(/^(\d{4}-\d{2}-\d{2})/)?.[1];
	if (!dueDate || dueDate >= todayIsoDate()) {
		return undefined;
	}

	switch (config.late_purchase_policy) {
		case "pay_full_now":
			return __("Due date has passed — new orders will pay in full.", "fchub-payment-plans");
		case "block_checkout":
			return __("Due date has passed — checkout will be blocked.", "fchub-payment-plans");
		case "deposit_with_immediate_balance_link":
			return __("Due date has passed — deposit plus immediate balance link.", "fchub-payment-plans");
		default:
			return __("Due date has passed.", "fchub-payment-plans");
	}
}

function todayIsoDate(): string {
	const now = new Date();
	const year = now.getFullYear();
	const month = String(now.getMonth() + 1).padStart(2, "0");
	const day = String(now.getDate()).padStart(2, "0");

	return `${year}-${month}-${day}`;
}
