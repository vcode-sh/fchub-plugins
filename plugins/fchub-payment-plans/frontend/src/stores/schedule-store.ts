import { reactive } from "vue";

import {
	cancelSchedule,
	createPaymentLink,
	fetchSchedule,
	fetchScheduleDiagnostics,
	fetchSchedules,
	markSchedulePaid,
	reschedule,
	retrySchedule,
	type ScheduleListParams,
} from "@/api/schedules";
import type {
	Schedule,
	ScheduleCounts,
	ScheduleDiagnostics,
	SchedulePagination,
	SchedulePayload,
	ScheduleSummary,
} from "@/api/schemas";
import { isFinalStatus, needsAttentionStatus } from "@/app/formatters";

function computeFallbackCounts(items: Schedule[]): ScheduleCounts {
	return {
		all: items.length,
		attention: items.filter((item) => needsAttentionStatus(item.status)).length,
		active: items.filter((item) => !isFinalStatus(item.status)).length,
		paid: items.filter((item) => item.status === "paid").length,
		closed: items.filter((item) => item.status === "canceled").length,
	};
}

function computeFallbackSummary(items: Schedule[]): ScheduleSummary {
	const totals: Record<string, number> = {};

	for (const item of items) {
		if (isFinalStatus(item.status)) {
			continue;
		}
		const currency = String(item.currency ?? "EUR").trim().toUpperCase() || "EUR";
		totals[currency] = (totals[currency] ?? 0) + Number(item.balance_amount ?? 0);
	}

	return { outstanding_by_currency: totals };
}

export function createScheduleStore(
	api = {
		fetchSchedules,
		fetchSchedule,
		fetchScheduleDiagnostics,
		retrySchedule,
		cancelSchedule,
		markSchedulePaid,
		createPaymentLink,
		reschedule,
	},
) {
	const state = reactive({
		items: [] as Schedule[],
		pagination: {
			page: 1,
			per_page: 25,
			total: 0,
			total_pages: 1,
		} as SchedulePagination,
		counts: {
			all: 0,
			attention: 0,
			active: 0,
			paid: 0,
			closed: 0,
		} as ScheduleCounts,
		summary: {
			outstanding_by_currency: {} as Record<string, number>,
		} as ScheduleSummary,
		current: null as Schedule | null,
		diagnostics: null as ScheduleDiagnostics | null,
		loadingList: false,
		loadingCurrent: false,
		actioning: false,
		error: "",
		success: "",
		paymentLink: "",
	});

	let listRequestSeq = 0;
	let currentRequestSeq = 0;
	let diagnosticsRequestSeq = 0;

	async function loadList(params: ScheduleListParams = {}): Promise<void> {
		const seq = ++listRequestSeq;
		state.loadingList = true;
		state.error = "";

		try {
			const payload = await api.fetchSchedules(params);
			if (seq !== listRequestSeq) {
				return;
			}
			const items = Array.isArray(payload.schedules) ? payload.schedules : [];
			state.items = items;
			state.pagination = payload.pagination ?? {
				page: params.page ?? 1,
				per_page: params.perPage ?? 25,
				total: items.length,
				total_pages: 1,
			};
			state.counts = payload.counts ?? computeFallbackCounts(items);
			state.summary = payload.summary ?? computeFallbackSummary(items);
		} catch (error) {
			if (seq !== listRequestSeq) {
				return;
			}
			state.error = normaliseError(error);
		} finally {
			if (seq === listRequestSeq) {
				state.loadingList = false;
			}
		}
	}

	async function loadSchedule(uuid: string): Promise<void> {
		const seq = ++currentRequestSeq;
		diagnosticsRequestSeq += 1;
		state.loadingCurrent = true;
		state.current = null;
		state.diagnostics = null;
		state.paymentLink = "";
		state.error = "";
		state.success = "";

		try {
			const payload = await api.fetchSchedule(uuid);
			if (seq !== currentRequestSeq) {
				return;
			}
			state.current = payload.schedule;
		} catch (error) {
			if (seq !== currentRequestSeq) {
				return;
			}
			state.error = normaliseError(error);
		} finally {
			if (seq === currentRequestSeq) {
				state.loadingCurrent = false;
			}
		}
	}

	async function loadDiagnostics(uuid: string): Promise<void> {
		const seq = ++diagnosticsRequestSeq;
		try {
			const payload = await api.fetchScheduleDiagnostics(uuid);
			if (seq !== diagnosticsRequestSeq || (state.current && state.current.uuid !== uuid)) {
				return;
			}
			state.diagnostics = payload.diagnostics;
		} catch (error) {
			if (seq !== diagnosticsRequestSeq) {
				return;
			}
			state.error = normaliseError(error);
		}
	}

	function syncItem(schedule: Schedule): void {
		state.items = state.items.map((item) => (item.uuid === schedule.uuid ? schedule : item));
	}

	async function runAction(
		action: "retry" | "cancel" | "markPaid" | "paymentLink",
		uuid: string,
	): Promise<boolean> {
		state.actioning = true;
		state.error = "";
		state.success = "";
		state.paymentLink = "";

		try {
			let payload: SchedulePayload;
			if (action === "retry") {
				payload = await api.retrySchedule(uuid);
				state.success = "Retry queued.";
			} else if (action === "cancel") {
				payload = await api.cancelSchedule(uuid);
				state.success = "Schedule canceled.";
			} else if (action === "markPaid") {
				payload = await api.markSchedulePaid(uuid);
				state.success = "Schedule marked paid.";
			} else {
				payload = await api.createPaymentLink(uuid);
				state.paymentLink = payload.payment_link ?? "";
				state.success = "Balance payment link ready.";
			}

			state.current = payload.schedule;
			syncItem(payload.schedule);
			await loadDiagnostics(uuid);
			return true;
		} catch (error) {
			state.error = normaliseError(error);
			return false;
		} finally {
			state.actioning = false;
		}
	}

	async function rescheduleCurrent(payload: { due_date: string; due_timezone: string }): Promise<boolean> {
		if (!state.current) {
			return false;
		}

		state.actioning = true;
		state.error = "";
		state.success = "";

		try {
			const response = await api.reschedule(state.current.uuid, payload);
			state.current = response.schedule;
			syncItem(response.schedule);
			await loadDiagnostics(response.schedule.uuid);
			state.success = "Schedule moved to the new due date.";
			return true;
		} catch (error) {
			state.error = normaliseError(error);
			return false;
		} finally {
			state.actioning = false;
		}
	}

	return {
		state,
		loadList,
		loadSchedule,
		loadDiagnostics,
		runAction,
		rescheduleCurrent,
	};
}

function normaliseError(error: unknown): string {
	return error instanceof Error ? error.message : "The request failed.";
}

export const scheduleStore = createScheduleStore();
