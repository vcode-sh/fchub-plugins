import { afterEach, describe, expect, it } from "vitest";

import type { Schedule } from "@/api/schemas";
import { setAppContextForTests } from "@/app/context";
import {
	fluentCartOrderUrl,
	fluentCartPaymentSettingsUrl,
	fluentCartProductUrl,
} from "@/app/fluentcart-links";
import {
	formatCollectionBehaviour,
	formatCollectionEngine,
	formatGateway,
	formatProofResult,
	formatShortDate,
	formatStatusLabel,
	isFinalStatus,
	needsAttentionStatus,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatDate, formatDateTime, formatMoney } from "@/app/intl";

function makeSchedule(overrides: Partial<Schedule> = {}): Schedule {
	return {
		id: 7,
		uuid: "abcdef1234567890",
		status: "pending",
		collection_engine: "native_payment_link",
		currency: "EUR",
		deposit_amount: 10000,
		balance_amount: 20000,
		due_at_local: "2026-09-15 09:00:00",
		due_at_gmt: "2026-09-15 07:00:00",
		due_timezone: "Europe/Warsaw",
		...overrides,
	};
}

describe("formatMoney", () => {
	afterEach(() => {
		setAppContextForTests(null);
	});

	it("applies all four symbol positions, negative signs, separators, and zero-decimal currencies", () => {
		setAppContextForTests({
			currencyFormat: {
				code: "PLN",
				symbol: "zł",
				position: "after_space",
				decimalSeparator: ",",
				thousandSeparator: " ",
				decimals: 2,
			},
		});

		expect(formatMoney(123456, "PLN", "pl-PL")).toBe("1 234,56 zł");
		expect(formatMoney(123456, "pln", "en-US")).toBe("1 234,56 zł");
		expect(formatMoney(-1500, "PLN", "pl-PL")).toBe("-15,00 zł");
		expect(formatMoney(Number.NaN, "PLN", "pl-PL")).toBe("0,00 zł");

		expect(
			formatMoney(150000, "JPY", "en-US", {
				code: "JPY",
				symbol: "¥",
				position: "before",
				decimalSeparator: ".",
				thousandSeparator: ",",
				decimals: 0,
			}),
		).toBe("¥1,500");

		expect(
			formatMoney(250000, "EUR", "de-DE", {
				code: "EUR",
				symbol: "€",
				position: "before_space",
				decimalSeparator: ",",
				thousandSeparator: ".",
				decimals: 2,
			}),
		).toBe("€ 2.500,00");

		expect(
			formatMoney(9900, "EUR", "de-DE", {
				code: "EUR",
				symbol: "€",
				position: "after",
				decimalSeparator: ",",
				thousandSeparator: ".",
				decimals: 2,
			}),
		).toBe("99,00€");
	});

	it("falls back to Intl.NumberFormat when currency differs from currencyFormat or is empty", () => {
		setAppContextForTests({
			currencyFormat: {
				code: "PLN",
				symbol: "zł",
				position: "after_space",
				decimalSeparator: ",",
				thousandSeparator: " ",
				decimals: 2,
			},
		});

		expect(formatMoney(50000, "USD", "en-US")).toBe("$500.00");
		expect(formatMoney(150000, "KRW", "en-US")).toBe("₩1,500");
		// Empty currency falls back to active currencyFormat code.
		expect(formatMoney(5000, "", "en-US")).toBe("50,00 zł");
	});
});

