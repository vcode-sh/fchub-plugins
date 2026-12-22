import type { Schedule } from "@/api/schemas";
import { formatDateTime } from "@/app/intl";

const GATEWAY_LABELS: Record<string, string> = {
	offline_payment: "Offline Payment",
	stripe: "Stripe",
	paypal: "PayPal",
	redsys: "Redsys",
	p24: "Przelewy24",
	przelewy24: "Przelewy24",
	cod: "Cash on Delivery",
	mollie: "Mollie",
	paddle: "Paddle",
	square: "Square",
	authorize_net: "Authorize.Net",
	airwallex: "Airwallex",
	paystack: "Paystack",
	razorpay: "Razorpay",
	mercado_pago: "Mercado Pago",
	flutterwave: "Flutterwave",
	lemonsqueezy: "Lemon Squeezy",
};

const STATUS_LABELS: Record<string, string> = {
	paid: "Paid",
	manual_required: "Action required",
	auto_scheduled: "Scheduled",
	due: "Due",
	overdue: "Overdue",
	retry_scheduled: "Retrying",
	failed: "Failed",
	canceled: "Canceled",
	expired: "Expired",
	pending: "Pending",
	processing: "Processing",
};

const ENGINE_LABELS: Record<string, string> = {
	native_payment_link: "Payment link",
	fluentcart_payment_link: "Payment link",
	native_subscription: "Automatic",
	fluentcart_subscription: "Automatic",
	manual: "Manual",
};

const BEHAVIOUR_LABELS: Record<string, string> = {
	disabled: "Disabled",
	fluentcart_subscription: "Automatic billing",
	native_subscription: "Automatic billing",
	manual_payment_link: "Payment link",
	manual_payment_link_only: "Payment link",
	native_payment_link: "Payment link",
	blocked: "Blocked",
};

const PROOF_LABELS: Record<string, string> = {
	not_proven: "No orders yet",
	paid: "Verified",
	auto_scheduled: "Scheduled",
	manual_required: "Awaiting payment",
	failed: "Failed",
};

export function formatGateway(slug?: string | null): string {
	const key = String(slug ?? "").trim().toLowerCase();
	if (!key) {
		return "—";
	}

	if (GATEWAY_LABELS[key]) {
		return GATEWAY_LABELS[key];
	}

	return key
		.replace(/[_-]+/g, " ")
		.replace(/\b\w/g, (letter) => letter.toUpperCase());
}

export function formatStatusLabel(status?: string | null): string {
	const key = String(status ?? "").trim().toLowerCase();
	if (!key) {
		return "Unknown";
	}

	return STATUS_LABELS[key] ?? key.replace(/_/g, " ").replace(/^\w/, (c) => c.toUpperCase());
}

export function formatCollectionEngine(engine?: string | null): string {
	const key = String(engine ?? "").trim().toLowerCase();
	if (!key) {
		return "—";
	}

	return ENGINE_LABELS[key] ?? key.replace(/_/g, " ");
}

export function formatCollectionBehaviour(value?: string | null): string {
	const key = String(value ?? "").trim().toLowerCase();
	if (!key) {
		return "—";
	}

	return BEHAVIOUR_LABELS[key] ?? key.replace(/_/g, " ").replace(/^\w/, (c) => c.toUpperCase());
}

export function formatProofResult(value?: string | null): string {
	const key = String(value ?? "").trim().toLowerCase();
	if (!key) {
		return "No orders yet";
	}

	return PROOF_LABELS[key] ?? formatStatusLabel(key);
}

export function formatEventLabel(eventType?: string | null): string {
	const key = String(eventType ?? "").trim();
	if (!key) {
		return "Event";
	}

	return key.replace(/_/g, " ").replace(/^\w/, (c) => c.toUpperCase());
}

