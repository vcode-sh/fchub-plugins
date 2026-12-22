<script setup lang="ts">
import { Alert, Badge, EmptyState, Section } from "@fluent-cart/ui";
import { computed, onMounted, ref } from "@fluent-cart/vue";

import { fetchGatewayMatrix } from "@/api/diagnostics";
import type { GatewayMatrixRow } from "@/api/schemas";
import { getAppContext } from "@/app/context";
import {
	formatCollectionBehaviour,
	formatProofResult,
	formatShortDate,
} from "@/app/formatters";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import { type BadgeTone, useSpaRouter } from "@/spa/spa-runtime";

const spaRouter = useSpaRouter();
const locale = getAppContext().locale.replace("_", "-");

const collectionMode = ref("prefer_auto");
const rows = ref<GatewayMatrixRow[]>([]);
const loading = ref(true);
const error = ref("");
const showDisabled = ref(false);

const visibleRows = computed(() =>
	showDisabled.value ? rows.value : rows.value.filter((row) => row.enabled),
);
const disabledCount = computed(() => rows.value.filter((row) => !row.enabled).length);

function behaviourBadgeType(behaviour: string): BadgeTone {
	const key = behaviour.trim().toLowerCase();
	if (key === "blocked") {
		return "error";
	}
	if (key === "fluentcart_subscription" || key === "native_subscription") {
		return "success";
	}
	return "info";
}

async function loadGateways(mode = collectionMode.value): Promise<void> {
	collectionMode.value = mode;
	loading.value = true;
	error.value = "";

	try {
		const payload = await fetchGatewayMatrix(mode);
		rows.value = Array.isArray(payload.gateways) ? payload.gateways : [];
	} catch (err: unknown) {
		error.value = err instanceof Error ? err.message : "Could not load payment gateways.";
	} finally {
		loading.value = false;
	}
}

onMounted(() => {
	void loadGateways();
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-spa-root fct-layout-width">
		<PaymentPlansSpaNav active-tab="gateways" />
		<div class="pp-page">
			<Alert v-if="error" type="error" :content="error" />

			<Section title="Payment gateways" flush divided>
				<template #description>
					Preview how each FluentCart gateway behaves under a given collection mode.
					<button type="button" class="pp-link pp-link--button" @click="spaRouter.push('/settings/payments')">
						FluentCart Payment Settings ↗
					</button>
				</template>

				<template #actions>
					<div class="pp-inline-actions">
						<div class="pp-filter-pills" role="group" aria-label="Gateway visibility">
							<button
								type="button"
								class="pp-filter-pill"
								:class="{ 'is-active': !showDisabled }"
								@click="showDisabled = false"
							>
								Enabled
							</button>
							<button
								type="button"
								class="pp-filter-pill"
								:class="{ 'is-active': showDisabled }"
								@click="showDisabled = true"
							>
								All ({{ rows.length }})
							</button>
						</div>
						<div class="pp-preview-mode-control">
							<label for="pp-spa-preview-mode" class="pp-inline-label">Preview mode:</label>
							<el-select
								id="pp-spa-preview-mode"
								:model-value="collectionMode"
								style="width: 190px"
								@update:model-value="loadGateways($event)"
							>
								<el-option value="prefer_auto" label="Prefer automatic" />
								<el-option value="manual_only" label="Payment links only" />
								<el-option value="require_auto" label="Require automatic" />
							</el-select>
						</div>
					</div>
				</template>

				<div v-if="loading && rows.length === 0" class="pp-loading-block">
					Loading payment gateways…
				</div>

				<div v-else-if="visibleRows.length > 0" class="pp-table-wrap">
					<table class="pp-clean-table">
						<thead>
							<tr>
								<th>Gateway</th>
								<th>Auto billing</th>
								<th>Preview behaviour</th>
								<th>Last activity</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="row in visibleRows" :key="row.slug">
								<td class="pp-cell-nowrap">
									<div class="pp-gateway-cell">
										<span class="pp-cell-strong">{{ row.title }}</span>
										<span class="pp-dot-status" :class="row.enabled ? 'is-on' : 'is-off'">
											{{ row.enabled ? "Enabled" : "Disabled" }}
										</span>
									</div>
								</td>
								<td class="pp-cell-nowrap">
									<span class="pp-capability-text">
										{{ row.subscriptions_support ? "Supported" : "Payment links only" }}
									</span>
								</td>
								<td class="pp-cell-nowrap">
									<Badge
										:type="behaviourBadgeType(row.selected_collection_behaviour)"
										:text="formatCollectionBehaviour(row.selected_collection_behaviour)"
									/>
								</td>
								<td class="pp-cell-nowrap">
									<span>{{ formatProofResult(row.last_proof_result.result) }}</span>
									<span v-if="row.last_proof_result.updated_at_gmt" class="pp-row-meta">
										{{ formatShortDate(row.last_proof_result.updated_at_gmt, locale) }}
									</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>

				<EmptyState
					v-else
					size="sm"
					variant="no-results"
					title="No gateways match this view"
					:text="!showDisabled && disabledCount > 0 ? 'No enabled gateways found. Switch to All to inspect inactive gateways.' : 'Configure a payment gateway in FluentCart Payment Settings.'"
				>
					<template v-if="!showDisabled && disabledCount > 0" #actions>
						<el-button @click="showDisabled = true">Show all gateways</el-button>
					</template>
				</EmptyState>
			</Section>
		</div>
	</div>
</template>
