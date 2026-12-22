<script setup lang="ts">
import {
	Calendar,
	Connection,
	DataAnalysis,
	Setting,
} from "@element-plus/icons-vue";
import { ElConfigProvider } from "element-plus";
import { inject, type Component } from "vue";
import { RouterLink, RouterView, useRoute } from "vue-router";

import { getAppContext } from "@/app/context";
import { fluentCartProductsUrl } from "@/app/fluentcart-links";

const route = useRoute();
const context = getAppContext();
const productsUrl = fluentCartProductsUrl();
const elementLocale = inject("ppElementLocale", undefined);

interface NavigationItem {
	label: string;
	route: string;
	icon?: Component;
}

const navigation: NavigationItem[] = [
	{ label: "Dashboard", route: "/", icon: DataAnalysis },
	{ label: "Schedules", route: "/schedules", icon: Calendar },
	{ label: "Gateways", route: "/diagnostics", icon: Connection },
	{ label: "Settings", route: "/settings", icon: Setting },
];

function isActive(navRoute: string): boolean {
	if (navRoute === "/") {
		return route.path === "/";
	}

	return route.path === navRoute || route.path.startsWith(`${navRoute}/`);
}
</script>

<template>
	<div class="pp-app-root">
		<ElConfigProvider :locale="elementLocale">
			<div class="pp-shell">
				<header class="pp-appbar">
					<RouterLink to="/" class="pp-appbar__brand">
						<div class="pp-appbar__logo" aria-hidden="true">
							<span></span>
							<span></span>
						</div>
						<div class="pp-appbar__title-group">
							<h1>Payment Plans</h1>
							<span class="pp-version-pill">v{{ context.pluginVersion }}</span>
						</div>
					</RouterLink>

					<nav class="pp-appbar__nav" aria-label="Payment Plans navigation">
						<RouterLink
							v-for="item in navigation"
							:key="item.route"
							:to="item.route"
							class="pp-appbar__link"
							:class="{ 'is-active': isActive(item.route) }"
						>
							<component :is="item.icon" v-if="item.icon" class="pp-appbar__icon" />
							<span>{{ item.label }}</span>
						</RouterLink>
						<a :href="productsUrl" class="pp-appbar__cta">
							Products ↗
						</a>
					</nav>
				</header>

				<main class="pp-content">
					<div class="pp-content__inner">
						<RouterView />
					</div>
				</main>
			</div>
		</ElConfigProvider>
	</div>
</template>
