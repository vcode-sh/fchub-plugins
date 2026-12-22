import type { SIMPLE_DUE_RULE_TYPES } from "@/api/schemas";

export type SimpleDueRuleType = (typeof SIMPLE_DUE_RULE_TYPES)[number];

export interface DueRuleOption {
	label: string;
	value: SimpleDueRuleType;
}

export const DUE_RULE_OPTIONS: DueRuleOption[] = [
	{ label: "Fixed date", value: "fixed_date" },
	{ label: "Days after purchase", value: "days_after_purchase" },
];

export const DEFAULT_DAYS_AFTER_PURCHASE = 30;
export const MIN_DAYS_AFTER_PURCHASE = 1;
export const MAX_DAYS_AFTER_PURCHASE = 365;

export function fixedDueDateValue(value: string): string {
	const match = value.trim().replace("T", " ").match(/^(\d{4}-\d{2}-\d{2})/);

	return match?.[1] ?? "";
}

export function fixedDueDateFromInput(value: string): string {
	return fixedDueDateValue(value);
}

export function normaliseDaysAfterPurchase(value: unknown, fallback = DEFAULT_DAYS_AFTER_PURCHASE): number {
	if (typeof value === "string" && value.trim() === "") {
		return fallback;
	}

	const parsed = Number(value);
	const integer = Number.isFinite(parsed) ? Math.round(parsed) : fallback;

	return Math.max(MIN_DAYS_AFTER_PURCHASE, Math.min(MAX_DAYS_AFTER_PURCHASE, integer));
}

export function defaultDueRuleValue(rule: SimpleDueRuleType, currentValue: string): string {
	if (rule === "days_after_purchase") {
		return String(normaliseDaysAfterPurchase(currentValue));
	}

	return fixedDueDateValue(currentValue);
}
