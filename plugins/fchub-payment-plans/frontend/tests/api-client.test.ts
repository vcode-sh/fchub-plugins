import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { ApiError, apiClient } from "@/api/client";
import { setAppContextForTests } from "@/app/context";

describe("apiClient", () => {
	beforeEach(() => {
		setAppContextForTests({
			nonce: "nonce-wp_rest",
			restRoot: "https://example.com/wp-json/fchub-payment-plans/v1/",
		});
	});

	afterEach(() => {
		setAppContextForTests(null);
		vi.restoreAllMocks();
	});

	it("resolves relative, leading-slash, and absolute URLs with nonce and same-origin credentials", async () => {
		const fetchMock = vi.fn().mockResolvedValue({
			ok: true,
			json: async () => ({ data: { value: true } }),
		});
		vi.stubGlobal("fetch", fetchMock);

		const unwrapped = await apiClient.get<{ value: boolean }>(
			"/diagnostics/gateways",
		);
		expect(unwrapped).toEqual({ value: true });
		expect(fetchMock).toHaveBeenCalledWith(
			"https://example.com/wp-json/fchub-payment-plans/v1/diagnostics/gateways",
			expect.objectContaining({
				method: "GET",
				credentials: "same-origin",
				headers: expect.objectContaining({
					"Content-Type": "application/json",
					"X-WP-Nonce": "nonce-wp_rest",
				}),
			}),
		);

		await apiClient.get("https://other.test/custom-endpoint");
		expect(fetchMock).toHaveBeenLastCalledWith(
			"https://other.test/custom-endpoint",
			expect.objectContaining({ method: "GET" }),
		);
	});

	it("serializes JSON bodies for POST and PUT and omits body on empty POST", async () => {
		const fetchMock = vi.fn().mockResolvedValue({
			ok: true,
			json: async () => ({ raw: "payload" }),
		});
		vi.stubGlobal("fetch", fetchMock);

		// Raw payload without .data wrapper is returned directly.
		const postEmpty = await apiClient.post<{ raw: string }>(
			"schedules/abc/retry",
		);
		expect(postEmpty).toEqual({ raw: "payload" });
		expect(fetchMock).toHaveBeenLastCalledWith(
			"https://example.com/wp-json/fchub-payment-plans/v1/schedules/abc/retry",
			expect.objectContaining({
				method: "POST",
				body: undefined,
			}),
		);

		await apiClient.post("schedules/abc/reschedule", {
			due_date: "2026-10-01",
		});
		expect(fetchMock).toHaveBeenLastCalledWith(
			"https://example.com/wp-json/fchub-payment-plans/v1/schedules/abc/reschedule",
			expect.objectContaining({
				method: "POST",
				body: JSON.stringify({ due_date: "2026-10-01" }),
			}),
		);

		await apiClient.put("settings", { allow_full_payment_upfront: false });
		expect(fetchMock).toHaveBeenLastCalledWith(
			"https://example.com/wp-json/fchub-payment-plans/v1/settings",
			expect.objectContaining({
				method: "PUT",
				body: JSON.stringify({ allow_full_payment_upfront: false }),
			}),
		);
	});

	it("throws ApiError with status and fieldErrors on 422 and tolerates non-JSON 500 responses", async () => {
		vi.stubGlobal(
			"fetch",
			vi.fn().mockResolvedValue({
				ok: false,
				status: 422,
				json: async () => ({
					message: "Validation failed.",
					data: {
						fields: {
							deposit_amount: "Deposit must be positive.",
						},
					},
				}),
			}),
		);

		await expect(apiClient.put("products/5", {})).rejects.toThrow(ApiError);
		await expect(apiClient.put("products/5", {})).rejects.toEqual(
			expect.objectContaining({
				message: "Validation failed.",
				status: 422,
				fieldErrors: {
					deposit_amount: "Deposit must be positive.",
				},
			}),
		);

		// Non-JSON 500 HTML/empty body must still throw ApiError with empty fieldErrors instead of SyntaxError.
		vi.stubGlobal(
			"fetch",
			vi.fn().mockResolvedValue({
				ok: false,
				status: 500,
				json: async () => {
					throw new SyntaxError("Unexpected token <");
				},
			}),
		);

		await expect(apiClient.get("products/5")).rejects.toEqual(
			expect.objectContaining({
				status: 500,
				fieldErrors: {},
			}),
		);
	});
});
