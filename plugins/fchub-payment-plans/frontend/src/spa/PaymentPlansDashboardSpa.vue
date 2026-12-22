<script setup lang="ts">
import { Alert, Badge, EmptyState, Section, StatGrid, StatTile } from "@fluent-cart/ui";
import { computed, onMounted, ref } from "@fluent-cart/vue";

import { fetchGatewayMatrix } from "@/api/diagnostics";
import { fetchSchedules } from "@/api/schedules";
import type {
	GatewayMatrixRow,
	Schedule,
	ScheduleCounts,
	ScheduleSummary,
} from "@/api/schemas";
import { getAppContext } from "@/app/context";
import {
	formatGateway,
	formatShortDate,
	formatStatusLabel,
	isFinalStatus,
	needsAttentionStatus,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import { statusBadgeType, useSpaRouter } from "@/spa/spa-runtime";

const context = getAppContext();
const locale = context.locale.replace("_", "-");
const spaRouter = useSpaRouter();

const items = ref<Schedule[]>([]);
const counts = ref<ScheduleCounts>({ all: 0, attention: 0, active: 0, paid: 0, closed: 0 });
const summary = ref<ScheduleSummary>({ outstanding_by_currency: {} });
const gateways = ref<GatewayMatrixRow[]>([]);
const loadingSchedules = ref(true);
const loadingGateways = ref(true);
const scheduleError = ref("");
const gatewayError = ref("");

const recentSchedules = computed(() => items.value.slice(0, 8));
const enabledGateways = computed(() => gateways.value.filter((row) => row.enabled));

const outstandingLines = computed(() => {
	const byCurrency = summary.value.outstanding_by_currency ?? {};
	const entries = Object.entries(byCurrency).filter(([, amount]) => Number(amount) > 0);
	if (entries.length === 0) {
		return [formatMoney(0, context.currencyFormat?.code || "EUR", locale)];
	}

	return entries.map(([currency, amount]) => formatMoney(Number(amount), currency, locale));
});

interface DashboardMetric {
	label: string;
	primaryValue: string;
	extraValues: string[];
	tone: "default" | "warning" | "success";
	status: string;
}

const metrics = computed<DashboardMetric[]>(() => [
	{
		label: "Active plans",
		primaryValue: String(counts.value.active),
		extraValues: [],
		tone: "default",
		status: "active",
	},
	{
		label: "Needs attention",
		primaryValue: String(counts.value.attention),
		extraValues: [],
		tone: counts.value.attention > 0 ? "warning" : "default",
		status: "attention",
	},
	{
		label: "Outstanding balance",
		primaryValue: outstandingLines.value[0] ?? "",
		extraValues: outstandingLines.value.slice(1),
		tone: "default",
		status: "active",
	},
	{
		label: "Paid in full",
		primaryValue: String(counts.value.paid),
		extraValues: [],
		tone: "success",
		status: "paid",
	},
]);

function money(amount: unknown, currency: unknown): string {
	return formatMoney(Number(amount ?? 0), String(currency ?? "EUR"), locale);
}

function openSchedules(status?: string): void {
	if (status) {
		spaRouter.push({ path: "/payment-plans/schedules", query: { status } });
		return;
	}
	spaRouter.push("/payment-plans/schedules");
}

function openSchedule(uuid: string): void {
	spaRouter.push(`/payment-plans/schedules/${uuid}`);
}

async function loadDashboard(): Promise<void> {
	loadingSchedules.value = true;
	loadingGateways.value = true;
	scheduleError.value = "";
	gatewayError.value = "";

	const schedulesTask = fetchSchedules({ page: 1, perPage: 8 })
		.then((payload) => {
			const loaded = Array.isArray(payload.schedules) ? payload.schedules : [];
			items.value = loaded;
			counts.value = payload.counts ?? {
				all: loaded.length,
				attention: loaded.filter((item) => needsAttentionStatus(item.status)).length,
				active: loaded.filter((item) => !isFinalStatus(item.status)).length,
				paid: loaded.filter((item) => item.status === "paid").length,
				closed: loaded.filter((item) => item.status === "canceled" || item.status === "expired").length,
			};
			summary.value = payload.summary ?? { outstanding_by_currency: {} };
		})
		.catch((error: unknown) => {
			scheduleError.value = error instanceof Error ? error.message : "Could not load schedules.";
		})
		.finally(() => {
			loadingSchedules.value = false;
		});

	const gatewaysTask = fetchGatewayMatrix("prefer_auto")
		.then((payload) => {
			gateways.value = Array.isArray(payload.gateways) ? payload.gateways : [];
		})
		.catch((error: unknown) => {
			gatewayError.value = error instanceof Error ? error.message : "Could not load gateways.";
		})
		.finally(() => {
			loadingGateways.value = false;
		});

	await Promise.all([schedulesTask, gatewaysTask]);
}

onMounted(() => {
	void loadDashboard();
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-spa-root fct-layout-width">
		<PaymentPlansSpaNav active-tab="dashboard" />
		<div class="pp-page">
			<Alert v-if="scheduleError" type="error" :content="scheduleError" />
			<Alert v-if="gatewayError" type="error" :content="gatewayError" />

			<StatGrid :columns="4">
				<StatTile
					v-for="item in metrics"
					:key="item.label"
					:label="item.label"
					:value="item.primaryValue"
					:loading="loadingSchedules && items.length === 0"
					class="pp-stat-tile"
					:class="`pp-stat-tile--${item.tone}`"
					role="button"
					tabindex="0"
					@click="openSchedules(item.status)"
					@keydown.enter.prevent="openSchedules(item.status)"
					@keydown.space.prevent="openSchedules(item.status)"
				>
					<template v-if="item.extraValues.length > 0" #footer>
						<div class="pp-stat-tile__extra">
							<span v-for="line in item.extraValues" :key="line">{{ line }}</span>
						</div>
					</template>
				</StatTile>
			</StatGrid>

			<section class="pp-grid pp-grid--dashboard">
				<Section title="Recent schedules" flush divided>
					<template #actions>
						<button type="button" class="pp-link pp-link--button" @click="openSchedules()">
							View all →
						</button>
					</template>

					<div v-if="loadingSchedules && recentSchedules.length === 0" class="pp-loading-block">
						Loading recent schedules…
					</div>

					<EmptyState
						v-else-if="recentSchedules.length === 0"
						size="sm"
						title="No payment plan orders yet"
						text="Enable a payment plan on any FluentCart product to get started."
					>
						<template #actions>
							<el-button type="primary" @click="spaRouter.push('/products')">
								Open products
							</el-button>
						</template>
					</EmptyState>

					<div v-else class="pp-table-wrap">
						<table class="pp-clean-table">
							<thead>
								<tr>
									<th>Schedule</th>
									<th>Status</th>
									<th>Balance</th>
									<th>Due date</th>
									<th>Gateway</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="row in recentSchedules" :key="row.uuid">
									<td>
										<button type="button" class="pp-row-primary pp-row-primary--button" @click="openSchedule(row.uuid)">
											<span class="pp-row-title">{{ scheduleTitle(row) }}</span>
											<span class="pp-row-meta">{{ scheduleRef(row) }}<template v-if="row.customer_email"> · {{ row.customer_email }}</template></span>
										</button>
									</td>
									<td class="pp-cell-nowrap">
										<Badge :type="statusBadgeType(row.status)" :text="formatStatusLabel(row.status)" />
									</td>
									<td class="pp-cell-nowrap">
										<span class="pp-cell-strong">{{ money(row.balance_amount, row.currency) }}</span>
										<span class="pp-row-meta">Deposit {{ money(row.deposit_amount, row.currency) }}</span>
									</td>
									<td class="pp-cell-nowrap">
										{{ formatShortDate(row.due_at_local || row.due_at_gmt, locale) }}
									</td>
									<td class="pp-cell-nowrap">
										{{ formatGateway(row.payment_method) }}
									</td>
								</tr>
							</tbody>
						</table>
					</div>
				</Section>

				<aside class="pp-stack">
					<Section title="Active gateways" divided>
						<template #actions>
							<button type="button" class="pp-link pp-link--button" @click="spaRouter.push('/payment-plans/gateways')">
								Manage →
							</button>
						</template>

						<div v-if="loadingGateways && enabledGateways.length === 0" class="pp-loading-block">
							Loading gateways…
						</div>

						<ul v-else-if="enabledGateways.length > 0" class="pp-gateway-list">
							<li v-for="gw in enabledGateways" :key="gw.slug" class="pp-gateway-list__item">
								<span class="pp-gateway-list__name">{{ gw.title }}</span>
								<Badge
									:type="gw.subscriptions_support ? 'success' : 'info'"
									size="small"
									:text="gw.subscriptions_support ? 'Auto billing' : 'Payment links'"
								/>
							</li>
						</ul>
						<p v-else class="pp-empty-note">
							No active FluentCart gateways detected.
						</p>
					</Section>
				</aside>
			</section>
		</div>
	</div>
</template>
