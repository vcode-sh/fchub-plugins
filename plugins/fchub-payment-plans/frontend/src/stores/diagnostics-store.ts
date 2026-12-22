import { reactive } from "vue";

import { fetchGatewayMatrix } from "@/api/diagnostics";
import type { GatewayMatrixRow } from "@/api/schemas";

export function createDiagnosticsStore(api = { fetchGatewayMatrix }) {
	const state = reactive({
		collectionMode: "prefer_auto",
		rows: [] as GatewayMatrixRow[],
		loading: false,
		error: "",
	});

	async function load(collectionMode = state.collectionMode): Promise<void> {
		state.collectionMode = collectionMode;
		state.loading = true;
		state.error = "";

		try {
			const payload = await api.fetchGatewayMatrix(collectionMode);
			state.rows = payload.gateways;
		} catch (error) {
			state.error = error instanceof Error ? error.message : "The request failed.";
		} finally {
			state.loading = false;
		}
	}

	return {
		state,
		load,
	};
}

export const diagnosticsStore = createDiagnosticsStore();
