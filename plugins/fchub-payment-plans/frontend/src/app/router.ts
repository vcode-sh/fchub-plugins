import { createRouter, createWebHashHistory } from "vue-router";

import { routes } from "@/router/routes";

export function createAppRouter() {
	return createRouter({
		history: createWebHashHistory(),
		routes,
		scrollBehavior() {
			return { top: 0 };
		},
	});
}
