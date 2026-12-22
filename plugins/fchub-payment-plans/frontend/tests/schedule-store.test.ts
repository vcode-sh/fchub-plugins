import { describe, expect, it, vi } from "vitest";

import type { Schedule, ScheduleDiagnostics } from "@/api/schemas";
import { createScheduleStore } from "@/stores/schedule-store";

function makeSchedule(overrides: Partial<Schedule> = {}): Schedule {
	return {
		id: 1,
		uuid: "sched-1",
		status: "auto_scheduled",
		collection_engine: "fluentcart_subscription",
		currency: "EUR",
		deposit_amount: 10000,
		balance_amount: 40000,
		due_at_local: "2026-09-15 09:00:00",
		due_at_gmt: "2026-09-15 07:00:00",
		due_timezone: "Europe/Warsaw",
		...overrides,
	};
}

function makeDiagnostics(status = "auto_scheduled"): ScheduleDiagnostics {
	return {
		status,
		collection_engine: "fluentcart_subscription",
		next_action: "Wait for due processing.",
		locked: false,
		next_retry_at_gmt: null,
		recent_events: [],
	};
}

function stubApi(
	overrides: Partial<Parameters<typeof createScheduleStore>[0]> = {},
) {
	return {
		fetchSchedules: vi.fn().mockResolvedValue({ schedules: [] }),
		fetchSchedule: vi.fn().mockResolvedValue({ schedule: makeSchedule() }),
		fetchScheduleDiagnostics: vi.fn().mockResolvedValue({
			schedule_uuid: "sched-1",
			diagnostics: makeDiagnostics(),
		}),
		retrySchedule: vi.fn().mockResolvedValue({
			schedule: makeSchedule({ status: "retry_scheduled" }),
		}),
		cancelSchedule: vi
			.fn()
			.mockResolvedValue({ schedule: makeSchedule({ status: "canceled" }) }),
		markSchedulePaid: vi
			.fn()
			.mockResolvedValue({ schedule: makeSchedule({ status: "paid" }) }),
		createPaymentLink: vi.fn().mockResolvedValue({
			schedule: makeSchedule({ status: "manual_required" }),
			payment_link: "https://shop.test/?order_hash=bal-1",
		}),
		reschedule: vi.fn().mockResolvedValue({
			schedule: makeSchedule({ due_at_local: "2026-10-01 09:00:00" }),
		}),
		...overrides,
	};
}

