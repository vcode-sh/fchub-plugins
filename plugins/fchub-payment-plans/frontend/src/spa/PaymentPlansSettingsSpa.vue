<script setup lang="ts">
import { Alert, Section, SettingRow } from "@fluent-cart/ui";
import { computed, onBeforeUnmount, onMounted, ref } from "@fluent-cart/vue";

import { ApiError, apiClient } from "@/api/client";
import { getAppContext } from "@/app/context";
import PaymentPlansSpaNav from "@/spa/PaymentPlansSpaNav.vue";
import { notifyError, notifySuccess } from "@/spa/spa-runtime";

interface PluginSettings {
	allow_full_payment_upfront: boolean;
}

const context = getAppContext();
const loading = ref(true);
const saving = ref(false);
const error = ref("");
const success = ref("");
const savedValue = ref(true);
const allowFullPaymentUpfront = ref(true);

const isDirty = computed(() => !loading.value && allowFullPaymentUpfront.value !== savedValue.value);

async function loadSettings(): Promise<void> {
	loading.value = true;
	error.value = "";

	try {
		const loaded = await apiClient.get<PluginSettings>("settings");
		const next = Boolean(loaded.allow_full_payment_upfront);
		allowFullPaymentUpfront.value = next;
		savedValue.value = next;
	} catch (err: unknown) {
		error.value = err instanceof ApiError ? err.message : "Could not load settings.";
	} finally {
		loading.value = false;
	}
}

function handleToggleChange(value: boolean | string | number): void {
	allowFullPaymentUpfront.value = Boolean(value);
	success.value = "";
	error.value = "";
}

async function saveSettings(): Promise<void> {
	if (!isDirty.value || saving.value) {
		return;
	}

	saving.value = true;
	error.value = "";
	success.value = "";

	try {
		const saved = await apiClient.put<PluginSettings>("settings", {
			settings: {
				allow_full_payment_upfront: allowFullPaymentUpfront.value,
			},
		});
		const next = Boolean(saved.allow_full_payment_upfront);
		allowFullPaymentUpfront.value = next;
		savedValue.value = next;
		success.value = "Settings saved.";
		notifySuccess("Settings saved.");
	} catch (err: unknown) {
		const message = err instanceof ApiError ? err.message : "Could not save settings.";
		error.value = message;
		notifyError(message);
	} finally {
		saving.value = false;
	}
}

function handleKeyDown(event: KeyboardEvent): void {
	if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === "s") {
		event.preventDefault();
		void saveSettings();
	}
}

onMounted(() => {
	window.addEventListener("keydown", handleKeyDown);
	void loadSettings();
});

onBeforeUnmount(() => {
	window.removeEventListener("keydown", handleKeyDown);
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-spa-root fct-layout-width">
		<PaymentPlansSpaNav active-tab="settings" />
		<div class="pp-page pp-page--narrow">
			<Alert v-if="error" type="error" :content="error" />
			<Alert v-else-if="success" type="success" :content="success" />

			<Section
				title="Storefront & checkout"
				description="Default storefront behaviour for payment-plan products."
				divided
			>
				<div v-if="loading" class="pp-loading-block">Loading settings…</div>

				<SettingRow
					v-else
					label="Allow customers to pay in full"
					description="Enabled by default. Shows a choice between paying the deposit or paying the full price upfront on product pages."
					layout="inline"
					group
				>
					<el-switch
						:model-value="allowFullPaymentUpfront"
						@update:model-value="handleToggleChange"
					/>
				</SettingRow>

				<template v-if="!loading" #footer>
					<div class="pp-settings-footer pp-settings-footer--flush">
						<span class="pp-settings-meta">
							Shop timezone: {{ context.siteTimezone }}
						</span>
						<el-button
							type="primary"
							:disabled="!isDirty || saving"
							:loading="saving"
							@click="saveSettings"
						>
							{{ saving ? "Saving…" : "Save settings" }}
						</el-button>
					</div>
				</template>
			</Section>
		</div>
	</div>
</template>
