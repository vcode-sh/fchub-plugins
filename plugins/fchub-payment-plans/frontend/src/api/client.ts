import { getAppContext } from "@/app/context";
import { __ } from "@/app/wp-i18n";

export class ApiError extends Error {
	constructor(
		message: string,
		public readonly status: number,
		public readonly fieldErrors: Record<string, string> = {},
	) {
		super(message);
	}
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
	const context = getAppContext();
	const response = await fetch(resolveUrl(path, context.restRoot), {
		credentials: "same-origin",
		...init,
		headers: {
			"Content-Type": "application/json",
			"X-WP-Nonce": context.nonce,
			...(init.headers ?? {}),
		},
	});
	const payload = (await response.json().catch(() => ({}))) as {
		data?: T;
		message?: string;
		code?: string;
	};

	if (!response.ok) {
		const fieldErrors = extractFieldErrors(payload);
		throw new ApiError(
			payload.message ?? __("The request failed. Very mysterious. Very irritating.", "fchub-payment-plans"),
			response.status,
			fieldErrors,
		);
	}

	return (payload.data ?? payload) as T;
}

function resolveUrl(path: string, restRoot: string): string {
	if (path.startsWith("http://") || path.startsWith("https://")) {
		return path;
	}

	return `${restRoot.replace(/\/+$/, "")}/${path.replace(/^\/+/, "")}`;
}

function extractFieldErrors(payload: unknown): Record<string, string> {
	const raw = (payload as { data?: { fields?: Record<string, string> } })?.data?.fields;

	return raw && typeof raw === "object" ? raw : {};
}

export const apiClient = {
	get<T>(path: string) {
		return request<T>(path, { method: "GET" });
	},
	post<T>(path: string, body?: unknown) {
		return request<T>(path, {
			method: "POST",
			body: body === undefined ? undefined : JSON.stringify(body),
		});
	},
	put<T>(path: string, body: unknown) {
		return request<T>(path, {
			method: "PUT",
			body: JSON.stringify(body),
		});
	},
};
