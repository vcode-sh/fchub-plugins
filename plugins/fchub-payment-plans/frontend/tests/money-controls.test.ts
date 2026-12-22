import { describe, expect, it } from "vitest";

import {
	majorInputToMinorUnits,
	minorUnitsToMajor,
	minorUnitsToMajorInput,
	normaliseMoneyInput,
} from "@/app/money-controls";

describe("money controls", () => {
	it("converts stored minor units to major values and handles non-finite inputs safely", () => {
		expect(minorUnitsToMajor(19995)).toBe(199.95);
		expect(minorUnitsToMajorInput(20000)).toBe("200.00");
		expect(minorUnitsToMajorInput("2500")).toBe("25.00");
		expect(minorUnitsToMajor(Number.NaN)).toBe(0);
		expect(minorUnitsToMajor(Number.POSITIVE_INFINITY)).toBe(0);
		expect(minorUnitsToMajorInput("invalid")).toBe("0.00");
	});

	it("parses US/EU separators and avoids binary floating-point rounding bugs", () => {
		expect(majorInputToMinorUnits("19.99")).toBe(1999);
		expect(majorInputToMinorUnits(19.99)).toBe(1999);
		expect(majorInputToMinorUnits(0.29)).toBe(29);
		expect(majorInputToMinorUnits("100.55")).toBe(10055);
		expect(majorInputToMinorUnits("1 234,50")).toBe(123450);
		expect(majorInputToMinorUnits("1.234,56")).toBe(123456);
		expect(majorInputToMinorUnits("€2,500.75")).toBe(250075);
		expect(majorInputToMinorUnits("2500")).toBe(250000);
	});

	it("preserves intermediate decimal typing states without jumping the cursor", () => {
		expect(normaliseMoneyInput("12.")).toBe("12.");
		expect(normaliseMoneyInput("12,")).toBe("12.");
		expect(normaliseMoneyInput("12.5")).toBe("12.5");
		expect(normaliseMoneyInput("12.50")).toBe("12.50");
		expect(normaliseMoneyInput(".")).toBe(".");
		expect(normaliseMoneyInput(",")).toBe(".");
		expect(normaliseMoneyInput(".5")).toBe(".5");

		expect(majorInputToMinorUnits("12.")).toBe(1200);
		expect(majorInputToMinorUnits("12.5")).toBe(1250);
		expect(majorInputToMinorUnits(".")).toBe(0);
		expect(majorInputToMinorUnits(".5")).toBe(50);
	});

	it("truncates to two decimal places and enforces maxMinorUnits caps including zero cap", () => {
		expect(normaliseMoneyInput("345.444")).toBe("345.44");
		expect(normaliseMoneyInput("50.009")).toBe("50.00");
		expect(normaliseMoneyInput("999.99", { maxMinorUnits: 180000 })).toBe(
			"999.99",
		);
		expect(normaliseMoneyInput("1800.", { maxMinorUnits: 180000 })).toBe(
			"1800.",
		);
		expect(normaliseMoneyInput("1800.019", { maxMinorUnits: 180000 })).toBe(
			"1800.00",
		);
		expect(majorInputToMinorUnits("1800.019", { maxMinorUnits: 180000 })).toBe(
			180000,
		);
		expect(majorInputToMinorUnits(2000, { maxMinorUnits: 180000 })).toBe(
			180000,
		);
		expect(normaliseMoneyInput("5.00", { maxMinorUnits: 0 })).toBe("0.00");
		expect(majorInputToMinorUnits("5.00", { maxMinorUnits: 0 })).toBe(0);
		expect(majorInputToMinorUnits("500.00", { maxMinorUnits: null })).toBe(
			50000,
		);
	});

	it("rejects negative, empty, non-string, and non-finite inputs to zero", () => {
		expect(normaliseMoneyInput("")).toBe("");
		expect(normaliseMoneyInput("-12.00")).toBe("");
		expect(normaliseMoneyInput(null)).toBe("");
		expect(majorInputToMinorUnits("")).toBe(0);
		expect(majorInputToMinorUnits("-12.00")).toBe(0);
		expect(majorInputToMinorUnits(-50)).toBe(0);
		expect(majorInputToMinorUnits(Number.NaN)).toBe(0);
		expect(majorInputToMinorUnits(Number.POSITIVE_INFINITY)).toBe(0);
		expect(majorInputToMinorUnits("not money")).toBe(0);
	});
});
