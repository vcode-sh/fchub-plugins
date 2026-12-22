import FluentCartProductPlanView from "@/fluentcart-product-route-component";
import PaymentPlansDashboardSpa from "@/spa/PaymentPlansDashboardSpa.vue";
import PaymentPlansGatewaysSpa from "@/spa/PaymentPlansGatewaysSpa.vue";
import PaymentPlansScheduleDetailSpa from "@/spa/PaymentPlansScheduleDetailSpa.vue";
import PaymentPlansSchedulesSpa from "@/spa/PaymentPlansSchedulesSpa.vue";
import PaymentPlansSettingsSpa from "@/spa/PaymentPlansSettingsSpa.vue";
import "@/styles/app.css";

declare global {
	interface Window {
		fluent_cart_admin?: {
			hooks?: {
				addFilter(
					filterName: string,
					namespace: string,
					callback: (routes: FluentCartRoutes) => FluentCartRoutes,
				): void;
			};
		};
	}
}

export interface FluentCartRoute {
	name?: string;
	path?: string;
	props?: boolean;
	component?: unknown;
	meta?: Record<string, unknown>;
}

export interface FluentCartRoutes {
	product_route?: {
		children?: FluentCartRoute[];
	};
	fchub_payment_plans?: FluentCartRoute;
	fchub_payment_plans_schedules?: FluentCartRoute;
	fchub_payment_plans_schedule_detail?: FluentCartRoute;
	fchub_payment_plans_gateways?: FluentCartRoute;
	fchub_payment_plans_settings?: FluentCartRoute;
	[key: string]: unknown;
}

const PRODUCT_ROUTE_NAME = "fchub_payment_plans";

export function registerFluentCartRoutes(routes: FluentCartRoutes): FluentCartRoutes {
	routes.fchub_payment_plans = {
		name: "fchub_payment_plans_dashboard",
		path: "/payment-plans",
		component: PaymentPlansDashboardSpa,
		meta: {
			active_menu: "fchub_payment_plans",
			title: "Payment Plans",
			permission: ["orders/view"],
		},
	};

	routes.fchub_payment_plans_schedules = {
		name: "fchub_payment_plans_schedules",
		path: "/payment-plans/schedules",
		component: PaymentPlansSchedulesSpa,
		meta: {
			active_menu: "fchub_payment_plans",
			title: "Payment Plan Schedules",
			permission: ["orders/view"],
		},
	};

	routes.fchub_payment_plans_schedule_detail = {
		name: "fchub_payment_plans_schedule_detail",
		path: "/payment-plans/schedules/:uuid",
		props: true,
		component: PaymentPlansScheduleDetailSpa,
		meta: {
			active_menu: "fchub_payment_plans",
			title: "Schedule Details",
			permission: ["orders/view"],
		},
	};

	routes.fchub_payment_plans_gateways = {
		name: "fchub_payment_plans_gateways",
		path: "/payment-plans/gateways",
		component: PaymentPlansGatewaysSpa,
		meta: {
			active_menu: "fchub_payment_plans",
			title: "Payment Plan Gateways",
			permission: ["orders/view"],
		},
	};

	routes.fchub_payment_plans_settings = {
		name: "fchub_payment_plans_settings",
		path: "/payment-plans/settings",
		component: PaymentPlansSettingsSpa,
		meta: {
			active_menu: "fchub_payment_plans",
			title: "Payment Plan Settings",
			permission: ["orders/view"],
		},
	};

	const children = routes.product_route?.children;
	if (Array.isArray(children) && !children.some((route) => route.name === PRODUCT_ROUTE_NAME)) {
		children.push({
			name: PRODUCT_ROUTE_NAME,
			path: "payment-plan",
			props: true,
			component: FluentCartProductPlanView,
			meta: {
				active_menu: "products",
				title: "Payment Plan",
				permission: ["products/view", "products/edit"],
			},
		});
	}

	return routes;
}

const hooks = window.fluent_cart_admin?.hooks;

if (hooks?.addFilter) {
	hooks.addFilter(
		"fluent_cart_routes",
		"fchub_payment_plans_product_route",
		registerFluentCartRoutes,
	);
}

function syncActiveMenuClass(): void {
	const item = document.querySelector(
		".fct-admin-product-menu .fct_menu_fchub_payment_plans",
	);
	if (item instanceof HTMLElement) {
		item.classList.toggle(
			"active-menu",
			/^#\/products\/\d+\/payment-plan(?:\/|$)/.test(location.hash),
		);
	}
}

syncActiveMenuClass();
if (document.readyState === "loading") {
	document.addEventListener("DOMContentLoaded", syncActiveMenuClass, { once: true });
}
window.addEventListener("hashchange", syncActiveMenuClass);
