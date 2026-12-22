import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";

import { formatNextAction } from "@/app/formatters";
import PaymentPlansScheduleDetailSpa from "@/spa/PaymentPlansScheduleDetailSpa.vue";

const api = vi.hoisted(() => ({
	fetchSchedule: vi.fn(),
	fetchScheduleDiagnostics: vi.fn(),
	reschedule: vi.fn(),
}));
vi.mock("@/api/schedules", () => ({
	...api,
	cancelSchedule: vi.fn(),
	createPaymentLink: vi.fn(),
	markSchedulePaid: vi.fn(),
	retrySchedule: vi.fn(),
}));

const EXPIRED_NEXT_ACTION =
	"Set a new due date to reopen the payment link, mark the balance as paid, or cancel the schedule.";

async function open(status: string, engine = "native_payment_link") {
	api.fetchSchedule.mockResolvedValue({
		schedule: {
			id: 7,
			uuid: "s-7",
			status,
			collection_engine: engine,
			currency: "EUR",
			deposit_amount: 10000,
			balance_amount: 40000,
			due_at_local: "2026-09-15 09:00:00",
		},
	});
	api.fetchScheduleDiagnostics.mockResolvedValue({
		diagnostics: {
			status,
			next_action: EXPIRED_NEXT_ACTION,
			recent_events: [],
		},
	});
	const wrapper = mount(PaymentPlansScheduleDetailSpa, {
		props: { uuid: "s-7" },
		global: {
			stubs: {
				PaymentPlansSpaNav: true,
				"el-button": { template: "<button><slot /></button>" },
				"el-date-picker": { template: "<input data-due-date />" },
			},
		},
	});
	await flushPromises();
	const buttons = wrapper.findAll("button").map((button) => button.text());
	return {
		text: wrapper.text(),
		canMove: wrapper.find("[data-due-date]").exists(),
		actions: [
			"Create payment link",
			"Retry charge",
			"Mark paid",
			"Cancel schedule",
		].filter((label) => buttons.includes(label)),
	};
}

describe("schedule detail for an expired plan", () => {
	afterEach(() => {
		vi.clearAllMocks();
	});

	it("offers a new due date, mark paid and cancel, but no dead link", async () => {
		const screen = await open("expired");
		expect(screen.actions).toEqual(["Mark paid", "Cancel schedule"]);
		expect(screen.canMove).toBe(true);
		expect(screen.text).toContain(formatNextAction(EXPIRED_NEXT_ACTION));
		expect(screen.text).not.toContain("automatic charge stops");
	});

	it("says that moving an expired automatic plan stops the automatic charge", async () => {
		const screen = await open("expired", "fluentcart_subscription");
		expect(screen.actions).toEqual(["Mark paid", "Cancel schedule"]);
		expect(screen.canMove).toBe(true);
		expect(screen.text).toContain("automatic charge stops");
	});

	it("keeps paid and canceled plans final and open plans unchanged", async () => {
		for (const status of ["paid", "canceled"]) {
			const screen = await open(status);
			expect(screen.actions).toEqual([]);
			expect(screen.canMove).toBe(false);
		}
		expect((await open("overdue")).actions).toEqual([
			"Create payment link",
			"Mark paid",
			"Cancel schedule",
		]);
		const automatic = await open("auto_scheduled", "fluentcart_subscription");
		expect(automatic.actions).toEqual([
			"Retry charge",
			"Mark paid",
			"Cancel schedule",
		]);
		expect(automatic.canMove).toBe(false);
	});
});
