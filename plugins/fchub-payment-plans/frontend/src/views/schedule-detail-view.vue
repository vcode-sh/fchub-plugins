<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { RouterLink, useRoute } from "vue-router";

import DestructiveActionDialog from "@/components/destructive-action-dialog.vue";
import EventLog from "@/components/event-log.vue";
import StatusBadge from "@/components/status-badge.vue";
import { getAppContext } from "@/app/context";
import { fluentCartOrderUrl, fluentCartProductUrl } from "@/app/fluentcart-links";
import {
	formatCollectionEngine,
	formatGateway,
	formatNextAction,
	formatShortDate,
	isFinalStatus,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import { scheduleStore } from "@/stores/schedule-store";

const route = useRoute();
const context = getAppContext();
const locale = context.locale.replace("_", "-");

const cancelDialog = ref(false);
const markPaidDialog = ref(false);
const rescheduleDate = ref("");
const initialRescheduleDate = ref("");
const rescheduleTimezone = ref(context.siteTimezone || "UTC");
const copiedLink = ref(false);
let copyResetTimer: ReturnType<typeof setTimeout> | null = null;

const current = computed(() => scheduleStore.state.current);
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
		(current.value?.due_at_local as string | null | undefined)
			?? (current.value?.due_at_gmt as string | null | undefined),
		locale,
	),
);
const canUpdateDueDate = computed(
	() =>
		!scheduleStore.state.actioning &&
		rescheduleDate.value.trim() !== "" &&
		rescheduleDate.value !== initialRescheduleDate.value,
);
const nextStepText = computed(() => formatNextAction(scheduleStore.state.diagnostics?.next_action));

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

onMounted(async () => {
	await load(route.params.uuid as string);
});

onBeforeUnmount(() => {
	if (copyResetTimer !== null) {
		clearTimeout(copyResetTimer);
	}
});

watch(
	() => route.params.uuid,
	async (uuid) => {
		if (typeof uuid === "string") {
			await load(uuid);
		}
	},
);

async function load(uuid: string): Promise<void> {
	copiedLink.value = false;
	await scheduleStore.loadSchedule(uuid);
	await scheduleStore.loadDiagnostics(uuid);
	syncRescheduleFields();
}

async function runAction(action: "retry" | "paymentLink"): Promise<void> {
	if (!current.value) {
		return;
	}

	copiedLink.value = false;
	await scheduleStore.runAction(action, current.value.uuid);
}

async function confirmCancel(): Promise<void> {
	if (!current.value) {
		return;
	}

	const ok = await scheduleStore.runAction("cancel", current.value.uuid);
	if (ok) {
		cancelDialog.value = false;
	}
}

async function confirmMarkPaid(): Promise<void> {
	if (!current.value) {
		return;
	}

	const ok = await scheduleStore.runAction("markPaid", current.value.uuid);
	if (ok) {
		markPaidDialog.value = false;
	}
}

async function submitReschedule(): Promise<void> {
	if (!canUpdateDueDate.value) {
		return;
	}

	const ok = await scheduleStore.rescheduleCurrent({
		due_date: rescheduleDate.value,
		due_timezone: rescheduleTimezone.value || context.siteTimezone || "UTC",
	});
	if (ok) {
		syncRescheduleFields();
	}
}

async function copyPaymentLink(): Promise<void> {
	const link = scheduleStore.state.paymentLink;
	if (!link) {
		return;
	}

	try {
		if (navigator.clipboard?.writeText) {
			await navigator.clipboard.writeText(link);
		} else {
			const input = document.createElement("input");
			input.value = link;
			document.body.appendChild(input);
			input.select();
			document.execCommand("copy");
			document.body.removeChild(input);
		}

		copiedLink.value = true;
		if (copyResetTimer !== null) {
			clearTimeout(copyResetTimer);
		}
		copyResetTimer = setTimeout(() => {
			copiedLink.value = false;
			copyResetTimer = null;
		}, 2000);
	} catch {
		copiedLink.value = false;
	}
}
</script>

