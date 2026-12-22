import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import {
	createDefaultConfig,
	type ProductPlanConfig,
	type ProductPlanProduct,
} from "@/api/schemas";
import { buildPlanPreview } from "@/app/plan-preview";

function makeConfig(
	overrides: Partial<ProductPlanConfig> = {},
): ProductPlanConfig {
	return {
		...createDefaultConfig("Europe/Warsaw"),
		enabled: true,
		plan_label: "Autumn trip",
		due_rule_type: "fixed_date",
		due_rule_value: "2026-09-15",
		deposit_type: "fixed",
		deposit_amount: 20000,
		deposit_percent: 25,
		balance_mode: "remaining",
		fixed_balance_amount: 0,
		collection_mode: "prefer_auto",
		allow_early_payment: true,
		payment_link_ttl_days: 30,
		...overrides,
	};
}

function makeProduct(
	overrides: Partial<ProductPlanProduct> = {},
): ProductPlanProduct {
	return {
		id: 42,
		price: 100000,
		min_price: 100000,
		max_price: 100000,
		price_label: "1,000.00",
		currency: "USD",
		variation_type: "simple",
		variations: [],
		...overrides,
	};
}

describe("buildPlanPreview", () => {
	beforeEach(() => {
		vi.useFakeTimers();
		vi.setSystemTime(new Date("2026-08-01T12:00:00Z"));
	});

	afterEach(() => {
		vi.useRealTimers();
	});

	it("computes fixed deposit with remaining and fixed balance modes using product currency", () => {
		const remaining = buildPlanPreview(
			makeConfig({
				deposit_type: "fixed",
				deposit_amount: 20000,
				balance_mode: "remaining",
			}),
			"en-US",
			makeProduct({
				price: 80000,
				min_price: 80000,
				max_price: 80000,
				currency: "USD",
			}),
		);

		expect(remaining.headline).toBe("Autumn trip");
		expect(remaining.rows[0]).toEqual({
			label: "Deposit today",
			value: "$200.00",
		});
		expect(remaining.rows[1]).toEqual({ label: "Balance", value: "$600.00" });
		expect(remaining.rows[2]?.value).toContain("September 15, 2026");
		expect(remaining.rows[4]).toEqual({
			label: "Balance access",
			value: "Payable immediately after deposit",
		});
		expect(remaining.rows[5]).toEqual({
			label: "Link expiry",
			value: "30 days",
		});
		expect(remaining.warning).toBeUndefined();
		expect(remaining.note).toBeUndefined();

		const fixedBalance = buildPlanPreview(
			makeConfig({
				deposit_type: "fixed",
				deposit_amount: 20000,
				balance_mode: "fixed",
				fixed_balance_amount: 35000,
			}),
			"en-US",
			makeProduct({
				price: 80000,
				min_price: 80000,
				max_price: 80000,
				currency: "USD",
			}),
		);
		expect(fixedBalance.rows[0]?.value).toBe("$200.00");
		expect(fixedBalance.rows[1]?.value).toBe("$350.00");
	});

	it("floors percent deposits to match PHP QuoteCalculator on odd-cent prices", () => {
		// 33% of 10001 minor => Math.floor(3300.33) = 3300 ($33.00), balance = 6701 ($67.01).
		const rounded = buildPlanPreview(
			makeConfig({ deposit_type: "percent", deposit_percent: 33 }),
			"en-US",
			makeProduct({
				price: 10001,
				min_price: 10001,
				max_price: 10001,
				currency: "USD",
			}),
		);
		expect(rounded.rows[0]?.value).toBe("$33.00 (33%)");
		expect(rounded.rows[1]?.value).toBe("$67.01");

		// IEEE-754 edge cases: 29% of 100 => 29 (not 28), 57% of 10000 => 5700 (not 5699).
		const ieee29 = buildPlanPreview(
			makeConfig({ deposit_type: "percent", deposit_percent: 29 }),
			"en-US",
			makeProduct({ price: 100, min_price: 100, max_price: 100, currency: "USD" }),
		);
		expect(ieee29.rows[0]?.value).toBe("$0.29 (29%)");
		expect(ieee29.rows[1]?.value).toBe("$0.71");

		const ieee57 = buildPlanPreview(
			makeConfig({ deposit_type: "percent", deposit_percent: 57 }),
			"en-US",
			makeProduct({ price: 10000, min_price: 10000, max_price: 10000, currency: "USD" }),
		);
		expect(ieee57.rows[0]?.value).toBe("$57.00 (57%)");
		expect(ieee57.rows[1]?.value).toBe("$43.00");
	});

	it("formats variable-price ranges for percent and fixed deposits", () => {
		const variableProduct = makeProduct({
			price: 50000,
			min_price: 50000,
			max_price: 120000,
			currency: "USD",
			variation_type: "simple_variations",
		});

		const percentPreview = buildPlanPreview(
			makeConfig({ deposit_type: "percent", deposit_percent: 20 }),
			"en-US",
			variableProduct,
		);
		expect(percentPreview.rows[0]?.value).toBe("$100.00 – $240.00 (20%)");
		expect(percentPreview.rows[1]?.value).toBe("$400.00 – $960.00");

		const fixedPreview = buildPlanPreview(
			makeConfig({ deposit_type: "fixed", deposit_amount: 10000 }),
			"en-US",
			variableProduct,
		);
		expect(fixedPreview.rows[0]?.value).toBe("$100.00");
		expect(fixedPreview.rows[1]?.value).toBe("$400.00 – $1,100.00");
	});

	it("falls back cleanly when product price is unavailable or zero", () => {
		const percentNoPrice = buildPlanPreview(
			makeConfig({
				plan_label: "   ",
				deposit_type: "percent",
				deposit_percent: 40,
				balance_mode: "remaining",
			}),
			"en-US",
		);
		expect(percentNoPrice.headline).toBe("Payment plan");
		expect(percentNoPrice.rows[0]?.value).toBe("40% of product price");
		expect(percentNoPrice.rows[1]?.value).toBe("Remaining balance");

		const fixedNoPrice = buildPlanPreview(
			makeConfig({
				deposit_type: "fixed",
				deposit_amount: 15000,
				balance_mode: "fixed",
				fixed_balance_amount: 25000,
			}),
			"en-US",
			makeProduct({ price: 0, min_price: 0, max_price: 0, currency: "USD" }),
		);
		expect(fixedNoPrice.rows[0]?.value).toBe("$150.00");
		expect(fixedNoPrice.rows[1]?.value).toBe("$250.00");
	});

	it("formats due rules across singular, plural, zero, negative, and missing values", () => {
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "days_after_purchase",
					due_rule_value: "30",
				}),
				"en-US",
			).rows[2]?.value,
		).toBe("30 days after purchase");
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "days_after_purchase",
					due_rule_value: "1",
				}),
				"en-US",
			).rows[2]?.value,
		).toBe("1 day after purchase");
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "days_after_purchase",
					due_rule_value: "0",
				}),
				"en-US",
			).rows[2]?.value,
		).toBe("Not set");
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "days_after_purchase",
					due_rule_value: "-5",
				}),
				"en-US",
			).rows[2]?.value,
		).toBe("Not set");
		expect(
			buildPlanPreview(
				makeConfig({ due_rule_type: "fixed_date", due_rule_value: "" }),
				"en-US",
			).rows[2]?.value,
		).toBe("Not set");
	});

	it("shows balance access and link expiry only when manual links can be issued", () => {
		const manual = buildPlanPreview(
			makeConfig({
				collection_mode: "manual_only",
				allow_early_payment: false,
				payment_link_ttl_days: 1,
			}),
			"en-US",
		);
		expect(
			manual.rows.find((row) => row.label === "Balance access")?.value,
		).toBe("Blocked until the due date");
		expect(manual.rows.find((row) => row.label === "Link expiry")?.value).toBe(
			"1 day",
		);

		const preferAuto = buildPlanPreview(
			makeConfig({ collection_mode: "prefer_auto" }),
			"en-US",
		);
		expect(preferAuto.rows.map((row) => row.label)).toContain("Balance access");
		expect(preferAuto.rows.map((row) => row.label)).toContain("Link expiry");

		const requireAuto = buildPlanPreview(
			makeConfig({ collection_mode: "require_auto" }),
			"en-US",
		);
		expect(requireAuto.rows.map((row) => row.label)).not.toContain(
			"Balance access",
		);
		expect(requireAuto.rows.map((row) => row.label)).not.toContain(
			"Link expiry",
		);
	});

	it("warns when an enabled plan has a deposit meeting or exceeding the product or lowest variation price", () => {
		const simpleWarning = buildPlanPreview(
			makeConfig({
				enabled: true,
				deposit_type: "fixed",
				deposit_amount: 50000,
			}),
			"en-US",
			makeProduct({ price: 50000, min_price: 50000, max_price: 50000 }),
		);
		expect(simpleWarning.warning).toBe(
			"Deposit meets or exceeds the product price.",
		);

		const variableWarning = buildPlanPreview(
			makeConfig({
				enabled: true,
				deposit_type: "fixed",
				deposit_amount: 60000,
			}),
			"en-US",
			makeProduct({ price: 50000, min_price: 50000, max_price: 100000 }),
		);
		expect(variableWarning.warning).toBe(
			"Deposit meets or exceeds the lowest variation price.",
		);

		const disabledNoWarning = buildPlanPreview(
			makeConfig({
				enabled: false,
				deposit_type: "fixed",
				deposit_amount: 60000,
			}),
			"en-US",
			makeProduct({ price: 50000, min_price: 50000, max_price: 50000 }),
		);
		expect(disabledNoWarning.warning).toBeUndefined();
	});

	it("adds a past-due note only for fixed dates strictly before today", () => {
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "fixed_date",
					due_rule_value: "2026-07-31",
					late_purchase_policy: "pay_full_now",
				}),
				"en-US",
			).note,
		).toBe("Due date has passed — new orders will pay in full.");

		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "fixed_date",
					due_rule_value: "2026-07-01",
					late_purchase_policy: "block_checkout",
				}),
				"en-US",
			).note,
		).toBe("Due date has passed — checkout will be blocked.");

		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "fixed_date",
					due_rule_value: "2026-07-01",
					late_purchase_policy: "deposit_with_immediate_balance_link",
				}),
				"en-US",
			).note,
		).toBe("Due date has passed — deposit plus immediate balance link.");

		// Today (2026-08-01) and relative days rules must not trigger a past-due note.
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "fixed_date",
					due_rule_value: "2026-08-01",
					late_purchase_policy: "pay_full_now",
				}),
				"en-US",
			).note,
		).toBeUndefined();
		expect(
			buildPlanPreview(
				makeConfig({
					due_rule_type: "days_after_purchase",
					due_rule_value: "14",
				}),
				"en-US",
			).note,
		).toBeUndefined();
	});

	it("previews selected variations, warns for subscriptions/oversized deposits, and falls back for unknown variation IDs", () => {
		const variableProduct = makeProduct({
			price: 50000,
			min_price: 50000,
			max_price: 150000,
			currency: "USD",
			variation_type: "simple_variations",
			variations: [
				{ id: 101, title: "Standard", price: 50000, payment_type: "onetime" },
				{ id: 102, title: "VIP", price: 150000, payment_type: "onetime" },
				{
					id: 103,
					title: "Monthly Club",
					price: 9900,
					payment_type: "subscription",
				},
			],
		});

		const vipPreview = buildPlanPreview(
			makeConfig({ deposit_type: "fixed", deposit_amount: 60000 }),
			"en-US",
			variableProduct,
			102,
		);
		expect(vipPreview.rows[0]?.value).toBe("$600.00");
		expect(vipPreview.rows[1]?.value).toBe("$900.00");
		expect(vipPreview.warning).toBeUndefined();

		const standardWarning = buildPlanPreview(
			makeConfig({ deposit_type: "fixed", deposit_amount: 60000 }),
			"en-US",
			variableProduct,
			101,
		);
		expect(standardWarning.warning).toBe(
			"Deposit meets or exceeds the selected variation price.",
		);

		const subPreview = buildPlanPreview(
			makeConfig({ deposit_type: "fixed", deposit_amount: 10000 }),
			"en-US",
			variableProduct,
			103,
		);
		expect(subPreview.rows[0]?.value).toBe("Not applicable");
		expect(subPreview.rows[1]?.value).toBe("Skipped (subscription)");
		expect(subPreview.warning).toContain(
			"Subscription variations cannot use a payment plan",
		);

		// Unknown variation ID falls back to the product min-max range.
		const unknownVar = buildPlanPreview(
			makeConfig({ deposit_type: "fixed", deposit_amount: 10000 }),
			"en-US",
			variableProduct,
			999,
		);
		expect(unknownVar.rows[1]?.value).toBe("$400.00 – $1,400.00");
	});
});
