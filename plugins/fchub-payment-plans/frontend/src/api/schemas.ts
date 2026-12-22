import { DEFAULT_CHECKOUT_DISCLOSURE, DEFAULT_CUSTOMER_CONSENT_TEXT } from "@/app/collection-copy-controls";
import { normaliseDepositPercent } from "@/app/deposit-percent-controls";

export interface ProductPlanConfig {
	enabled: boolean;
	plan_kind: string;
	plan_label: string;
	due_rule_type: string;
	due_rule_value: string;
	due_timezone: string;
	late_purchase_policy: string;
	capacity_policy: string;
	deposit_type: string;
	deposit_amount: number;
	deposit_percent: number;
	balance_mode: string;
	fixed_balance_amount: number;
	collection_mode: string;
	allow_early_payment: boolean;
	payment_link_ttl_days: number;
	reminder_days: number[];
	overdue_days: number[];
	retry_days: number[];
	customer_consent_text: string;
	checkout_disclosure: string;
}

export interface ProductPlanSchemaProperty {
	enum?: string[];
	type?: string | string[];
	minimum?: number;
	maximum?: number;
}

export interface ProductPlanSchema {
	properties: Record<string, ProductPlanSchemaProperty>;
}

export interface ProductPlanVariation {
	id: number;
	title: string;
	price: number;
	payment_type: string;
}

export interface ProductPlanProduct {
	id: number;
	price: number | null;
	min_price: number | null;
	max_price: number | null;
	price_label: string;
	currency: string;
	variation_type: string;
	variations: ProductPlanVariation[];
}

export interface ProductPlanPayload {
	product_id: number;
	product?: Partial<ProductPlanProduct>;
	config: ProductPlanConfig;
	schema?: ProductPlanSchema;
}

export function createEmptyProductSummary(id = 0): ProductPlanProduct {
	return {
		id,
		price: null,
		min_price: null,
		max_price: null,
		price_label: "",
		currency: "EUR",
		variation_type: "",
		variations: [],
	};
}

export function normaliseProductSummary(product: Partial<ProductPlanProduct> | undefined, fallbackId = 0): ProductPlanProduct {
	const empty = createEmptyProductSummary(fallbackId);

	return {
		id: numberValue(product?.id, empty.id),
		price: nullableNumber(product?.price),
		min_price: nullableNumber(product?.min_price),
		max_price: nullableNumber(product?.max_price),
		price_label: stringValue(product?.price_label, empty.price_label),
		currency: stringValue(product?.currency, empty.currency),
		variation_type: stringValue(product?.variation_type, empty.variation_type),
		variations: normaliseVariations(product?.variations),
	};
}

export const SIMPLE_DUE_RULE_TYPES = ["fixed_date", "days_after_purchase"] as const;
type SimpleDueRuleType = (typeof SIMPLE_DUE_RULE_TYPES)[number];

export interface Schedule {
	id: number;
	uuid: string;
	status: string;
	collection_engine: string;
	product_id?: number | null;
	product_kind?: string;
	product_title?: string;
	plan_label?: string;
	currency?: string;
	deposit_amount?: number;
	balance_amount?: number;
	payment_method?: string;
	due_at_local?: string | null;
	due_at_gmt?: string | null;
	due_timezone?: string | null;
	customer_email?: string | null;
	customer_name?: string | null;
	attempt_count?: number;
	next_retry_at_gmt?: string | null;
	deposit_order_id?: number | null;
	balance_order_id?: number | null;
	fluentcart_subscription_id?: number | null;
	native_renewal_order_id?: number | null;
	updated_at_gmt?: string | null;
	config?: Record<string, unknown>;
	[key: string]: unknown;
}

export interface SchedulePayload {
	schedule: Schedule;
	payment_link?: string;
}

export interface SchedulePagination {
	page: number;
	per_page: number;
	total: number;
	total_pages: number;
}

export interface ScheduleCounts {
	all: number;
	attention: number;
	active: number;
	paid: number;
	closed: number;
}

export interface ScheduleSummary {
	outstanding_by_currency: Record<string, number>;
}

export interface ScheduleListPayload {
	schedules: Schedule[];
	pagination?: SchedulePagination;
	counts?: ScheduleCounts;
	summary?: ScheduleSummary;
}

export interface ScheduleEvent {
	id?: number;
	event_type?: string;
	message?: string;
	payload?: unknown;
	created_at_gmt?: string;
}

export interface ScheduleDiagnostics {
	status: string;
	collection_engine: string;
	next_action: string;
	locked: boolean;
	next_retry_at_gmt: string | null;
	recent_events: ScheduleEvent[];
}

export interface ScheduleDiagnosticsPayload {
	schedule_uuid: string;
	diagnostics: ScheduleDiagnostics;
}

export interface GatewayProofResult {
	result: string;
	schedule_uuid: string | null;
	status: string | null;
	collection_engine: string | null;
	updated_at_gmt: string | null;
}

export interface GatewayMatrixRow {
	slug: string;
	title: string;
	enabled: boolean;
	subscriptions_support: boolean;
	selected_collection_mode: string;
	selected_collection_behaviour: string;
	collection_behaviours: Record<string, string>;
	last_proof_result: GatewayProofResult;
}

