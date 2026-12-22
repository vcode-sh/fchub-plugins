import { $confirm, Notify } from "@fluent-cart/ui";
import { getCurrentInstance } from "@fluent-cart/vue";

export interface SpaRouterLocation {
	path?: string;
	query?: Record<string, string>;
}

export interface SpaRouter {
	push(to: string | SpaRouterLocation): unknown;
	replace(to: string | SpaRouterLocation): unknown;
}

export interface SpaRoute {
	path?: string;
	params?: Record<string, unknown>;
	query?: Record<string, unknown>;
}

export interface SpaRouterContext {
	getRouter(): SpaRouter | undefined;
	getRoute(): SpaRoute | undefined;
	push(to: string | SpaRouterLocation): void;
	replace(to: string | SpaRouterLocation): void;
}

interface VueProxyWithRouter {
	$router?: SpaRouter;
	$route?: SpaRoute;
}

export function useSpaRouter(): SpaRouterContext {
	const instance = getCurrentInstance();

	const getProxy = (): VueProxyWithRouter | undefined =>
		(instance?.proxy as VueProxyWithRouter | null | undefined) ?? undefined;

	const getRouter = (): SpaRouter | undefined => getProxy()?.$router;
	const getRoute = (): SpaRoute | undefined => getProxy()?.$route;

	const toHash = (target: string | SpaRouterLocation): string => {
		if (typeof target === "string") {
			return target.startsWith("#") ? target : `#${target}`;
		}

		const path = target.path ?? getRoute()?.path ?? "/payment-plans";
		const params = new URLSearchParams(target.query ?? {}).toString();
		return params ? `#${path}?${params}` : `#${path}`;
	};

	return {
		getRouter,
		getRoute,
		push(to: string | SpaRouterLocation): void {
			const router = getRouter();
			if (router?.push) {
				void router.push(to);
				return;
			}
			window.location.hash = toHash(to);
		},
		replace(to: string | SpaRouterLocation): void {
			const router = getRouter();
			if (router?.replace) {
				void router.replace(to);
				return;
			}
			window.location.hash = toHash(to);
		},
	};
}

export type TagType = "success" | "info" | "warning" | "danger";
export type BadgeTone = "success" | "info" | "warning" | "error" | "blue";

const STATUS_TAG_PALETTE: Record<string, TagType> = {
	paid: "success",
	canceled: "info",
	expired: "danger",
	failed: "danger",
	retry_scheduled: "warning",
	manual_required: "warning",
	auto_scheduled: "info",
	due: "warning",
	overdue: "danger",
	pending: "info",
};

/** Maps schedule statuses onto FluentCart Badge `type` tokens (`error` renders red `.badge.danger`). */
const STATUS_BADGE_PALETTE: Record<string, BadgeTone> = {
	paid: "success",
	canceled: "info",
	expired: "error",
	failed: "error",
	retry_scheduled: "warning",
	manual_required: "warning",
	auto_scheduled: "blue",
	due: "warning",
	overdue: "error",
	pending: "info",
};

export function statusTagType(status: string): TagType {
	return STATUS_TAG_PALETTE[status] ?? "info";
}

export function statusBadgeType(status: string): BadgeTone {
	return STATUS_BADGE_PALETTE[status] ?? "info";
}

export function notifySuccess(message: string): void {
	try {
		Notify?.success?.(message);
	} catch {
		// Inline feedback already rendered if toast runtime is absent.
	}
}

export function notifyError(message: string): void {
	try {
		Notify?.error?.(message);
	} catch {
		// Inline alert already rendered if toast runtime is absent.
	}
}

export async function confirmAction(
	message: string,
	title: string,
	confirmButtonText: string,
	type: "warning" | "info" | "success" | "error" = "warning",
): Promise<boolean> {
	try {
		await $confirm(message, title, {
			confirmButtonText,
			cancelButtonText: "Keep as is",
			type,
		});
		return true;
	} catch {
		return false;
	}
}
