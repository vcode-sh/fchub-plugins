import { describe, expect, it } from "vitest";

import {
	DEFAULT_DAYS_AFTER_PURCHASE,
	defaultDueRuleValue,
	fixedDueDateFromInput,
	fixedDueDateValue,
	MAX_DAYS_AFTER_PURCHASE,
	MIN_DAYS_AFTER_PURCHASE,
	normaliseDaysAfterPurchase,
} from "@/app/due-rule-controls";

describe("due-rule controls", () => {
	it("extracts YYYY-MM-DD dates from MySQL/ISO inputs and rejects malformed strings", () => {
		expect(fixedDueDateValue("2026-09-15 10:00:00")).toBe("2026-09-15");
		expect(fixedDueDateValue("  2026-09-15T14:30:00Z  ")).toBe("2026-09-15");
		expect(fixedDueDateFromInput("2026-09-15")).toBe("2026-09-15");
		expect(fixedDueDateValue("not-a-date")).toBe("");
		expect(fixedDueDateValue("15-09-2026")).toBe("");
		expect(fixedDueDateValue("")).toBe("");
	});

	it("clamps day offsets inside 1–365 and falls back on blank or non-finite inputs", () => {
		expect(normaliseDaysAfterPurchase(-10)).toBe(MIN_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase("0")).toBe(MIN_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase("1")).toBe(1);
		expect(normaliseDaysAfterPurchase("14.6")).toBe(15);
		expect(normaliseDaysAfterPurchase("365")).toBe(MAX_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase("999")).toBe(MAX_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase("")).toBe(DEFAULT_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase("   ")).toBe(DEFAULT_DAYS_AFTER_PURCHASE);
		expect(normaliseDaysAfterPurchase(Number.NaN)).toBe(
			DEFAULT_DAYS_AFTER_PURCHASE,
		);
		expect(normaliseDaysAfterPurchase(Number.POSITIVE_INFINITY, 14)).toBe(14);
	});

	it("normalizes values when switching between fixed_date and days_after_purchase", () => {
		expect(defaultDueRuleValue("fixed_date", "2026-09-15 10:00:00")).toBe(
			"2026-09-15",
		);
		expect(defaultDueRuleValue("fixed_date", "30")).toBe("");
		expect(defaultDueRuleValue("days_after_purchase", "45")).toBe("45");
		expect(defaultDueRuleValue("days_after_purchase", "2026-09-15")).toBe("30");
		expect(defaultDueRuleValue("days_after_purchase", "")).toBe("30");
	});
});