<template>
	<div class="pp-page">
		<div class="pp-breadcrumb">
			<RouterLink class="pp-link" to="/schedules">← Back to schedules</RouterLink>
		</div>

		<el-alert v-if="scheduleStore.state.error" type="error" :title="scheduleStore.state.error" show-icon class="pp-alert" />
		<el-alert v-if="scheduleStore.state.success" type="success" :title="scheduleStore.state.success" show-icon class="pp-alert" />

		<section v-if="scheduleStore.state.loadingCurrent && !current" class="pp-card">
			<div class="pp-loading-block">Loading schedule details…</div>
		</section>

		<template v-else-if="current">
			<section class="pp-grid pp-grid--workspace">
				<div class="pp-stack">
					<article class="pp-card">
						<div class="pp-card__header">
							<div>
								<h3>{{ scheduleTitle(current) }}</h3>
								<p class="pp-panel__copy">
									Schedule {{ scheduleRef(current) }}
									<template v-if="current.customer_name"> · {{ current.customer_name }}</template>
									<template v-if="current.customer_email"> · {{ current.customer_email }}</template>
								</p>
							</div>
							<StatusBadge :status="current.status" />
						</div>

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

						<dl class="pp-kv-list pp-kv-list--two">
							<div class="pp-kv-row">
								<dt>Gateway</dt>
								<dd>{{ formatGateway(current.payment_method) }}</dd>
							</div>
							<div class="pp-kv-row">
								<dt>Collection</dt>
								<dd>{{ formatCollectionEngine(current.collection_engine) }}</dd>
							</div>
							<div v-if="current.deposit_order_id" class="pp-kv-row">
								<dt>Deposit order</dt>
								<dd>
									<a :href="fluentCartOrderUrl(current.deposit_order_id)" class="pp-link">
										#{{ current.deposit_order_id }} ↗
									</a>
								</dd>
							</div>
							<div v-if="current.balance_order_id" class="pp-kv-row">
								<dt>Balance order</dt>
								<dd>
									<a :href="fluentCartOrderUrl(current.balance_order_id)" class="pp-link">
										#{{ current.balance_order_id }} ↗
									</a>
								</dd>
							</div>
							<div v-if="current.product_id" class="pp-kv-row">
								<dt>Product</dt>
								<dd>
									<a :href="fluentCartProductUrl(current.product_id)" class="pp-link">
										{{ current.product_title || `Product #${current.product_id}` }} ↗
									</a>
								</dd>
							</div>
							<div class="pp-kv-row">
								<dt>Attempts</dt>
								<dd>{{ current.attempt_count ?? 0 }}</dd>
							</div>
						</dl>

						<div v-if="!isFinal" class="pp-action-row">
							<el-button v-if="!isAutomatic && !isExpired" type="primary" :loading="scheduleStore.state.actioning" @click="runAction('paymentLink')">
								Create payment link
							</el-button>
							<el-button v-if="isAutomatic && !isExpired" :loading="scheduleStore.state.actioning" @click="runAction('retry')">
								Retry charge
							</el-button>
							<el-button type="success" plain @click="markPaidDialog = true">Mark paid</el-button>
							<el-button type="danger" plain @click="cancelDialog = true">Cancel schedule</el-button>
						</div>

						<el-alert
							v-if="scheduleStore.state.paymentLink"
							type="info"
							title="Payment link ready"
							show-icon
							class="pp-alert-spaced"
						>
							<template #default>
								<div class="pp-payment-link-row">
									<a :href="scheduleStore.state.paymentLink" target="_blank" rel="noreferrer" class="pp-link pp-payment-link-row__url">
										{{ scheduleStore.state.paymentLink }}
									</a>
									<button type="button" class="pp-native-button pp-copy-button" @click="copyPaymentLink">
										{{ copiedLink ? "Copied" : "Copy link" }}
									</button>
								</div>
							</template>
						</el-alert>
					</article>

					<article class="pp-card">
						<div class="pp-card__header">
							<h4>Activity</h4>
						</div>
						<EventLog :events="scheduleStore.state.diagnostics?.recent_events ?? []" />
					</article>
				</div>

				<aside class="pp-stack">
					<article v-if="!isFinal && (!isAutomatic || isExpired)" class="pp-card">
						<div class="pp-card__header">
							<h4>Reschedule due date</h4>
						</div>
						<div class="pp-reschedule-form">
							<el-date-picker
								v-model="rescheduleDate"
								class="pp-element-date-picker"
								popper-class="pp-element-date-popper"
								type="date"
								format="YYYY-MM-DD"
								value-format="YYYY-MM-DD"
								placeholder="Select new due date"
								:disabled-date="isPastDate"
								:clearable="false"
								style="width: 100%"
							/>
							<p class="pp-panel__copy">Timezone: {{ rescheduleTimezone }}</p>
							<p v-if="isAutomatic" class="pp-panel__copy">
								The automatic charge stops and the customer pays by link instead.
							</p>
							<el-button
								:disabled="!canUpdateDueDate"
								:loading="scheduleStore.state.actioning"
								@click="submitReschedule"
							>
								Update due date
							</el-button>
						</div>
					</article>

					<article v-if="scheduleStore.state.diagnostics" class="pp-card">
						<div class="pp-card__header">
							<h4>Next step</h4>
						</div>
						<p class="pp-panel__copy">{{ nextStepText }}</p>
					</article>
				</aside>
			</section>
		</template>

		<DestructiveActionDialog
			v-model="cancelDialog"
			title="Cancel schedule"
			body="Cancel this schedule and stop any future balance collection for this order."
			confirm-label="Cancel schedule"
			confirm-type="danger"
			:loading="scheduleStore.state.actioning"
			@confirm="confirmCancel"
		/>
		<DestructiveActionDialog
			v-model="markPaidDialog"
			title="Mark balance as paid"
			body="Mark the remaining balance as paid manually. Use this only if the payment was received outside FluentCart."
			confirm-label="Mark paid"
			confirm-type="success"
			:loading="scheduleStore.state.actioning"
			@confirm="confirmMarkPaid"
		/>
	</div>
</template>