const NEXT_ACTION_MAP: Record<string, string> = {
	"No action required. Balance is paid.": "No action needed. The balance is paid in full.",
	"No action required. Schedule is canceled.": "No action needed. This schedule is canceled.",
	"Create a new schedule or take manual payment outside this plugin.":
		"This schedule expired. Record payment manually if collected outside FluentCart, or start a new order.",
	"Wait for the scheduled retry or run admin retry now.":
		"Waiting for the next automatic retry, or trigger a retry manually now.",
	"Send or copy the native FluentCart balance payment link.":
		"Create and share the balance payment link with the customer.",
	"Review the audit events and choose retry, payment link, cancel, or mark paid.":
		"Check the activity log below, then retry the charge, send a payment link, mark paid, or cancel.",
	"Wait for FluentCart renewal proof or recover through manual fallback if the subscription fails.":
		"Waiting for automatic balance collection. If it fails, send a payment link or retry manually.",
	"Wait for due processing.": "Waiting until the scheduled balance due date.",
};

export function formatNextAction(text?: string | null): string {
	const raw = String(text ?? "").trim();
	if (!raw) {
		return "—";
	}

	if (NEXT_ACTION_MAP[raw]) {
		return NEXT_ACTION_MAP[raw];
	}

	return raw
		.replace(/\bnative FluentCart balance payment link\b/gi, "balance payment link")
		.replace(/\bFluentCart renewal proof\b/gi, "automatic balance collection")
		.replace(/\baudit events\b/gi, "activity log")
		.replace(/\brun admin retry\b/gi, "retry the charge");
}

export function formatShortDate(value?: string | null, locale = "en-US"): string {
	const raw = String(value ?? "").trim();
	if (!raw) {
		return "—";
	}

	const dateOnlyMatch = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
	if (dateOnlyMatch) {
		const year = Number(dateOnlyMatch[1]);
		const month = Number(dateOnlyMatch[2]);
		const day = Number(dateOnlyMatch[3]);
		const utcDate = new Date(Date.UTC(year, month - 1, day));
		if (!Number.isNaN(utcDate.getTime())) {
			try {
				return new Intl.DateTimeFormat(locale, {
					year: "numeric",
					month: "short",
					day: "numeric",
					timeZone: "UTC",
				}).format(utcDate);
			} catch {
				return `${dateOnlyMatch[1]}-${dateOnlyMatch[2]}-${dateOnlyMatch[3]}`;
			}
		}
	}

	const date = new Date(raw);
	if (Number.isNaN(date.getTime())) {
		return raw.slice(0, 10);
	}

	try {
		return new Intl.DateTimeFormat(locale, {
			year: "numeric",
			month: "short",
			day: "numeric",
		}).format(date);
	} catch {
		return raw.slice(0, 10);
	}
}

export function formatShortDateTime(value?: string | null, locale = "en-US", timeZone?: string): string {
	if (!value) {
		return "—";
	}

	return formatDateTime(value, locale, timeZone);
}

export function scheduleTitle(schedule: Schedule): string {
	const productTitle = typeof schedule.product_title === "string" ? schedule.product_title.trim() : "";
	if (productTitle !== "") {
		return productTitle;
	}

	const planLabel = typeof schedule.plan_label === "string" ? schedule.plan_label.trim() : "";
	if (planLabel !== "") {
		return planLabel;
	}

	return `Schedule #${schedule.id || schedule.uuid.slice(0, 8)}`;
}

export function scheduleRef(schedule: Schedule): string {
	return schedule.id ? `#${schedule.id}` : `#${schedule.uuid.slice(0, 8)}`;
}

/** Paid and canceled schedules cannot change any more. An expired one can: only its payment link has ended. */
export function isFinalStatus(status?: string | null): boolean {
	const key = String(status ?? "").trim().toLowerCase();

	return key === "paid" || key === "canceled";
}

export function needsAttentionStatus(status?: string | null): boolean {
	const key = String(status ?? "").trim().toLowerCase();

	return ["due", "overdue", "manual_required", "retry_scheduled", "failed", "expired"].includes(key);
}
