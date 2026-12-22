import type { ProductPlanConfig } from "@/api/schemas";

export interface ChoiceOption {
	value: string;
	label: string;
	description: string;
}

export const DEFAULT_CHECKOUT_DISCLOSURE =
	"Pay a deposit today. The remaining balance is due later according to this product's payment plan.";

export const DEFAULT_CUSTOMER_CONSENT_TEXT =
	"I authorise the remaining balance to be collected automatically on the balance due date when my selected payment method supports it.";

export const COLLECTION_MODE_OPTIONS: ChoiceOption[] = [
	{
		value: "manual_only",
		label: "Send a balance payment link",
		description: "Collect deposit now, then email a FluentCart payment link for the balance.",
	},
	{
		value: "prefer_auto",
		label: "Try automatic collection first",
		description: "Charge automatically when supported; fall back to a payment link otherwise.",
	},
	{
		value: "require_auto",
		label: "Require automatic collection",
		description: "Allow checkout only when the chosen gateway supports automatic billing.",
	},
];

export const LATE_PURCHASE_POLICY_OPTIONS: ChoiceOption[] = [
	{
		value: "pay_full_now",
		label: "Pay in full instead",
		description: "Charge the full product price at checkout.",
	},
	{
		value: "block_checkout",
		label: "Block checkout",
		description: "Prevent purchases after the due date.",
	},
	{
		value: "deposit_with_immediate_balance_link",
		label: "Deposit + link now",
		description: "Take the deposit and email the balance link immediately.",
	},
];

export const REMINDER_DAY_PRESETS = [14, 7, 3, 1];
export const OVERDUE_DAY_PRESETS = [1, 3, 7, 14];
export const RETRY_DAY_PRESETS = [1, 3, 7];

export function collectionModeLabel(value: string): string {
	return COLLECTION_MODE_OPTIONS.find((option) => option.value === value)?.label ?? value.replace(/_/g, " ");
}

export function isAutomaticCollectionMode(value: string): boolean {
	return value === "prefer_auto" || value === "require_auto";
}

export function normaliseDayList(value: string | number[]): number[] {
	const items = Array.isArray(value) ? value : value.split(",");

	return items
		.map((item) => String(item).trim())
		.filter((item) => item !== "")
		.map((item) => Number(item))
		.filter((item) => Number.isInteger(item) && item >= 0)
		.filter((item, index, values) => values.indexOf(item) === index);
}

export function toggleDay(days: number[], day: number): number[] {
	return normaliseDayList(days.includes(day) ? days.filter((item) => item !== day) : [...days, day]);
}

export function withRecommendedCopy(config: ProductPlanConfig): ProductPlanConfig {
	return {
		...config,
		customer_consent_text: textOrDefault(config.customer_consent_text, DEFAULT_CUSTOMER_CONSENT_TEXT),
		checkout_disclosure: textOrDefault(config.checkout_disclosure, DEFAULT_CHECKOUT_DISCLOSURE),
	};
}

function textOrDefault(value: string, fallback: string): string {
	return value.trim() !== "" ? value : fallback;
}
