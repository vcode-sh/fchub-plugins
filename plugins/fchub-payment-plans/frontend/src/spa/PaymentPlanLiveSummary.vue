<script setup lang="ts">
import { Alert, Badge, KeyValue, KeyValueList, Section } from "@fluent-cart/ui";

import type { ProductPlanVariation } from "@/api/schemas";
import { formatMoney } from "@/app/intl";
import type { PlanPreview } from "@/app/plan-preview";

const props = defineProps<{
	enabled: boolean;
	variations: ProductPlanVariation[];
	selectedVariationId: number;
	productCurrency: string;
	locale: string;
	preview: PlanPreview;
	productPriceLabel: string;
	shopTimezone: string;
	error: string;
	success: string;
	saving: boolean;
	loading: boolean;
}>();

const emit = defineEmits<{
	"select-variation": [event: Event];
	save: [];
}>();

function formatVariationOption(variation: ProductPlanVariation): string {
	const title = variation.title.trim() || `Variation #${variation.id}`;
	const price = formatMoney(variation.price, props.productCurrency, props.locale);
	const suffix =
		variation.payment_type.toLowerCase() === "subscription"
			? " [Subscription — skipped]"
			: "";
	return `${title} — ${price}${suffix}`;
}
</script>

<template>
	<Section
		title="Live summary"
		:description="enabled ? 'What shoppers see for this product.' : 'Hidden on storefront until enabled.'"
		divided
		class="pp-sidebar-card"
	>
		<template #actions>
			<Badge
				:type="enabled ? 'success' : 'info'"
				size="small"
				:text="enabled ? 'Enabled' : 'Disabled'"
			/>
		</template>

		<div v-if="variations.length > 1" class="pp-variation-preview">
			<label class="pp-variation-preview__label" for="pp-preview-variation">Preview variation</label>
			<select
				id="pp-preview-variation"
				class="pp-control pp-control--compact"
				aria-label="Preview variation"
				:value="selectedVariationId"
				@change="emit('select-variation', $event)"
			>
				<option :value="0">All variations (price range)</option>
				<option
					v-for="variation in variations"
					:key="variation.id"
					:value="variation.id"
				>
					{{ formatVariationOption(variation) }}
				</option>
			</select>
		</div>

		<div class="pp-preview-card" :class="{ 'is-draft': !enabled }">
			<div class="pp-preview-card__headline">
				<span>Checkout preview</span>
				<strong>{{ preview.headline }}</strong>
			</div>
			<div class="pp-preview-rows">
				<div v-for="row in preview.rows" :key="row.label" class="pp-preview-row">
					<span>{{ row.label }}</span>
					<strong>{{ row.value }}</strong>
				</div>
			</div>
		</div>

		<Alert v-if="preview.warning" type="error" :content="preview.warning" class="pp-alert-spaced" role="alert" />
		<Alert v-if="preview.note" type="warning" :content="preview.note" class="pp-alert-spaced" />

		<KeyValueList class="pp-sidebar-meta">
			<KeyValue v-if="productPriceLabel" label="Product price" :value="productPriceLabel" />
			<KeyValue label="Shop timezone" :value="shopTimezone" />
		</KeyValueList>

		<Alert v-if="error" type="error" :content="error" class="pp-alert-spaced" role="alert" />
		<Alert v-else-if="success" type="success" :content="success" class="pp-alert-spaced" role="status" />

		<template #footer>
			<el-button
				type="primary"
				class="pp-sidebar-card__action"
				:disabled="saving || loading"
				:loading="saving"
				@click="emit('save')"
			>
				{{ saving ? "Saving…" : "Save payment plan" }}
			</el-button>
		</template>
	</Section>
</template>
