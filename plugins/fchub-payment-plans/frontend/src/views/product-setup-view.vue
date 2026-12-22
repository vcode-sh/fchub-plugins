<script setup lang="ts">
import { computed } from "vue";
import { useRoute } from "vue-router";

import {
	fluentCartProductPaymentPlanUrl,
	fluentCartProductsUrl,
} from "@/app/fluentcart-links";

const route = useRoute();
const productId = computed(() => {
	const raw = Array.isArray(route.params.productId)
		? route.params.productId[0]
		: route.params.productId;
	const parsed = Number(raw ?? 0);
	return Number.isInteger(parsed) && parsed > 0 ? parsed : 0;
});
const productPlanUrl = computed(() =>
	productId.value ? fluentCartProductPaymentPlanUrl(productId.value) : fluentCartProductsUrl(),
);
</script>

<template>
	<div class="pp-page pp-page--narrow">
		<section class="pp-card">
			<div class="pp-card__header">
				<div>
					<h3>Configure on the product page</h3>
					<p class="pp-panel__copy">
						Payment plan settings live inside each FluentCart product under the Payment Plan tab.
					</p>
				</div>
				<a class="pp-native-button pp-native-button--primary" :href="productPlanUrl">
					{{ productId ? `Open product #${productId}` : "Open products" }}
				</a>
			</div>
		</section>
	</div>
</template>
