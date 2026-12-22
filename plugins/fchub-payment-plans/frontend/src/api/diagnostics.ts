import { apiClient } from "@/api/client";
import type { GatewayMatrixPayload } from "@/api/schemas";

export function fetchGatewayMatrix(collectionMode: string) {
	return apiClient.get<GatewayMatrixPayload>(`diagnostics/gateways?collection_mode=${collectionMode}`);
}
