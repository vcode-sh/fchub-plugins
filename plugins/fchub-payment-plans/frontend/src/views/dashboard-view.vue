<script setup lang="ts">
import { computed, onMounted } from "vue";
import { RouterLink } from "vue-router";

import StatusBadge from "@/components/status-badge.vue";
import { getAppContext } from "@/app/context";
import { fluentCartProductsUrl } from "@/app/fluentcart-links";
import {
	formatGateway,
	formatShortDate,
	scheduleRef,
	scheduleTitle,
} from "@/app/formatters";
import { formatMoney } from "@/app/intl";
import { diagnosticsStore } from "@/stores/diagnostics-store";
import { scheduleStore } from "@/stores/schedule-store";

const context = getAppContext();
const locale = context.locale.replace("_", "-");
const productsUrl = fluentCartProductsUrl();

const schedules = computed(() => scheduleStore.state.items);
const recentSchedules = computed(() => schedules.value.slice(0, 8));
const enabledGateways = computed(() =>
	diagnosticsStore.state.rows.filter((row) => row.enabled),
);

const outstandingLines = computed(() => {
	const byCurrency = scheduleStore.state.summary.outstanding_by_currency ?? {};
	const entries = Object.entries(byCurrency).filter(([, amount]) => Number(amount) > 0);
	if (entries.length === 0) {
		return [formatMoney(0, context.currencyFormat?.code || "EUR", locale)];
	}

	return entries.map(([currency, amount]) => formatMoney(Number(amount), currency, locale));
});

interface DashboardMetric {
	label: string;
	values: string[];
	tone: "default" | "warning" | "success";
	to: string;
}

const metrics = computed<DashboardMetric[]>(() => {
	const counts = scheduleStore.state.counts;

	return [
		{
			label: "Active plans",
			values: [String(counts.active)],
			tone: "default",
			to: "/schedules?status=active",
		},
		{
			label: "Needs attention",
			values: [String(counts.attention)],
			tone: counts.attention > 0 ? "warning" : "default",
			to: "/schedules?status=attention",
		},
		{
			label: "Outstanding balance",
			values: outstandingLines.value,
			tone: "default",
			to: "/schedules?status=active",
		},
		{
			label: "Paid in full",
			values: [String(counts.paid)],
			tone: "success",
			to: "/schedules?status=paid",
		},
	];
});

function money(amount: unknown, currency: unknown): string {
	return formatMoney(Number(amount ?? 0), String(currency ?? "EUR"), locale);
}

onMounted(async () => {
	await Promise.all([scheduleStore.loadList({ page: 1, perPage: 8 }), diagnosticsStore.load()]);
});
</script>

<template>
	<div class="pp-page">
		<el-alert v-if="scheduleStore.state.error" type="error" :title="scheduleStore.state.error" show-icon class="pp-alert" />
		<el-alert v-if="diagnosticsStore.state.error" type="error" :title="diagnosticsStore.state.error" show-icon class="pp-alert" />

		<section class="pp-grid pp-grid--four">
			<RouterLink
				v-for="item in metrics"
				:key="item.label"
				:to="item.to"
				class="pp-card pp-kpi pp-kpi--link"
				:class="`pp-kpi--${item.tone}`"
			>
				<span class="pp-kpi__label">{{ item.label }}</span>
				<strong v-if="item.values.length === 1" class="pp-kpi__value">{{ item.values[0] }}</strong>
				<div v-else class="pp-kpi__currencies">
					<strong v-for="line in item.values" :key="line" class="pp-kpi__value pp-kpi__value--compact">
						{{ line }}
					</strong>
				</div>
			</RouterLink>
		</section>

		<section class="pp-grid pp-grid--dashboard">
			<article class="pp-card">
				<div class="pp-card__header">
					<h3>Recent schedules</h3>
					<RouterLink class="pp-link" to="/schedules">View all →</RouterLink>
				</div>

				<div v-if="scheduleStore.state.loadingList && recentSchedules.length === 0" class="pp-loading-block">
					Loading recent schedules…
				</div>

				<div v-else-if="recentSchedules.length === 0" class="pp-empty-inline">
					<p>No payment plan orders yet. Enable a payment plan on any FluentCart product to get started.</p>
					<a class="pp-native-button pp-native-button--primary" :href="productsUrl">Open products</a>
				</div>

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
									<RouterLink class="pp-row-primary" :to="`/schedules/${row.uuid}`">
										<span class="pp-row-title">{{ scheduleTitle(row) }}</span>
										<span class="pp-row-meta">{{ scheduleRef(row) }}<template v-if="row.customer_email"> · {{ row.customer_email }}</template></span>
									</RouterLink>
								</td>
								<td class="pp-cell-nowrap">
									<StatusBadge :status="row.status" />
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
			</article>

			<aside class="pp-stack">
				<article class="pp-card">
					<div class="pp-card__header">
						<h3>Active gateways</h3>
						<RouterLink class="pp-link" to="/diagnostics">Manage →</RouterLink>
					</div>

					<div v-if="diagnosticsStore.state.loading && enabledGateways.length === 0" class="pp-loading-block">
						Loading gateways…
					</div>

					<ul v-else-if="enabledGateways.length > 0" class="pp-gateway-list">
						<li v-for="gw in enabledGateways" :key="gw.slug" class="pp-gateway-list__item">
							<span class="pp-gateway-list__name">{{ gw.title }}</span>
							<el-tag
								:type="gw.subscriptions_support ? 'success' : 'info'"
								effect="light"
								size="small"
								class="pp-status-tag"
							>
								{{ gw.subscriptions_support ? "Auto billing" : "Payment links" }}
							</el-tag>
						</li>
					</ul>
					<p v-else class="pp-empty-note">
						No active FluentCart gateways detected.
					</p>
				</article>
			</aside>
		</section>
	</div>
</template>