export interface GatewayMatrixPayload {
	gateways: GatewayMatrixRow[];
}

export function createDefaultConfig(siteTimezone = "UTC"): ProductPlanConfig {
	return {
		enabled: false,
		plan_kind: "deposit",
		plan_label: "",
		due_rule_type: "fixed_date",
		due_rule_value: "",
		due_timezone: siteTimezone || "UTC",
		late_purchase_policy: "pay_full_now",
		capacity_policy: "none",
		deposit_type: "fixed",
		deposit_amount: 0,
		deposit_percent: 0,
		balance_mode: "remaining",
		fixed_balance_amount: 0,
		collection_mode: "manual_only",
		allow_early_payment: true,
		payment_link_ttl_days: 30,
		reminder_days: [],
		overdue_days: [],
		retry_days: [],
		customer_consent_text: DEFAULT_CUSTOMER_CONSENT_TEXT,
		checkout_disclosure: DEFAULT_CHECKOUT_DISCLOSURE,
	};
}

export function normaliseProductPlanConfig(
	config: Partial<ProductPlanConfig>,
	siteTimezone = "UTC",
): ProductPlanConfig {
	const defaults = createDefaultConfig(siteTimezone);
	const normalised: ProductPlanConfig = {
		enabled: Boolean(config.enabled ?? defaults.enabled),
		plan_kind: stringValue(config.plan_kind, defaults.plan_kind),
		plan_label: stringValue(config.plan_label, defaults.plan_label),
		due_rule_type: stringValue(config.due_rule_type, defaults.due_rule_type),
		due_rule_value: stringValue(config.due_rule_value, defaults.due_rule_value),
		due_timezone: siteTimezone || "UTC",
		late_purchase_policy: stringValue(config.late_purchase_policy, defaults.late_purchase_policy),
		capacity_policy: stringValue(config.capacity_policy, defaults.capacity_policy),
		deposit_type: stringValue(config.deposit_type, defaults.deposit_type),
		deposit_amount: numberValue(config.deposit_amount, defaults.deposit_amount),
		deposit_percent: normalisedDepositPercent(config.deposit_type, config.deposit_percent, defaults.deposit_percent),
		balance_mode: stringValue(config.balance_mode, defaults.balance_mode),
		fixed_balance_amount: numberValue(config.fixed_balance_amount, defaults.fixed_balance_amount),
		collection_mode: stringValue(config.collection_mode, defaults.collection_mode),
		allow_early_payment: Boolean(config.allow_early_payment ?? defaults.allow_early_payment),
		payment_link_ttl_days: positiveIntValue(config.payment_link_ttl_days, defaults.payment_link_ttl_days),
		reminder_days: numberList(config.reminder_days),
		overdue_days: numberList(config.overdue_days),
		retry_days: numberList(config.retry_days),
		customer_consent_text: stringValue(config.customer_consent_text, defaults.customer_consent_text),
		checkout_disclosure: stringValue(config.checkout_disclosure, defaults.checkout_disclosure),
	};

	normalised.due_timezone = siteTimezone || "UTC";

	if (!SIMPLE_DUE_RULE_TYPES.includes(normalised.due_rule_type as SimpleDueRuleType)) {
		normalised.due_rule_type = "fixed_date";
	}

	if (normalised.due_rule_type === "fixed_date") {
		normalised.due_rule_value = dateOnly(normalised.due_rule_value);
	}

	return normalised;
}

function stringValue(value: unknown, fallback: string): string {
	return typeof value === "string" || typeof value === "number" ? String(value) : fallback;
}

function numberValue(value: unknown, fallback: number): number {
	const number = Number(value);

	return Number.isFinite(number) ? number : fallback;
}

function positiveIntValue(value: unknown, fallback: number): number {
	const number = Math.trunc(Number(value));

	return Number.isFinite(number) && number > 0 ? number : fallback;
}

function nullableNumber(value: unknown): number | null {
	const number = Number(value);

	return Number.isFinite(number) && number > 0 ? number : null;
}

function normalisedDepositPercent(depositType: unknown, value: unknown, fallback: number): number {
	if (depositType !== "percent") {
		return numberValue(value, fallback);
	}

	return normaliseDepositPercent(value);
}

function numberList(value: unknown): number[] {
	if (!Array.isArray(value)) {
		return [];
	}

	return value
		.map((item) => Number(item))
		.filter((item) => Number.isInteger(item) && item >= 0)
		.filter((item, index, items) => items.indexOf(item) === index);
}

function dateOnly(value: string): string {
	const match = value.trim().replace("T", " ").match(/^(\d{4}-\d{2}-\d{2})/);

	return match?.[1] ?? "";
}

function normaliseVariations(value: unknown): ProductPlanVariation[] {
	if (!Array.isArray(value)) {
		return [];
	}

	return value
		.filter((item): item is Record<string, unknown> => typeof item === "object" && item !== null)
		.map((item) => ({
			id: numberValue(item.id, 0),
			title: stringValue(item.title, ""),
			price: Math.max(0, numberValue(item.price, 0)),
			payment_type: stringValue(item.payment_type, "onetime"),
		}))
		.filter((item) => item.id > 0);
}
