import { describe, expect, it } from "vitest";

import {
	DEFAULT_DEPOSIT_PERCENT,
	MAX_DEPOSIT_PERCENT,
	MIN_DEPOSIT_PERCENT,
	normaliseDepositPercent,
} from "@/app/deposit-percent-controls";

describe("deposit percent controls", () => {
	it("clamps numeric and string inputs inside the 1–99 backend range and rounds decimals", () => {
		expect(normaliseDepositPercent(-50)).toBe(MIN_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(0)).toBe(MIN_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(0.4)).toBe(MIN_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(1)).toBe(1);
		expect(normaliseDepositPercent("33.4")).toBe(33);
		expect(normaliseDepositPercent("33.6")).toBe(34);
		expect(normaliseDepositPercent("50")).toBe(50);
		expect(normaliseDepositPercent(99)).toBe(99);
		expect(normaliseDepositPercent(99.9)).toBe(MAX_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(100)).toBe(MAX_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(500)).toBe(MAX_DEPOSIT_PERCENT);
	});

	it("falls back cleanly on blank, non-numeric, and non-finite inputs", () => {
		expect(normaliseDepositPercent("")).toBe(DEFAULT_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent("   ")).toBe(DEFAULT_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent("not a number")).toBe(
			DEFAULT_DEPOSIT_PERCENT,
		);
		expect(normaliseDepositPercent(Number.NaN)).toBe(DEFAULT_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent(Number.POSITIVE_INFINITY)).toBe(
			DEFAULT_DEPOSIT_PERCENT,
		);
		expect(normaliseDepositPercent(undefined)).toBe(DEFAULT_DEPOSIT_PERCENT);
		expect(normaliseDepositPercent("", 25)).toBe(25);
	});
});
