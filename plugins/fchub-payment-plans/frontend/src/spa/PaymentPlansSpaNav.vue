<script setup lang="ts">
import { Badge } from "@fluent-cart/ui";

import { getAppContext } from "@/app/context";
import { useSpaRouter } from "@/spa/spa-runtime";

export type SpaTabKey = "dashboard" | "schedules" | "gateways" | "settings";

defineProps<{
	activeTab: SpaTabKey;
}>();

const context = getAppContext();
const spaRouter = useSpaRouter();

const navItems: Array<{ key: SpaTabKey; label: string; path: string }> = [
	{ key: "dashboard", label: "Dashboard", path: "/payment-plans" },
	{ key: "schedules", label: "Schedules", path: "/payment-plans/schedules" },
	{ key: "gateways", label: "Gateways", path: "/payment-plans/gateways" },
	{ key: "settings", label: "Settings", path: "/payment-plans/settings" },
];

function go(path: string): void {
	spaRouter.push(path);
}
</script>

<template>
	<header class="pp-spa-header">
		<div class="pp-spa-header__brand">
			<div class="pp-appbar__logo" aria-hidden="true">
				<span></span>
				<span></span>
			</div>
			<div class="pp-appbar__title-group">
				<h1 class="pp-spa-header__title">Payment Plans</h1>
				<Badge type="info" size="small" :text="`v${context.pluginVersion}`" />
			</div>
		</div>

		<nav class="pp-spa-nav" aria-label="Payment Plans navigation">
			<button
				v-for="item in navItems"
				:key="item.key"
				type="button"
				class="pp-spa-nav__item"
				:class="{ 'is-active': activeTab === item.key }"
				:aria-current="activeTab === item.key ? 'page' : undefined"
				@click="go(item.path)"
			>
				{{ item.label }}
			</button>
			<button
				type="button"
				class="pp-appbar__cta"
				@click="go('/products')"
			>
				Products ↗
			</button>
		</nav>
	</header>
</template>
