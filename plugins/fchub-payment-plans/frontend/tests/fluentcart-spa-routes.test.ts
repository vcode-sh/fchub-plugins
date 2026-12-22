import { mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { setAppContextForTests } from "@/app/context";
import {
	type FluentCartRoutes,
	registerFluentCartRoutes,
} from "@/fluentcart-product-route";
import PaymentPlansDashboardSpa from "@/spa/PaymentPlansDashboardSpa.vue";
import PaymentPlansGatewaysSpa from "@/spa/PaymentPlansGatewaysSpa.vue";
import PaymentPlansScheduleDetailSpa from "@/spa/PaymentPlansScheduleDetailSpa.vue";
import PaymentPlansSchedulesSpa from "@/spa/PaymentPlansSchedulesSpa.vue";
import PaymentPlansSettingsSpa from "@/spa/PaymentPlansSettingsSpa.vue";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import { setConfirmMockForTests } from "./mocks/fluentcart-ui";

function mockJsonResponse(data: unknown, status = 200): Response {
	return new Response(JSON.stringify(data), {
		status,
		headers: { "Content-Type": "application/json" },
	});
}

const elementStubs = {
	"el-button": {
		props: ["disabled", "loading", "type", "plain"],
		emits: ["click"],
		template:
			"<button type='button' :disabled='Boolean(disabled)' @click=\"$emit('click')\"><slot /></button>",
	},
	"el-switch": {
		props: ["modelValue"],
		emits: ["update:modelValue"],
		template:
			"<input type='checkbox' :checked='Boolean(modelValue)' @change=\"$emit('update:modelValue', $event.target.checked)\" />",
	},
	"el-date-picker": {
		props: ["modelValue"],
		emits: ["update:modelValue"],
		template:
			"<input type='text' aria-label='New due date' :value='modelValue' @input=\"$emit('update:modelValue', $event.target.value)\" />",
	},
	"el-select": {
		props: ["modelValue"],
		emits: ["update:modelValue"],
		template:
			"<select :value='modelValue' @change=\"$emit('update:modelValue', $event.target.value)\"><slot /></select>",
	},
	"el-option": {
		props: ["value", "label"],
		template: "<option :value='value'>{{ label }}</option>",
	},
};

function routerMocks(
	path: string,
	params: Record<string, string> = {},
	query: Record<string, string> = {},
) {
	const push = vi.fn();
	const replace = vi.fn();
	return {
		push,
		replace,
		globalMocks: {
			$router: { push, replace },
			$route: { path, params, query },
		},
	};
}

describe("FluentCart native SPA routes and views", () => {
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

	it("registers all 5 top-level routes and the product child route with unique names", () => {
		const routes: FluentCartRoutes = {
			product_route: { children: [] },
		};

		registerFluentCartRoutes(routes);

		expect(routes.fchub_payment_plans?.path).toBe("/payment-plans");
		expect(routes.fchub_payment_plans_schedules?.path).toBe(
			"/payment-plans/schedules",
		);
		expect(routes.fchub_payment_plans_schedule_detail?.path).toBe(
			"/payment-plans/schedules/:uuid",
		);
		expect(routes.fchub_payment_plans_schedule_detail?.props).toBe(true);
		expect(routes.fchub_payment_plans_gateways?.path).toBe(
			"/payment-plans/gateways",
		);
		expect(routes.fchub_payment_plans_settings?.path).toBe(
			"/payment-plans/settings",
		);

		const productChildren = routes.product_route?.children ?? [];
		expect(productChildren).toHaveLength(1);
		expect(productChildren[0]?.path).toBe("payment-plan");
		expect(productChildren[0]?.props).toBe(true);

		const allNames = [
			routes.fchub_payment_plans?.name,
			routes.fchub_payment_plans_schedules?.name,
			routes.fchub_payment_plans_schedule_detail?.name,
			routes.fchub_payment_plans_gateways?.name,
			routes.fchub_payment_plans_settings?.name,
			...productChildren.map((child) => child.name),
		];
		expect(new Set(allNames).size).toBe(allNames.length);
	});

	it("navigates across SPA tabs and Products CTA from PaymentPlansSpaNav", async () => {
		const { push, globalMocks } = routerMocks("/payment-plans");
		const wrapper = mount(PaymentPlansSpaNav, {
			props: { activeTab: "dashboard" },
			global: { mocks: globalMocks },
		});

		const schedulesBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().trim() === "Schedules");
		await schedulesBtn?.trigger("click");
		expect(push).toHaveBeenCalledWith("/payment-plans/schedules");

		const productsBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Products"));
		await productsBtn?.trigger("click");
		expect(push).toHaveBeenCalledWith("/products");
	});

	it("renders dashboard metrics, navigates on tile/row clicks, and surfaces API errors", async () => {
		vi.stubGlobal(
			"fetch",
			vi.fn(async (url: string | URL) => {
				if (String(url).includes("diagnostics/gateways")) {
					return mockJsonResponse({
						data: {
							gateways: [
								{
									slug: "stripe",
									title: "Stripe",
									enabled: true,
									subscriptions_support: true,
									selected_collection_behaviour: "fluentcart_subscription",
									last_proof_result: { result: "paid", updated_at_gmt: null },
								},
								{
									slug: "disabled_gw",
									title: "Disabled GW",
									enabled: false,
									subscriptions_support: false,
									selected_collection_behaviour: "disabled",
									last_proof_result: {
										result: "not_proven",
										updated_at_gmt: null,
									},
								},
							],
						},
					});
				}
				return mockJsonResponse({
					data: {
						schedules: [
							{
								id: 1,
								uuid: "sched-123",
								status: "auto_scheduled",
								product_title: "Workshop Pass",
								customer_email: "ada@example.com",
								currency: "EUR",
								deposit_amount: 10000,
								balance_amount: 20000,
								due_at_local: "2026-08-01 12:00:00",
								payment_method: "stripe",
								collection_engine: "fluentcart_subscription",
							},
						],
						counts: { all: 1, attention: 0, active: 1, paid: 0, closed: 0 },
						summary: { outstanding_by_currency: { EUR: 20000 } },
					},
				});
			}),
		);

		const { push, globalMocks } = routerMocks("/payment-plans");
		const wrapper = mount(PaymentPlansDashboardSpa, {
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Workshop Pass");
			expect(wrapper.text()).toContain("Stripe");
		});
		// Disabled gateways are hidden in the "Active gateways" sidebar.
		expect(wrapper.text()).not.toContain("Disabled GW");

		// Clicking a metric tile navigates to the filtered schedules view.
		await wrapper.get('[data-stat-label="Needs attention"]').trigger("click");
		expect(push).toHaveBeenCalledWith({
			path: "/payment-plans/schedules",
			query: { status: "attention" },
		});

		// Clicking a schedule row navigates to its detail route.
		const rowBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Workshop Pass"));
		await rowBtn?.trigger("click");
		expect(push).toHaveBeenCalledWith("/payment-plans/schedules/sched-123");

		// API failure renders error alerts cleanly.
		vi.stubGlobal(
			"fetch",
			vi.fn(async () =>
				mockJsonResponse({ message: "Schedules unavailable." }, 500),
			),
		);
		const failed = mount(PaymentPlansDashboardSpa, {
			global: { mocks: globalMocks, stubs: elementStubs },
		});
		await vi.waitFor(() => {
			expect(failed.text()).toContain("Schedules unavailable.");
		});
	});

	it("filters, searches, paginates, and shows no-results empty state in PaymentPlansSchedulesSpa", async () => {
		const requestedUrls: string[] = [];
		vi.stubGlobal(
			"fetch",
			vi.fn(async (url: string | URL) => {
				const href = String(url);
				requestedUrls.push(href);
				if (href.includes("status=attention")) {
					return mockJsonResponse({
						data: {
							schedules: [],
							pagination: { page: 1, per_page: 25, total: 0, total_pages: 1 },
							counts: { all: 2, attention: 0, active: 2, paid: 0, closed: 0 },
						},
					});
				}
				return mockJsonResponse({
					data: {
						schedules: [
							{
								id: 10,
								uuid: "sched-page-1",
								status: "pending",
								product_title: "Alpine Retreat",
								customer_email: "alice@example.com",
								currency: "EUR",
								deposit_amount: 10000,
								balance_amount: 30000,
								due_at_local: "2026-09-15 10:00:00",
								payment_method: "stripe",
								collection_engine: "native_payment_link",
							},
						],
						pagination: { page: 1, per_page: 25, total: 30, total_pages: 2 },
						counts: { all: 30, attention: 0, active: 30, paid: 0, closed: 0 },
					},
				});
			}),
		);

		const { replace, globalMocks } = routerMocks("/payment-plans/schedules");
		const wrapper = mount(PaymentPlansSchedulesSpa, {
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Alpine Retreat");
			expect(wrapper.text()).toContain("Page 1 of 2");
		});

		// Paginate to page 2.
		const nextBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().trim() === "Next");
		await nextBtn?.trigger("click");
		expect(replace).toHaveBeenCalledWith({
			path: "/payment-plans/schedules",
			query: { page: "2" },
		});

		// Click "Needs attention" filter tab -> shows no-results empty state.
		const attentionTab = wrapper
			.findAll('button[role="tab"]')
			.find((btn) => btn.text().includes("Needs attention"));
		await attentionTab?.trigger("click");

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("No matching schedules");
		});
		expect(
			requestedUrls.some((href) => href.includes("status=attention")),
		).toBe(true);
	});

	it("supports payment link creation, rescheduling, and $confirm-gated cancellation in PaymentPlansScheduleDetailSpa", async () => {
		const baseSchedule = {
			id: 5,
			uuid: "sched-abc",
			status: "manual_required",
			product_title: "Retreat Ticket",
			currency: "USD",
			deposit_amount: 5000,
			balance_amount: 15000,
			due_at_local: "2026-09-10 10:00:00",
			due_timezone: "Europe/Warsaw",
			payment_method: "stripe",
			collection_engine: "native_payment_link",
		};
		let cancelCalls = 0;

		vi.stubGlobal(
			"fetch",
			vi.fn(async (url: string | URL, init?: RequestInit) => {
				const href = String(url);
				if (href.endsWith("/payment-link") && init?.method === "POST") {
					return mockJsonResponse({
						data: {
							payment_link: "https://shop.test/pay/token-xyz",
							schedule: baseSchedule,
						},
					});
				}
				if (href.endsWith("/reschedule") && init?.method === "POST") {
					return mockJsonResponse({
						data: {
							schedule: {
								...baseSchedule,
								due_at_local: "2026-10-20 10:00:00",
							},
						},
					});
				}
				if (href.endsWith("/cancel") && init?.method === "POST") {
					cancelCalls += 1;
					return mockJsonResponse({
						data: { schedule: { ...baseSchedule, status: "canceled" } },
					});
				}
				if (href.endsWith("/diagnostics")) {
					return mockJsonResponse({
						data: {
							diagnostics: {
								next_action:
									"Send or copy the native FluentCart balance payment link.",
								recent_events: [],
							},
						},
					});
				}
				return mockJsonResponse({ data: { schedule: baseSchedule } });
			}),
		);

		const { globalMocks } = routerMocks("/payment-plans/schedules/sched-abc", {
			uuid: "sched-abc",
		});
		const wrapper = mount(PaymentPlansScheduleDetailSpa, {
			props: { uuid: "sched-abc" },
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Retreat Ticket");
		});

		// Create payment link renders link and copy button.
		const linkBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Create payment link"));
		await linkBtn?.trigger("click");
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("https://shop.test/pay/token-xyz");
		});

		// Update due date stays disabled until date actually changes.
		const updateDateBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Update due date"));
		expect(updateDateBtn?.attributes("disabled")).toBeDefined();

		await wrapper
			.get('input[aria-label="New due date"]')
			.setValue("2026-10-20");
		expect(updateDateBtn?.attributes("disabled")).toBeUndefined();
		await updateDateBtn?.trigger("click");
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Oct 20, 2026");
		});

		// Dismissing $confirm must NOT call cancel endpoint.
		setConfirmMockForTests(() => Promise.reject(new Error("dismissed")));
		const cancelBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Cancel schedule"));
		await cancelBtn?.trigger("click");
		expect(cancelCalls).toBe(0);

		// Confirming $confirm cancels schedule and hides recovery action buttons.
		setConfirmMockForTests(() => Promise.resolve("confirm"));
		await cancelBtn?.trigger("click");
		await vi.waitFor(() => {
			expect(cancelCalls).toBe(1);
			expect(wrapper.text()).not.toContain("Create payment link");
		});
	});

	it("hides Create payment link and shows Retry charge for automatic subscription schedules", async () => {
		const autoSchedule = {
			id: 6,
			uuid: "sched-auto",
			status: "auto_scheduled",
			product_title: "Auto Retreat",
			currency: "EUR",
			deposit_amount: 10000,
			balance_amount: 20000,
			due_at_local: "2026-09-10 10:00:00",
			due_timezone: "Europe/Warsaw",
			payment_method: "stripe",
			collection_engine: "fluentcart_subscription",
		};

		vi.stubGlobal(
			"fetch",
			vi.fn(async (url: string | URL) => {
				const href = String(url);
				if (href.endsWith("/diagnostics")) {
					return mockJsonResponse({
						data: { diagnostics: { next_action: "Automatic charge scheduled.", recent_events: [] } },
					});
				}
				return mockJsonResponse({ data: { schedule: autoSchedule } });
			}),
		);

		const { globalMocks } = routerMocks("/payment-plans/schedules/sched-auto", {
			uuid: "sched-auto",
		});
		const wrapper = mount(PaymentPlansScheduleDetailSpa, {
			props: { uuid: "sched-auto" },
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Auto Retreat");
		});

		expect(wrapper.text()).not.toContain("Create payment link");
		expect(wrapper.text()).not.toContain("Reschedule due date");
		expect(wrapper.text()).toContain("Retry charge");
	});

	it("filters disabled gateways and reloads matrix on mode switch in PaymentPlansGatewaysSpa", async () => {
		const requestedModes: string[] = [];
		vi.stubGlobal(
			"fetch",
			vi.fn(async (url: string | URL) => {
				const href = String(url);
				requestedModes.push(href);
				const isRequireAuto = href.includes("require_auto");
				return mockJsonResponse({
					data: {
						gateways: [
							{
								slug: "offline_payment",
								title: "Offline Payment",
								enabled: true,
								subscriptions_support: false,
								selected_collection_behaviour: isRequireAuto
									? "blocked"
									: "native_payment_link",
								last_proof_result: {
									result: "not_proven",
									updated_at_gmt: null,
								},
							},
							{
								slug: "paypal",
								title: "PayPal",
								enabled: false,
								subscriptions_support: true,
								selected_collection_behaviour: "disabled",
								last_proof_result: {
									result: "not_proven",
									updated_at_gmt: null,
								},
							},
						],
					},
				});
			}),
		);

		const { globalMocks } = routerMocks("/payment-plans/gateways");
		const wrapper = mount(PaymentPlansGatewaysSpa, {
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Offline Payment");
		});
		// Disabled gateway hidden by default.
		expect(wrapper.text()).not.toContain("PayPal");

		// Switch to "All" to reveal disabled gateway.
		const allBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().startsWith("All"));
		await allBtn?.trigger("click");
		expect(wrapper.text()).toContain("PayPal");

		// Switch preview mode to require_auto -> Offline Payment marked Blocked (error badge).
		await wrapper.get("#pp-spa-preview-mode").setValue("require_auto");
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Blocked");
			expect(wrapper.find('[data-badge-type="error"]').exists()).toBe(true);
		});
		expect(requestedModes.some((u) => u.includes("require_auto"))).toBe(true);
	});

	it("loads, saves, and handles errors in PaymentPlansSettingsSpa", async () => {
		let failNextPut = false;
		const fetchMock = vi.fn(async (_url: string | URL, init?: RequestInit) => {
			if (init?.method === "PUT") {
				if (failNextPut) {
					return mockJsonResponse({ message: "Permission denied." }, 403);
				}
				return mockJsonResponse({
					data: { allow_full_payment_upfront: false },
				});
			}
			return mockJsonResponse({
				data: { allow_full_payment_upfront: true },
			});
		});
		vi.stubGlobal("fetch", fetchMock);

		const { globalMocks } = routerMocks("/payment-plans/settings");
		const wrapper = mount(PaymentPlansSettingsSpa, {
			global: { mocks: globalMocks, stubs: elementStubs },
		});

		await vi.waitFor(() => {
			expect(wrapper.find("input[type='checkbox']").exists()).toBe(true);
		});

		const saveBtn = wrapper
			.findAll("button")
			.find((btn) => btn.text().includes("Save settings"));
		// Save button disabled until setting changes.
		expect(saveBtn?.attributes("disabled")).toBeDefined();

		await wrapper.get("input[type='checkbox']").setValue(false);
		expect(saveBtn?.attributes("disabled")).toBeUndefined();

		await saveBtn?.trigger("click");
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Settings saved.");
		});

		// Error during save displays alert.
		failNextPut = true;
		await wrapper.get("input[type='checkbox']").setValue(true);
		await saveBtn?.trigger("click");
		await vi.waitFor(() => {
			expect(wrapper.text()).toContain("Permission denied.");
		});

		wrapper.unmount();
	});
});
