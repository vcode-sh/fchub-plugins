import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";

import type { GatewayMatrixRow } from "@/api/schemas";
import GatewayCapabilityTable from "@/components/gateway-capability-table.vue";

const stubs = {
	ElTag: {
		props: ["type"],
		template: "<span class='el-tag' :data-type='type'><slot /></span>",
	},
};

function makeRow(overrides: Partial<GatewayMatrixRow> = {}): GatewayMatrixRow {
	return {
		slug: "stripe",
		title: "Stripe",
		enabled: true,
		subscriptions_support: true,
		selected_collection_mode: "prefer_auto",
		selected_collection_behaviour: "fluentcart_subscription",
		collection_behaviours: { prefer_auto: "fluentcart_subscription" },
		last_proof_result: {
			result: "paid",
			schedule_uuid: "schedule-1",
			status: "paid",
			collection_engine: "fluentcart_subscription",
			updated_at_gmt: "2026-04-25 09:00:00",
		},
		...overrides,
	};
}

describe("GatewayCapabilityTable", () => {
	it("maps auto, manual, and blocked behaviours to success, info, and danger tags and handles disabled gateways", () => {
		const wrapper = mount(GatewayCapabilityTable, {
			props: {
				rows: [
					makeRow({
						slug: "redsys",
						title: "Redsys",
						selected_collection_behaviour: "fluentcart_subscription",
					}),
					makeRow({
						slug: "offline_payment",
						title: "Offline Payment",
						subscriptions_support: false,
						selected_collection_behaviour: "blocked",
						last_proof_result: {
							result: "not_proven",
							schedule_uuid: null,
							status: null,
							collection_engine: null,
							updated_at_gmt: null,
						},
					}),
					makeRow({
						slug: "bank_transfer",
						title: "Bank Transfer",
						enabled: false,
						subscriptions_support: false,
						selected_collection_behaviour: "disabled",
						last_proof_result: {
							result: "not_proven",
							schedule_uuid: null,
							status: null,
							collection_engine: null,
							updated_at_gmt: null,
						},
					}),
				],
			},
			global: { stubs },
		});

		const tags = wrapper.findAll(".el-tag");
		expect(tags).toHaveLength(3);
		expect(tags[0]?.attributes("data-type")).toBe("success");
		expect(tags[1]?.attributes("data-type")).toBe("danger");
		expect(tags[2]?.attributes("data-type")).toBe("info");

		expect(wrapper.text()).toContain("Redsys");
		expect(wrapper.text()).toContain("Verified");
		expect(wrapper.text()).toContain("Apr 25, 2026");
		expect(wrapper.text()).toContain("Disabled");
		// Only the row with updated_at_gmt renders the date meta span.
		expect(wrapper.findAll(".pp-row-meta")).toHaveLength(1);
	});

	it("renders empty state note instead of a table when rows list is empty", () => {
		const wrapper = mount(GatewayCapabilityTable, {
			props: { rows: [] },
			global: { stubs },
		});

		expect(wrapper.find("table").exists()).toBe(false);
		expect(wrapper.find(".pp-empty-note").exists()).toBe(true);
	});
});
