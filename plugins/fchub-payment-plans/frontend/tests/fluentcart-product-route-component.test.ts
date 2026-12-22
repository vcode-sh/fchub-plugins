import { mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { createDefaultConfig, type ProductPlanPayload } from "@/api/schemas";
import { setAppContextForTests } from "@/app/context";
import { createFluentCartProductPlanRouteComponent } from "@/fluentcart-product-route-component";
import { setConfirmMockForTests } from "./mocks/fluentcart-ui";

function mockJsonResponse(data: unknown, status = 200): Response {
	return new Response(JSON.stringify(data), {
		status,
		headers: { "Content-Type": "application/json" },
	});
}

function makePayload(
	overrides: Partial<ProductPlanPayload> = {},
): ProductPlanPayload {
	return {
		product_id: 1996,
		product: {
			id: 1996,
			price: 50000,
			min_price: 50000,
			max_price: 50000,
			price_label: "$500.00",
			currency: "USD",
			variation_type: "simple",
			variations: [],
		},
		config: {
			...createDefaultConfig("Europe/Warsaw"),
			enabled: true,
			plan_label: "Workshop deposit",
			due_rule_type: "fixed_date",
			due_rule_value: "2026-09-15",
			deposit_type: "fixed",
			deposit_amount: 10000,
			collection_mode: "manual_only",
		},
		...overrides,
	};
}

const elementStubs = {
	"el-switch": {
		props: ["modelValue", "ariaLabel"],
		emits: ["update:modelValue"],
		template:
			"<input type='checkbox' :aria-label='ariaLabel || $attrs[\"aria-label\"]' :checked='Boolean(modelValue)' @change=\"$emit('update:modelValue', $event.target.checked)\" />",
	},
	"el-date-picker": {
		props: ["modelValue"],
		emits: ["update:modelValue"],
		template:
			"<input type='text' aria-label='Balance due date' :value='modelValue' @input=\"$emit('update:modelValue', $event.target.value)\" />",
	},
	"el-button": {
		props: ["disabled", "loading", "type", "size"],
		emits: ["click"],
		template:
			"<button type='button' :disabled='Boolean(disabled)' @click=\"$emit('click')\"><slot /></button>",
	},
};

function mountProductTab(productId = 1996) {
	const Component = createFluentCartProductPlanRouteComponent();
	return mount(Component, {
		props: { productId },
		global: {
			stubs: elementStubs,
		},
	});
}

describe("FluentCart product Payment Plan tab", () => {
	beforeEach(() => {
		setAppContextForTests({
			nonce: "nonce-wp_rest",
			restRoot: "https://shop.test/wp-json/fchub-payment-plans/v1/",
			locale: "en_US",
			siteTimezone: "Europe/Warsaw",
		});
		setConfirmMockForTests(null);
	});

	afterEach(() => {
		setAppContextForTests(null);
		setConfirmMockForTests(null);
		vi.restoreAllMocks();
	});

	it("loads product config, tracks dirty state, and saves via button and Cmd/Ctrl+S shortcut", async () => {
		const initial = makePayload();
		const savedBodies: Array<{ config?: Record<string, unknown> }> = [];
		const fetchMock = vi.fn(async (_url: string | URL, init?: RequestInit) => {
			if (init?.method === "PUT") {
				const body = JSON.parse(String(init.body ?? "{}")) as {
					config?: Record<string, unknown>;
				};
				savedBodies.push(body);
				const nextConfig = (body.config ??
					initial.config) as ProductPlanPayload["config"];
				return mockJsonResponse({
					data: { ...initial, config: nextConfig },
				});
			}
			return mockJsonResponse({ data: initial });
		});
		vi.stubGlobal("fetch", fetchMock);

		const wrapper = mountProductTab(1996);
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Workshop deposit");
			expect(wrapper.text()).toContain("$400.00");
		});

		const vm = wrapper.vm as unknown as { isDirty: boolean };
		expect(vm.isDirty).toBe(false);
		expect(wrapper.text()).not.toContain("Unsaved changes");

		// Edit deposit amount -> becomes dirty and updates live summary.
		const depositInput = wrapper.get('input[aria-label="Deposit amount"]');
		await depositInput.setValue("150.00");

		expect(vm.isDirty).toBe(true);
		expect(wrapper.text()).toContain("Unsaved changes");
		expect(wrapper.text()).toContain("$150.00");
		expect(wrapper.text()).toContain("$350.00");

		// Save via Save button.
		const saveButton = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Save payment plan"));
		await saveButton?.trigger("click");

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Payment plan settings saved.");
		});
		expect(vm.isDirty).toBe(false);
		expect(savedBodies[0]?.config?.deposit_amount).toBe(15000);

		// Toggle enabled and trigger Cmd+S shortcut.
		await wrapper.get('input[aria-label="Plan enabled"]').setValue(false);
		expect(vm.isDirty).toBe(true);

		const keyEvent = new KeyboardEvent("keydown", {
			key: "s",
			metaKey: true,
			cancelable: true,
		});
		window.dispatchEvent(keyEvent);
		expect(keyEvent.defaultPrevented).toBe(true);

		await vi.waitFor(() => {
			expect(vm.isDirty).toBe(false);
		});
		expect(savedBodies[1]?.config?.enabled).toBe(false);

		wrapper.unmount();
	});

	it("preserves decimal typing, clamps variable product deposit to max_price, and previews selected variations", async () => {
		const variablePayload = makePayload({
			product_id: 2020,
			product: {
				id: 2020,
				price: 10000,
				min_price: 10000,
				max_price: 50000,
				price_label: "$100.00 – $500.00",
				currency: "USD",
				variation_type: "simple_variations",
				variations: [
					{ id: 1, title: "Basic", price: 10000, payment_type: "onetime" },
					{ id: 2, title: "Pro", price: 50000, payment_type: "onetime" },
					{
						id: 3,
						title: "Monthly",
						price: 5000,
						payment_type: "subscription",
					},
				],
			},
			config: {
				...createDefaultConfig("UTC"),
				enabled: true,
				deposit_type: "fixed",
				deposit_amount: 5000,
				collection_mode: "manual_only",
			},
		});
		vi.stubGlobal(
			"fetch",
			vi.fn(async () => mockJsonResponse({ data: variablePayload })),
		);

		const wrapper = mountProductTab(2020);
		await vi.waitFor(() => {
			expect(
				wrapper.find('select[aria-label="Preview variation"]').exists(),
			).toBe(true);
		});

		const depositInput = wrapper.get('input[aria-label="Deposit amount"]');

		// Intermediate decimal stays intact while typing.
		await depositInput.setValue("12.");
		expect((depositInput.element as HTMLInputElement).value).toBe("12.");

		// $200 exceeds min_price ($100) but stays valid against max_price ($500).
		await depositInput.setValue("200.00");
		expect((depositInput.element as HTMLInputElement).value).toBe("200.00");

		// Exceeding max_price ($500) clamps down to $500.00.
		await depositInput.setValue("999.99");
		expect((depositInput.element as HTMLInputElement).value).toBe("500.00");

		await depositInput.setValue("200.00");

		// Switch variation preview to Pro ($500) -> $200 deposit, $300 balance, no warning.
		const variationSelect = wrapper.get(
			'select[aria-label="Preview variation"]',
		);
		await variationSelect.setValue("2");
		expect(wrapper.text()).toContain("$200.00");
		expect(wrapper.text()).toContain("$300.00");
		expect(wrapper.text()).not.toContain(
			"Deposit meets or exceeds the selected variation price.",
		);

		// Switch variation preview to Basic ($100) -> oversized deposit warning.
		await variationSelect.setValue("1");
		expect(wrapper.text()).toContain(
			"Deposit meets or exceeds the selected variation price.",
		);

		// Switch variation preview to Monthly subscription -> skipped warning.
		await variationSelect.setValue("3");
		expect(wrapper.text()).toContain("Skipped (subscription)");

		// Switch to percent deposit and verify 100 clamps to 99 on blur.
		const percentBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().trim() === "Percent");
		await percentBtn?.trigger("click");

		const percentInput = wrapper.get('input[aria-label="Deposit percent"]');
		await percentInput.setValue("100");
		await percentInput.trigger("blur");
		expect((percentInput.element as HTMLInputElement).value).toBe("99");

		wrapper.unmount();
	});

	it("opens Advanced Options on the exact tab containing a 422 field validation error", async () => {
		const initial = makePayload();
		vi.stubGlobal(
			"fetch",
			vi.fn(async (_url: string | URL, init?: RequestInit) => {
				if (init?.method === "PUT") {
					return mockJsonResponse(
						{
							message: "Please fix highlighted fields.",
							data: {
								fields: {
									plan_label: "Plan label is required.",
								},
							},
						},
						422,
					);
				}
				return mockJsonResponse({ data: initial });
			}),
		);

		const wrapper = mountProductTab(1996);
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Workshop deposit");
		});

		const details = wrapper.get("details");
		expect(details.attributes("open")).toBeUndefined();

		const saveButton = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Save payment plan"));
		await saveButton?.trigger("click");

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Plan label is required.");
		});

		// Advanced section expanded and switched to the "Labels & copy" tab automatically.
		expect(details.attributes("open")).toBeDefined();
		const copyTab = wrapper
			.findAll('button[role="tab"]')
			.find((btn) => btn.text().includes("Labels"));
		expect(copyTab?.attributes("aria-selected")).toBe("true");

		// Editing plan_label clears the field error immediately.
		const labelInput = wrapper.get("#pp-plan-label");
		await labelInput.setValue("Early Bird Deposit");
		expect(wrapper.text()).not.toContain("Plan label is required.");

		wrapper.unmount();
	});

	it("protects unsaved changes via beforeunload and beforeRouteLeave confirmation guard", async () => {
		const initial = makePayload();
		vi.stubGlobal(
			"fetch",
			vi.fn(async () => mockJsonResponse({ data: initial })),
		);

		const wrapper = mountProductTab(1996);
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Workshop deposit");
		});

		const vm = wrapper.vm as unknown as {
			confirmRouteLeave: () => Promise<boolean>;
		};

		// Clean state -> beforeunload not prevented, confirmRouteLeave immediately allows navigation.
		const cleanUnload = new Event("beforeunload", {
			cancelable: true,
		}) as BeforeUnloadEvent;
		window.dispatchEvent(cleanUnload);
		expect(cleanUnload.defaultPrevented).toBe(false);
		await expect(vm.confirmRouteLeave()).resolves.toBe(true);

		// Make form dirty.
		await wrapper.get('input[aria-label="Deposit amount"]').setValue("180.00");

		const dirtyUnload = new Event("beforeunload", {
			cancelable: true,
		}) as BeforeUnloadEvent;
		window.dispatchEvent(dirtyUnload);
		expect(dirtyUnload.defaultPrevented).toBe(true);

		// Rejecting confirmation keeps user on the tab.
		setConfirmMockForTests(() => Promise.reject(new Error("cancel")));
		await expect(vm.confirmRouteLeave()).resolves.toBe(false);

		// Confirming allows leaving the tab.
		setConfirmMockForTests(() => Promise.resolve("confirm"));
		await expect(vm.confirmRouteLeave()).resolves.toBe(true);

		wrapper.unmount();
	});

	it("refuses to overwrite server settings when initial product load fails", async () => {
		const fetchMock = vi.fn(async () =>
			mockJsonResponse({ message: "Database offline." }, 500),
		);
		vi.stubGlobal("fetch", fetchMock);

		const wrapper = mountProductTab(1996);
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Database offline.");
		});

		const vm = wrapper.vm as unknown as { save: () => Promise<boolean> };
		await expect(vm.save()).resolves.toBe(false);
		expect(wrapper.text()).toContain("Load the product plan before saving.");
		// Only the initial GET ran; no PUT was sent.
		expect(fetchMock).toHaveBeenCalledTimes(1);

		wrapper.unmount();
	});
});
