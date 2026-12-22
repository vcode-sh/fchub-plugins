<script setup lang="ts">
import type { GatewayMatrixRow } from "@/api/schemas";
import { getAppContext } from "@/app/context";
import {
	formatCollectionBehaviour,
	formatProofResult,
	formatShortDate,
} from "@/app/formatters";

defineProps<{
	rows: GatewayMatrixRow[];
}>();

const locale = getAppContext().locale.replace("_", "-");

function behaviourTagType(behaviour: string): "danger" | "success" | "info" {
	const key = behaviour.trim().toLowerCase();
	if (key === "blocked") {
		return "danger";
	}
	if (key === "fluentcart_subscription" || key === "native_subscription") {
		return "success";
	}

	return "info";
}
</script>

<template>
	<div class="pp-table-wrap">
		<table v-if="rows.length > 0" class="pp-clean-table">
			<thead>
				<tr>
					<th>Gateway</th>
					<th>Auto billing</th>
					<th>Preview behaviour</th>
					<th>Last activity</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.slug">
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
						<el-tag
							:type="behaviourTagType(row.selected_collection_behaviour)"
							effect="light"
							class="pp-status-tag"
						>
							{{ formatCollectionBehaviour(row.selected_collection_behaviour) }}
						</el-tag>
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
		<p v-else class="pp-empty-note">No gateways match this view.</p>
	</div>
</template>