describe("createScheduleStore", () => {
	it("passes query params and uses server pagination, counts, and summary", async () => {
		const api = stubApi({
			fetchSchedules: vi.fn().mockResolvedValue({
				schedules: [makeSchedule()],
				pagination: { page: 2, per_page: 25, total: 40, total_pages: 2 },
				counts: { all: 40, attention: 3, active: 20, paid: 15, closed: 5 },
				summary: { outstanding_by_currency: { EUR: 80000, USD: 50000 } },
			}),
		});
		const store = createScheduleStore(api);

		await store.loadList({
			page: 2,
			perPage: 25,
			status: "active",
			search: "alice",
		});

		expect(api.fetchSchedules).toHaveBeenCalledWith({
			page: 2,
			perPage: 25,
			status: "active",
			search: "alice",
		});
		expect(store.state.loadingList).toBe(false);
		expect(store.state.pagination.total_pages).toBe(2);
		expect(store.state.counts.attention).toBe(3);
		expect(store.state.summary.outstanding_by_currency).toEqual({
			EUR: 80000,
			USD: 50000,
		});
	});

	it("computes fallback counts and multi-currency summary excluding final schedules", async () => {
		const store = createScheduleStore(
			stubApi({
				fetchSchedules: vi.fn().mockResolvedValue({
					schedules: [
						makeSchedule({
							id: 1,
							uuid: "a",
							status: "auto_scheduled",
							currency: "EUR",
							balance_amount: 30000,
						}),
						makeSchedule({
							id: 2,
							uuid: "b",
							status: "overdue",
							currency: "USD",
							balance_amount: 20000,
						}),
						makeSchedule({
							id: 3,
							uuid: "c",
							status: "paid",
							currency: "EUR",
							balance_amount: 10000,
						}),
						makeSchedule({
							id: 4,
							uuid: "d",
							status: "expired",
							currency: "EUR",
							balance_amount: 5000,
						}),
					],
				}),
			}),
		);

		await store.loadList();

		expect(store.state.counts).toEqual({
			all: 4,
			attention: 2,
			active: 3,
			paid: 1,
			closed: 0,
		});
		expect(store.state.summary.outstanding_by_currency).toEqual({
			EUR: 35000,
			USD: 20000,
		});
	});

	it("handles all recovery actions, syncs list items, stores paymentLink, and refreshes diagnostics", async () => {
		const initial = makeSchedule({ uuid: "sched-1", status: "due" });
		const api = stubApi({
			fetchSchedules: vi.fn().mockResolvedValue({ schedules: [initial] }),
			fetchSchedule: vi.fn().mockResolvedValue({ schedule: initial }),
		});
		const store = createScheduleStore(api);

		await store.loadList();
		await store.loadSchedule("sched-1");

		expect(await store.runAction("paymentLink", "sched-1")).toBe(true);
		expect(store.state.paymentLink).toBe("https://shop.test/?order_hash=bal-1");
		expect(store.state.items[0]?.status).toBe("manual_required");

		expect(await store.runAction("retry", "sched-1")).toBe(true);
		expect(store.state.paymentLink).toBe("");
		expect(store.state.items[0]?.status).toBe("retry_scheduled");

		expect(
			await store.rescheduleCurrent({
				due_date: "2026-10-01",
				due_timezone: "Europe/Warsaw",
			}),
		).toBe(true);
		expect(store.state.items[0]?.due_at_local).toBe("2026-10-01 09:00:00");

		expect(await store.runAction("markPaid", "sched-1")).toBe(true);
		expect(store.state.items[0]?.status).toBe("paid");

		expect(await store.runAction("cancel", "sched-1")).toBe(true);
		expect(store.state.items[0]?.status).toBe("canceled");
		expect(api.fetchScheduleDiagnostics).toHaveBeenCalledTimes(5);
		expect(store.state.actioning).toBe(false);
	});

	it("handles API failures cleanly, resets loading flags, and guards reschedule when no schedule is loaded", async () => {
		const api = stubApi({
			fetchSchedules: vi.fn().mockRejectedValue(new Error("Database offline")),
			fetchSchedule: vi.fn().mockRejectedValue("non-error-rejection"),
			cancelSchedule: vi.fn().mockRejectedValue(new Error("Already terminal")),
			reschedule: vi.fn().mockRejectedValue(new Error("Invalid date")),
		});
		const store = createScheduleStore(api);

		// rescheduleCurrent with no loaded schedule returns false without hitting API.
		expect(
			await store.rescheduleCurrent({
				due_date: "2026-10-01",
				due_timezone: "UTC",
			}),
		).toBe(false);
		expect(api.reschedule).not.toHaveBeenCalled();

		await store.loadList();
		expect(store.state.loadingList).toBe(false);
		expect(store.state.error).toBe("Database offline");

		await store.loadSchedule("missing");
		expect(store.state.loadingCurrent).toBe(false);
		expect(store.state.current).toBeNull();
		expect(store.state.error).toBe("The request failed.");

		expect(await store.runAction("cancel", "sched-1")).toBe(false);
		expect(store.state.actioning).toBe(false);
		expect(store.state.error).toBe("Already terminal");
	});

	it("ignores stale out-of-order list responses via sequence guard", async () => {
		let resolveFirst: (value: { schedules: Array<{ uuid: string }> }) => void = () => {};
		let resolveSecond: (value: { schedules: Array<{ uuid: string }> }) => void = () => {};

		const fetchSchedules = vi
			.fn()
			.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						resolveFirst = resolve;
					}),
			)
			.mockImplementationOnce(
				() =>
					new Promise((resolve) => {
						resolveSecond = resolve;
					}),
			);

		const store = createScheduleStore(stubApi({ fetchSchedules }));

		const firstReq = store.loadList({ page: 1 });
		const secondReq = store.loadList({ page: 2 });

		resolveSecond({ schedules: [{ uuid: "sched-newer" }] });
		await secondReq;
		expect(store.state.items.map((item) => item.uuid)).toEqual(["sched-newer"]);

		resolveFirst({ schedules: [{ uuid: "sched-stale" }] });
		await firstReq;
		expect(store.state.items.map((item) => item.uuid)).toEqual(["sched-newer"]);
	});
});
