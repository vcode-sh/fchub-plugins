import type { RouteRecordRaw } from "vue-router";

import DashboardView from "@/views/dashboard-view.vue";
import DiagnosticsView from "@/views/diagnostics-view.vue";
import ProductSetupView from "@/views/product-setup-view.vue";
import ScheduleDetailView from "@/views/schedule-detail-view.vue";
import SchedulesListView from "@/views/schedules-list-view.vue";
import SettingsView from "@/views/settings-view.vue";

export const routes: RouteRecordRaw[] = [
	{
		path: "/",
		name: "dashboard",
		component: DashboardView,
		meta: {
			title: "Dashboard",
		},
	},
	{
		path: "/products/:productId?",
		name: "product-setup",
		component: ProductSetupView,
		meta: {
			title: "Product Setup",
		},
	},
	{
		path: "/schedules",
		name: "schedules",
		component: SchedulesListView,
		meta: {
			title: "Schedules",
		},
	},
	{
		path: "/schedules/:uuid",
		name: "schedule-detail",
		component: ScheduleDetailView,
		meta: {
			title: "Schedule",
		},
	},
	{
		path: "/diagnostics",
		name: "diagnostics",
		component: DiagnosticsView,
		meta: {
			title: "Gateways",
		},
	},
	{
		path: "/settings",
		name: "settings",
		component: SettingsView,
		meta: {
			title: "Settings",
		},
	},
];
