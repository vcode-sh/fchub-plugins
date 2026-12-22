import { apiClient } from "@/api/client";
import type { ScheduleDiagnosticsPayload, ScheduleListPayload, SchedulePayload } from "@/api/schemas";

export interface ScheduleListParams {
	page?: number;
	perPage?: number;
	status?: string;
	search?: string;
}

export function fetchSchedules(params: ScheduleListParams = {}) {
	const query = new URLSearchParams();
	query.set("page", String(params.page && params.page > 0 ? Math.trunc(params.page) : 1));
	query.set("per_page", String(params.perPage && params.perPage > 0 ? Math.trunc(params.perPage) : 25));

	if (params.status && params.status.trim() !== "") {
		query.set("status", params.status.trim());
	}

	if (params.search && params.search.trim() !== "") {
		query.set("search", params.search.trim());
	}

	return apiClient.get<ScheduleListPayload>(`schedules?${query.toString()}`);
}

export function fetchSchedule(uuid: string) {
	return apiClient.get<SchedulePayload>(`schedules/${uuid}`);
}

export function retrySchedule(uuid: string) {
	return apiClient.post<SchedulePayload>(`schedules/${uuid}/retry`);
}

export function cancelSchedule(uuid: string) {
	return apiClient.post<SchedulePayload>(`schedules/${uuid}/cancel`);
}

export function markSchedulePaid(uuid: string) {
	return apiClient.post<SchedulePayload>(`schedules/${uuid}/mark-paid`);
}

export function createPaymentLink(uuid: string) {
	return apiClient.post<SchedulePayload>(`schedules/${uuid}/payment-link`);
}

export function reschedule(uuid: string, payload: { due_date: string; due_timezone: string }) {
	return apiClient.post<SchedulePayload>(`schedules/${uuid}/reschedule`, payload);
}

export function fetchScheduleDiagnostics(uuid: string) {
	return apiClient.get<ScheduleDiagnosticsPayload>(`schedules/${uuid}/diagnostics`);
}