describe("UTC-safe date formatting", () => {
	it("parses GMT MySQL timestamps and explicit ISO offsets without double-suffixing", () => {
		// 2026-07-01 09:00:00 UTC is 11:00 in Europe/Warsaw (UTC+2 in summer).
		const fromMysql = formatDateTime(
			"2026-07-01 09:00:00",
			"en-US",
			"Europe/Warsaw",
		);
		expect(fromMysql).toContain("July 1, 2026");
		expect(fromMysql).toContain("11:00");

		const fromIsoOffset = formatDateTime(
			"2026-07-01T11:00:00+02:00",
			"en-US",
			"Europe/Warsaw",
		);
		expect(fromIsoOffset).toContain("July 1, 2026");
		expect(fromIsoOffset).toContain("11:00");

		expect(formatDateTime(null, "en-US")).toBe("Not set");
		expect(formatDateTime("not-a-date", "en-US")).toBe("not-a-date");
	});

	it("formats date-only strings in UTC without timezone day-shifts", () => {
		expect(formatDate("2026-09-15", "en-US")).toBe("September 15, 2026");
		expect(formatDate(null, "en-US")).toBe("Not set");
		expect(formatDate("invalid", "en-US")).toBe("invalid");

		expect(formatShortDate("2026-09-15", "en-US")).toBe("Sep 15, 2026");
		expect(formatShortDate("2026-09-15 00:00:00", "en-US")).toBe(
			"Sep 15, 2026",
		);
		expect(formatShortDate(null, "en-US")).toBe("—");
		expect(formatShortDate("invalid-date-string", "en-US")).toBe("invalid-da");
	});
});

describe("schedule status classification, display helpers, and deep links", () => {
	afterEach(() => {
		setAppContextForTests(null);
	});

	it("keeps final and attention status buckets mutually exclusive", () => {
		const final = ["paid", "canceled"];
		const attention = [
			"due",
			"overdue",
			"manual_required",
			"retry_scheduled",
			"failed",
			"expired",
		];
		const passiveActive = ["pending", "auto_scheduled", "processing"];

		for (const status of final) {
			expect(isFinalStatus(status)).toBe(true);
			expect(needsAttentionStatus(status)).toBe(false);
		}
		for (const status of attention) {
			expect(isFinalStatus(status)).toBe(false);
			expect(needsAttentionStatus(status)).toBe(true);
		}
		for (const status of passiveActive) {
			expect(isFinalStatus(status)).toBe(false);
			expect(needsAttentionStatus(status)).toBe(false);
		}
	});

	it("resolves schedule titles, refs, and fallback slug formatting cleanly", () => {
		expect(
			scheduleTitle(
				makeSchedule({ product_title: "Summer Camp", plan_label: "Deposit" }),
			),
		).toBe("Summer Camp");
		expect(
			scheduleTitle(
				makeSchedule({ product_title: "  ", plan_label: "Early Bird" }),
			),
		).toBe("Early Bird");
		expect(
			scheduleTitle(
				makeSchedule({ id: 42, product_title: "", plan_label: "" }),
			),
		).toBe("Schedule #42");
		expect(
			scheduleTitle(
				makeSchedule({
					id: 0,
					uuid: "abcdef129999",
					product_title: "",
					plan_label: "",
				}),
			),
		).toBe("Schedule #abcdef12");

		expect(scheduleRef(makeSchedule({ id: 42 }))).toBe("#42");
		expect(scheduleRef(makeSchedule({ id: 0, uuid: "abcdef129999" }))).toBe(
			"#abcdef12",
		);

		expect(formatGateway("p24")).toBe("Przelewy24");
		expect(formatGateway("custom_bank_gateway")).toBe("Custom Bank Gateway");
		expect(formatGateway("")).toBe("—");

		expect(formatStatusLabel("unknown_future_state")).toBe(
			"Unknown future state",
		);
		expect(formatStatusLabel(null)).toBe("Unknown");
		expect(formatCollectionEngine("fluentcart_subscription")).toBe("Automatic");
		expect(formatCollectionEngine(null)).toBe("—");
		expect(formatCollectionBehaviour("blocked")).toBe("Blocked");
		expect(formatProofResult(null)).toBe("No orders yet");
	});

	it("builds FluentCart deep-links for orders, products, and payment settings", () => {
		setAppContextForTests({
			adminPageUrl:
				"https://shop.test/wp-admin/admin.php?page=fchub-payment-plans",
		});

		expect(fluentCartOrderUrl(42)).toBe(
			"https://shop.test/wp-admin/admin.php?page=fluent-cart#/orders/42/view",
		);
		expect(fluentCartProductUrl(99)).toBe(
			"https://shop.test/wp-admin/admin.php?page=fluent-cart#/products/99",
		);
		expect(fluentCartPaymentSettingsUrl()).toBe(
			"https://shop.test/wp-admin/admin.php?page=fluent-cart#/settings/payments",
		);
	});
});
