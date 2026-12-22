<script setup lang="ts">
import { computed, onMounted, ref } from "vue";

import { fluentCartPaymentSettingsUrl } from "@/app/fluentcart-links";
import GatewayCapabilityTable from "@/components/gateway-capability-table.vue";
import { diagnosticsStore } from "@/stores/diagnostics-store";

const showDisabled = ref(false);
const paymentSettingsUrl = fluentCartPaymentSettingsUrl();

const visibleRows = computed(() => {
	const rows = diagnosticsStore.state.rows;
	return showDisabled.value ? rows : rows.filter((row) => row.enabled);
});

const disabledCount = computed(
	() => diagnosticsStore.state.rows.filter((row) => !row.enabled).length,
);

onMounted(async () => {
	await diagnosticsStore.load();
});
</script>

<template>
	<div class="pp-page">
		<el-alert v-if="diagnosticsStore.state.error" type="error" :title="diagnosticsStore.state.error" show-icon class="pp-alert" />

		<section class="pp-card">
			<div class="pp-card__header pp-card__header--wrap">
				<div>
					<h3>Payment gateways</h3>
					<p class="pp-panel__copy">
						Preview how each FluentCart gateway behaves under a given collection mode.
						<a :href="paymentSettingsUrl" class="pp-link">FluentCart Payment Settings ↗</a>
					</p>
				</div>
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
							All ({{ diagnosticsStore.state.rows.length }})
						</button>
					</div>
					<div class="pp-preview-mode-control">
						<label for="pp-preview-mode" class="pp-inline-label">Preview mode:</label>
						<el-select
							id="pp-preview-mode"
							:model-value="diagnosticsStore.state.collectionMode"
							style="width: 190px"
							@update:model-value="diagnosticsStore.load($event)"
						>
							<el-option value="prefer_auto" label="Prefer automatic" />
							<el-option value="manual_only" label="Payment links only" />
							<el-option value="require_auto" label="Require automatic" />
						</el-select>
					</div>
				</div>
			</div>

			<div v-if="diagnosticsStore.state.loading && diagnosticsStore.state.rows.length === 0" class="pp-loading-block">
				Loading payment gateways…
			</div>

			<template v-else>
				<GatewayCapabilityTable :rows="visibleRows" />

				<p v-if="!showDisabled && visibleRows.length === 0 && disabledCount > 0" class="pp-empty-note">
					No enabled gateways found. Switch to "All" to inspect inactive gateways.
				</p>
			</template>
		</section>
	</div>
</template>
