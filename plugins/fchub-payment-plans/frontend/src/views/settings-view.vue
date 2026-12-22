<script setup lang="ts">
import { computed, onMounted, reactive } from "vue";

import { ApiError, apiClient } from "@/api/client";
import { getAppContext } from "@/app/context";

const context = getAppContext();

interface PluginSettings {
	allow_full_payment_upfront: boolean;
}

const state = reactive({
	loading: true,
	saving: false,
	error: "",
	success: "",
	savedValue: true,
	settings: {
		allow_full_payment_upfront: true,
	} as PluginSettings,
});

const isDirty = computed(
	() => !state.loading && state.settings.allow_full_payment_upfront !== state.savedValue,
);

onMounted(async () => {
	await loadSettings();
});

async function loadSettings() {
	state.loading = true;
	state.error = "";

	try {
		const loaded = await apiClient.get<PluginSettings>("settings");
		state.settings = {
			allow_full_payment_upfront: Boolean(loaded.allow_full_payment_upfront),
		};
		state.savedValue = state.settings.allow_full_payment_upfront;
	} catch (error) {
		state.error = error instanceof ApiError ? error.message : "Could not load settings.";
	} finally {
		state.loading = false;
	}
}

function handleToggleChange() {
	state.success = "";
	state.error = "";
}

async function saveSettings() {
	if (!isDirty.value) {
		return;
	}

	state.saving = true;
	state.error = "";
	state.success = "";

	try {
		const saved = await apiClient.put<PluginSettings>("settings", {
			settings: state.settings,
		});
		state.settings = {
			allow_full_payment_upfront: Boolean(saved.allow_full_payment_upfront),
		};
		state.savedValue = state.settings.allow_full_payment_upfront;
		state.success = "Settings saved.";
	} catch (error) {
		state.error = error instanceof ApiError ? error.message : "Could not save settings.";
	} finally {
		state.saving = false;
	}
}
</script>

<template>
	<div class="pp-page pp-page--narrow">
		<section class="pp-card">
			<div class="pp-card__header">
				<div>
					<h3>Storefront &amp; checkout</h3>
					<p class="pp-panel__copy">Default storefront behaviour for payment-plan products.</p>
				</div>
			</div>

			<el-alert v-if="state.error" type="error" :title="state.error" show-icon class="pp-alert" />
			<el-alert v-else-if="state.success" type="success" :title="state.success" show-icon class="pp-alert" />

			<div v-if="state.loading" class="pp-loading-block">Loading settings…</div>

			<div v-else class="pp-settings-list">
				<div class="pp-setting-row">
					<div class="pp-setting-info">
						<span class="pp-setting-label">Allow customers to pay in full</span>
						<small class="pp-setting-help">
							Enabled by default. Shows a choice between paying the deposit or paying the full price upfront on product pages.
						</small>
					</div>
					<div class="pp-setting-control pp-setting-control--tight">
						<el-switch
							v-model="state.settings.allow_full_payment_upfront"
							@change="handleToggleChange"
						/>
					</div>
				</div>

				<div class="pp-settings-footer">
					<span class="pp-settings-meta">
						Shop timezone: {{ context.siteTimezone }}
					</span>
					<el-button
						type="primary"
						:disabled="!isDirty || state.saving"
						:loading="state.saving"
						@click="saveSettings"
					>
						{{ state.saving ? "Saving…" : "Save settings" }}
					</el-button>
				</div>
			</div>
		</section>
	</div>
</template>
