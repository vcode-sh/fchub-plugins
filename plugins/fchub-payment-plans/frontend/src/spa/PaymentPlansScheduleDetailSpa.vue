<script setup lang="ts">
import { Alert, Badge, CopyToClipboard, KeyValue, KeyValueList, Section } from "@fluent-cart/ui";
import { computed, onMounted, ref, watch } from "@fluent-cart/vue";

import {
	cancelSchedule,
	createPaymentLink,
	fetchSchedule,
	fetchScheduleDiagnostics,
	markSchedulePaid,
	reschedule,
	retrySchedule,
} from "@/api/schedules";
import type { Schedule, ScheduleDiagnostics } from "@/api/schemas";
import { getAppContext } from "@/app/context";
import {
	formatCollectionEngine,
	formatEventLabel,
	formatGateway,
	formatNextAction,
	formatShortDate,
	formatShortDateTime,
	formatStatusLabel,
	isFinalStatus,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import {
	confirmAction,
	notifyError,
	notifySuccess,
	statusBadgeType,
	useSpaRouter,
} from "@/spa/spa-runtime";

const props = defineProps<{
	uuid?: string;
}>();

const context = getAppContext();
const locale = context.locale.replace("_", "-");
const timeZone = context.siteTimezone || undefined;
const spaRouter = useSpaRouter();

const current = ref<Schedule | null>(null);
const diagnostics = ref<ScheduleDiagnostics | null>(null);
const loading = ref(true);
const actioning = ref(false);
const error = ref("");
const paymentLink = ref("");
const rescheduleDate = ref("");
const initialRescheduleDate = ref("");
const rescheduleTimezone = ref(context.siteTimezone || "UTC");

const resolvedUuid = computed(() => {
	const fromProp = props.uuid?.trim();
	if (fromProp) {
		return fromProp;
	}
	const fromRoute = spaRouter.getRoute()?.params?.uuid;
	return typeof fromRoute === "string" ? fromRoute : "";
});

const isFinal = computed(() => isFinalStatus(current.value?.status));
const isExpired = computed(() => current.value?.status === "expired");
const isAutomatic = computed(() => {
	const engine = String(current.value?.collection_engine ?? "");
	return engine === "fluentcart_subscription" || engine === "native_subscription";
});
const depositFormatted = computed(() =>
	formatMoney(Number(current.value?.deposit_amount ?? 0), String(current.value?.currency ?? "EUR"), locale),
);
const balanceFormatted = computed(() =>
	formatMoney(Number(current.value?.balance_amount ?? 0), String(current.value?.currency ?? "EUR"), locale),
);
const dueDisplay = computed(() =>
	formatShortDate(
		(current.value?.due_at_local as string | null | undefined) ??
			(current.value?.due_at_gmt as string | null | undefined),
		locale,
	),
);
const canUpdateDueDate = computed(
	() =>
		!actioning.value &&
		rescheduleDate.value.trim() !== "" &&
		rescheduleDate.value !== initialRescheduleDate.value,
);
const nextStepText = computed(() => formatNextAction(diagnostics.value?.next_action));
const recentEvents = computed(() => diagnostics.value?.recent_events ?? []);

function isPastDate(date: Date): boolean {
	const today = new Date();
	today.setHours(0, 0, 0, 0);
	const candidate = new Date(date.getFullYear(), date.getMonth(), date.getDate());
	return candidate.getTime() < today.getTime();
}

function syncRescheduleFields(): void {
	const rawDate = String(current.value?.due_at_local ?? current.value?.due_at_gmt ?? "").slice(0, 10);
	rescheduleDate.value = rawDate;
	initialRescheduleDate.value = rawDate;
	rescheduleTimezone.value = String(current.value?.due_timezone ?? "") || context.siteTimezone || "UTC";
}

function onRescheduleDateChange(value: string | null): void {
	rescheduleDate.value = value ?? "";
}

let loadSeq = 0;
let diagnosticsSeq = 0;

async function load(uuid: string): Promise<void> {
	const seq = ++loadSeq;
	diagnosticsSeq += 1;
	if (!uuid) {
		loading.value = false;
		return;
	}

	loading.value = true;
	error.value = "";
	paymentLink.value = "";

	try {
		const [schedulePayload, diagnosticsPayload] = await Promise.all([
			fetchSchedule(uuid),
			fetchScheduleDiagnostics(uuid),
		]);
		if (seq !== loadSeq) {
			return;
		}
		current.value = schedulePayload.schedule;
		diagnostics.value = diagnosticsPayload.diagnostics;
		syncRescheduleFields();
	} catch (err: unknown) {
		if (seq !== loadSeq) {
			return;
		}
		error.value = err instanceof Error ? err.message : "Could not load schedule details.";
	} finally {
		if (seq === loadSeq) {
			loading.value = false;
		}
	}
}

async function refreshDiagnostics(uuid: string): Promise<void> {
	const seq = ++diagnosticsSeq;
	try {
		const payload = await fetchScheduleDiagnostics(uuid);
		if (seq !== diagnosticsSeq || current.value?.uuid !== uuid) {
			return;
		}
		diagnostics.value = payload.diagnostics;
	} catch {
		// Diagnostics refresh failure does not overwrite the primary action result.
	}
}

async function runPaymentLink(): Promise<void> {
	if (!current.value) {
		return;
	}
	actioning.value = true;
	error.value = "";
	try {
		const payload = await createPaymentLink(current.value.uuid);
		current.value = payload.schedule;
		paymentLink.value = payload.payment_link ?? "";
		await refreshDiagnostics(current.value.uuid);
		notifySuccess("Balance payment link ready.");
	} catch (err: unknown) {
		const message = err instanceof Error ? err.message : "Could not create payment link.";
		error.value = message;
		notifyError(message);
	} finally {
		actioning.value = false;
	}
}

async function runRetry(): Promise<void> {
	if (!current.value) {
		return;
	}
	actioning.value = true;
	error.value = "";
	try {
		const payload = await retrySchedule(current.value.uuid);
		current.value = payload.schedule;
		await refreshDiagnostics(current.value.uuid);
		notifySuccess("Retry queued.");
	} catch (err: unknown) {
		const message = err instanceof Error ? err.message : "Could not retry charge.";
		error.value = message;
		notifyError(message);
	} finally {
		actioning.value = false;
	}
}

async function runMarkPaid(): Promise<void> {
	if (!current.value) {
		return;
	}
	const confirmed = await confirmAction(
		"Mark the remaining balance as paid manually. Use this only if the payment was received outside FluentCart.",
		"Mark balance as paid",
		"Mark paid",
		"success",
	);
	if (!confirmed) {
		return;
	}

	actioning.value = true;
	error.value = "";
	try {
		const payload = await markSchedulePaid(current.value.uuid);
		current.value = payload.schedule;
		await refreshDiagnostics(current.value.uuid);
		notifySuccess("Schedule marked paid.");
	} catch (err: unknown) {
		const message = err instanceof Error ? err.message : "Could not mark schedule paid.";
		error.value = message;
		notifyError(message);
	} finally {
		actioning.value = false;
	}
}

async function runCancel(): Promise<void> {
	if (!current.value) {
		return;
	}
	const confirmed = await confirmAction(
		"Cancel this schedule and stop any future balance collection for this order.",
		"Cancel schedule",
		"Cancel schedule",
		"warning",
	);
	if (!confirmed) {
		return;
	}

	actioning.value = true;
	error.value = "";
	try {
		const payload = await cancelSchedule(current.value.uuid);
		current.value = payload.schedule;
		await refreshDiagnostics(current.value.uuid);
		notifySuccess("Schedule canceled.");
	} catch (err: unknown) {
		const message = err instanceof Error ? err.message : "Could not cancel schedule.";
		error.value = message;
		notifyError(message);
	} finally {
		actioning.value = false;
	}
}

async function submitReschedule(): Promise<void> {
	if (!current.value || !canUpdateDueDate.value) {
		return;
	}

	actioning.value = true;
	error.value = "";
	try {
		const payload = await reschedule(current.value.uuid, {
			due_date: rescheduleDate.value,
			due_timezone: rescheduleTimezone.value || context.siteTimezone || "UTC",
		});
		current.value = payload.schedule;
		syncRescheduleFields();
		await refreshDiagnostics(current.value.uuid);
		notifySuccess("Schedule moved to the new due date.");
	} catch (err: unknown) {
		const message = err instanceof Error ? err.message : "Could not reschedule due date.";
		error.value = message;
		notifyError(message);
	} finally {
		actioning.value = false;
	}
}

watch(resolvedUuid, (nextUuid) => {
	if (nextUuid) {
		void load(nextUuid);
	}
});

onMounted(() => {
	if (resolvedUuid.value) {
		void load(resolvedUuid.value);
	}
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-spa-root fct-layout-width">
		<PaymentPlansSpaNav active-tab="schedules" />
		<div class="pp-page">
			<div class="pp-breadcrumb">
				<button type="button" class="pp-link pp-link--button" @click="spaRouter.push('/payment-plans/schedules')">
					← Back to schedules
				</button>
			</div>

			<Alert v-if="error" type="error" :content="error" />

			<Section v-if="loading && !current">
				<div class="pp-loading-block">Loading schedule details…</div>
			</Section>

			<template v-else-if="current">
				<section class="pp-grid pp-grid--workspace">
					<div class="pp-stack">
						<Section :title="scheduleTitle(current)" divided>
							<template #description>
								Schedule {{ scheduleRef(current) }}
								<template v-if="current.customer_name"> · {{ current.customer_name }}</template>
								<template v-if="current.customer_email"> · {{ current.customer_email }}</template>
							</template>
							<template #actions>
								<Badge :type="statusBadgeType(current.status)" :text="formatStatusLabel(current.status)" />
							</template>

							<div class="pp-amount-strip">
								<div class="pp-amount-strip__item">
									<span>Deposit paid</span>
									<strong>{{ depositFormatted }}</strong>
								</div>
								<div class="pp-amount-strip__item">
									<span>Remaining balance</span>
									<strong>{{ balanceFormatted }}</strong>
								</div>
								<div class="pp-amount-strip__item">
									<span>Due date</span>
									<strong>{{ dueDisplay }}</strong>
								</div>
							</div>

							<KeyValueList class="pp-fct-kv-grid">
								<KeyValue label="Gateway" :value="formatGateway(current.payment_method)" />
								<KeyValue label="Collection" :value="formatCollectionEngine(current.collection_engine)" />
								<KeyValue v-if="current.deposit_order_id" label="Deposit order">
									<button type="button" class="pp-link pp-link--button" @click="spaRouter.push(`/orders/${current.deposit_order_id}/view`)">
										#{{ current.deposit_order_id }} ↗
									</button>
								</KeyValue>
								<KeyValue v-if="current.balance_order_id" label="Balance order">
									<button type="button" class="pp-link pp-link--button" @click="spaRouter.push(`/orders/${current.balance_order_id}/view`)">
										#{{ current.balance_order_id }} ↗
									</button>
								</KeyValue>
								<KeyValue v-if="current.product_id" label="Product">
									<button type="button" class="pp-link pp-link--button" @click="spaRouter.push(`/products/${current.product_id}`)">
										{{ current.product_title || `Product #${current.product_id}` }} ↗
									</button>
								</KeyValue>
								<KeyValue label="Attempts" :value="current.attempt_count ?? 0" />
							</KeyValueList>

							<div v-if="!isFinal" class="pp-action-row">
								<el-button v-if="!isAutomatic && !isExpired" type="primary" :loading="actioning" @click="runPaymentLink">
									Create payment link
								</el-button>
								<el-button v-if="isAutomatic && !isExpired" :loading="actioning" @click="runRetry">
									Retry charge
								</el-button>
								<el-button type="success" plain :disabled="actioning" @click="runMarkPaid">
									Mark paid
								</el-button>
								<el-button type="danger" plain :disabled="actioning" @click="runCancel">
									Cancel schedule
								</el-button>
							</div>

							<Alert v-if="paymentLink" type="info" class="pp-alert-spaced">
								<div class="pp-payment-link-banner">
									<strong>Payment link ready</strong>
									<div class="pp-payment-link-row">
										<a :href="paymentLink" target="_blank" rel="noreferrer" class="pp-link pp-payment-link-row__url">
											{{ paymentLink }}
										</a>
										<CopyToClipboard :text="paymentLink" show-mode="icon_with_text" button-text="Copy link" />
									</div>
								</div>
							</Alert>
						</Section>

						<Section title="Activity" size="sm" divided>
							<p v-if="recentEvents.length === 0" class="pp-empty-note">No activity recorded yet.</p>
							<ul v-else class="pp-timeline">
								<li v-for="(event, index) in recentEvents" :key="event.id ?? index" class="pp-timeline__item">
									<div class="pp-timeline__top">
										<strong>{{ formatEventLabel(event.event_type) }}</strong>
										<time>{{ formatShortDateTime(event.created_at_gmt, locale, timeZone) }}</time>
									</div>
									<p v-if="event.message">{{ event.message }}</p>
								</li>
							</ul>
						</Section>
					</div>

					<aside class="pp-stack">
						<Section v-if="!isFinal && (!isAutomatic || isExpired)" title="Reschedule due date" size="sm" divided>
							<div class="pp-reschedule-form">
								<el-date-picker
									:model-value="rescheduleDate"
									class="pp-element-date-picker"
									popper-class="pp-element-date-popper"
									type="date"
									format="YYYY-MM-DD"
									value-format="YYYY-MM-DD"
									placeholder="Select new due date"
									:disabled-date="isPastDate"
									:clearable="false"
									style="width: 100%"
									@update:model-value="onRescheduleDateChange"
								/>
								<p class="pp-panel__copy">Timezone: {{ rescheduleTimezone }}</p>
								<p v-if="isAutomatic" class="pp-panel__copy">
									The automatic charge stops and the customer pays by link instead.
								</p>
								<el-button
									:disabled="!canUpdateDueDate"
									:loading="actioning"
									@click="submitReschedule"
								>
									Update due date
								</el-button>
							</div>
						</Section>

						<Section v-if="diagnostics" title="Next step" size="sm" divided>
							<p class="pp-panel__copy">{{ nextStepText }}</p>
						</Section>
					</aside>
				</section>
			</template>
		</div>
	</div>
</template>
