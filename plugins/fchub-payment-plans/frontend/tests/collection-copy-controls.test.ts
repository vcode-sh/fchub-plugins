import { describe, expect, it } from "vitest";

import { createDefaultConfig } from "@/api/schemas";
import {
	collectionModeLabel,
	DEFAULT_CHECKOUT_DISCLOSURE,
	DEFAULT_CUSTOMER_CONSENT_TEXT,
	isAutomaticCollectionMode,
	normaliseDayList,
	toggleDay,
	withRecommendedCopy,
} from "@/app/collection-copy-controls";

describe("collection and copy controls", () => {
	it("maps all collection modes to labels and falls back gracefully on unknown slugs", () => {
		expect(collectionModeLabel("manual_only")).toBe(
			"Send a balance payment link",
		);
		expect(collectionModeLabel("prefer_auto")).toBe(
			"Try automatic collection first",
		);
		expect(collectionModeLabel("require_auto")).toBe(
			"Require automatic collection",
		);
		expect(collectionModeLabel("custom_future_mode")).toBe(
			"custom future mode",
		);
	});

	it("detects automatic collection modes strictly", () => {
		expect(isAutomaticCollectionMode("manual_only")).toBe(false);
		expect(isAutomaticCollectionMode("prefer_auto")).toBe(true);
		expect(isAutomaticCollectionMode("require_auto")).toBe(true);
		expect(isAutomaticCollectionMode("")).toBe(false);
		expect(isAutomaticCollectionMode("unknown")).toBe(false);
	});

	it("normalises string and array day lists by filtering invalid values and deduplicating", () => {
		expect(normaliseDayList("14, 7, 1, nope, -3, 2.5, 7")).toEqual([14, 7, 1]);
		expect(normaliseDayList([14, 0, -1, 7, 14, Number.NaN])).toEqual([
			14, 0, 7,
		]);
		expect(normaliseDayList("")).toEqual([]);
		expect(normaliseDayList("   ,  ")).toEqual([]);
		expect(normaliseDayList([])).toEqual([]);
		expect(toggleDay([14, 7], 1)).toEqual([14, 7, 1]);
		expect(toggleDay([14, 7, 1], 7)).toEqual([14, 1]);
		expect(toggleDay([7], 7)).toEqual([]);
	});

	it("fills blank copy with defaults while preserving existing custom merchant copy", () => {
		const filled = withRecommendedCopy({
			...createDefaultConfig(),
			checkout_disclosure: "   ",
			customer_consent_text: "",
		});
		expect(filled.checkout_disclosure).toBe(DEFAULT_CHECKOUT_DISCLOSURE);
		expect(filled.customer_consent_text).toBe(DEFAULT_CUSTOMER_CONSENT_TEXT);

		const preserved = withRecommendedCopy({
			...createDefaultConfig(),
			checkout_disclosure: "Custom checkout terms.",
			customer_consent_text: "Custom automatic billing consent.",
		});
		expect(preserved.checkout_disclosure).toBe("Custom checkout terms.");
		expect(preserved.customer_consent_text).toBe(
			"Custom automatic billing consent.",
		);
	});
});
