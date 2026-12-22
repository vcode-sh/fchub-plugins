<script setup lang="ts">
import { Badge, SettingRow } from "@fluent-cart/ui";
import { computed } from "@fluent-cart/vue";

import type { ProductPlanConfig } from "@/api/schemas";
import {
	LATE_PURCHASE_POLICY_OPTIONS,
	OVERDUE_DAY_PRESETS,
	REMINDER_DAY_PRESETS,
	RETRY_DAY_PRESETS,
} from "@/app/collection-copy-controls";

export type AdvancedTabKey = "rules" | "emails" | "copy";
export type DayListConfigKey = "reminder_days" | "overdue_days" | "retry_days";
export type CopyFieldKey = "plan_label" | "checkout_disclosure" | "customer_consent_text";

const props = defineProps<{
	open: boolean;
	activeTab: AdvancedTabKey;
	config: ProductPlanConfig;
	fieldErrors: Record<string, string>;
	productCurrency: string;
	fixedBalanceHelp: string;
	fixedBalanceDraft: string;
	paymentLinkTtlDraft: string;
	usesAutomaticCollection: boolean;
	rulesHasError: boolean;
	emailsHasError: boolean;
	copyHasError: boolean;
}>();

const emit = defineEmits<{
	"update:open": [value: boolean];
	"update:activeTab": [value: AdvancedTabKey];
	"set-balance-mode": [value: "remaining" | "fixed"];
	"focus-fixed-balance": [];
	"input-fixed-balance": [event: Event];
	"blur-fixed-balance": [];
	"set-allow-early-payment": [value: boolean];
	"input-payment-link-ttl": [event: Event];
	"commit-payment-link-ttl": [event?: Event];
	"set-late-purchase-policy": [value: string];
	"toggle-day-preset": [key: DayListConfigKey, day: number];
	"clear-day-list": [key: DayListConfigKey];
	"input-day-list": [key: DayListConfigKey, event: Event];
	"input-copy-field": [key: CopyFieldKey, event: Event];
	"use-recommended-copy": [];
}>();

function formatDaySummary(days: number[], suffix: string): string {
	if (days.length === 0) {
		return "Off";
	}
	const sorted = [...days].sort((a, b) => (suffix === "before" ? b - a : a - b));
	return `${sorted.map((day) => `${day}d`).join(", ")} ${suffix}`;
}

const reminderDaysText = computed(() => props.config.reminder_days.join(", "));
const overdueDaysText = computed(() => props.config.overdue_days.join(", "));
const retryDaysText = computed(() => props.config.retry_days.join(", "));

const reminderSummary = computed(() => formatDaySummary(props.config.reminder_days, "before"));
const overdueSummary = computed(() => formatDaySummary(props.config.overdue_days, "after"));
const retrySummary = computed(() => formatDaySummary(props.config.retry_days, "after"));

const emailScheduleCount = computed(
	() =>
		props.config.reminder_days.length +
		props.config.overdue_days.length +
		(props.usesAutomaticCollection ? props.config.retry_days.length : 0),
);

function onToggleDetails(event: Event): void {
	const target = event.target;
	if (target instanceof HTMLDetailsElement) {
		emit("update:open", target.open);
	}
}

function onEarlyPaymentSwitch(value: boolean | string | number): void {
	emit("set-allow-early-payment", Boolean(value));
}
</script>

<template>
	<details class="fct-card pp-advanced" :open="open" @toggle="onToggleDetails">
		<summary class="pp-advanced__summary">
			<div>
				<h4 class="pp-advanced__title">Advanced options</h4>
				<p class="pp-panel__copy">Balance rules, reminder emails, and buyer copy.</p>
			</div>
			<span class="pp-advanced__chevron" aria-hidden="true"></span>
		</summary>

		<div class="pp-advanced__body">
			<div class="pp-advanced-tabs" role="tablist" aria-label="Advanced option sections">
				<button
					type="button"
					role="tab"
					class="pp-advanced-tab"
					:class="{ 'is-active': activeTab === 'rules' }"
					:aria-selected="activeTab === 'rules'"
					@click="emit('update:activeTab', 'rules')"
				>
					<span>Payment rules</span>
					<span v-if="rulesHasError" class="pp-advanced-tab__error-dot" aria-hidden="true"></span>
				</button>
				<button
					type="button"
					role="tab"
					class="pp-advanced-tab"
					:class="{ 'is-active': activeTab === 'emails' }"
					:aria-selected="activeTab === 'emails'"
					@click="emit('update:activeTab', 'emails')"
				>
					<span>{{ usesAutomaticCollection ? "Emails & retries" : "Emails" }}</span>
					<span class="pp-advanced-tab__badge">{{ emailScheduleCount > 0 ? emailScheduleCount : "Off" }}</span>
					<span v-if="emailsHasError" class="pp-advanced-tab__error-dot" aria-hidden="true"></span>
				</button>
				<button
					type="button"
					role="tab"
					class="pp-advanced-tab"
					:class="{ 'is-active': activeTab === 'copy' }"
					:aria-selected="activeTab === 'copy'"
					@click="emit('update:activeTab', 'copy')"
				>
					<span>Labels &amp; copy</span>
					<span v-if="copyHasError" class="pp-advanced-tab__error-dot" aria-hidden="true"></span>
				</button>
			</div>

			<div v-if="activeTab === 'rules'" class="pp-advanced-pane" role="tabpanel">
				<div class="pp-subcard">
					<SettingRow
						label="Balance calculation"
						description="Use the remaining price automatically, or set a fixed balance amount."
						layout="inline"
						group
					>
						<div class="pp-segmented-control" role="group" aria-label="Balance mode">
							<button
								type="button"
								class="pp-segmented-control__button"
								:class="{ 'is-active': config.balance_mode === 'remaining' }"
								:aria-pressed="config.balance_mode === 'remaining'"
								@click="emit('set-balance-mode', 'remaining')"
							>
								Remaining balance
							</button>
							<button
								type="button"
								class="pp-segmented-control__button"
								:class="{ 'is-active': config.balance_mode === 'fixed' }"
								:aria-pressed="config.balance_mode === 'fixed'"
								@click="emit('set-balance-mode', 'fixed')"
							>
								Fixed amount
							</button>
						</div>
					</SettingRow>

					<SettingRow
						v-if="config.balance_mode === 'fixed'"
						label="Fixed balance amount"
						:description="fixedBalanceHelp"
						:error="fieldErrors.fixed_balance_amount"
						layout="inline"
					>
						<template #default="{ id }">
							<div class="pp-money-input pp-money-input--compact" :class="{ 'is-invalid': Boolean(fieldErrors.fixed_balance_amount) }">
								<span class="pp-money-input__currency" aria-hidden="true">{{ productCurrency }}</span>
								<input
									:id="id"
									class="pp-control pp-money-input__field"
									type="text"
									inputmode="decimal"
									placeholder="250.00"
									:value="fixedBalanceDraft"
									:aria-invalid="Boolean(fieldErrors.fixed_balance_amount)"
									@focus="emit('focus-fixed-balance')"
									@input="emit('input-fixed-balance', $event)"
									@blur="emit('blur-fixed-balance')"
								/>
							</div>
						</template>
					</SettingRow>
				</div>

				<div v-if="config.collection_mode !== 'require_auto'" class="pp-subcard">
					<SettingRow
						label="Allow early payment"
						description="Let shoppers settle the balance before the due date."
						layout="inline"
						group
					>
						<el-switch
							:model-value="config.allow_early_payment"
							aria-label="Allow early payment"
							@update:model-value="onEarlyPaymentSwitch"
						/>
					</SettingRow>

					<SettingRow
						label="Payment link expiry"
						description="How long balance links stay valid after becoming payable."
						:error="fieldErrors.payment_link_ttl_days"
						layout="inline"
					>
						<template #default="{ id }">
							<div class="pp-unit-input pp-unit-input--narrow" :class="{ 'is-invalid': Boolean(fieldErrors.payment_link_ttl_days) }">
								<input
									:id="id"
									class="pp-control pp-control--days"
									type="number"
									min="1"
									max="365"
									step="1"
									:value="paymentLinkTtlDraft"
									:aria-invalid="Boolean(fieldErrors.payment_link_ttl_days)"
									@input="emit('input-payment-link-ttl', $event)"
									@change="emit('commit-payment-link-ttl', $event)"
									@blur="emit('commit-payment-link-ttl')"
								/>
								<span class="pp-unit-input__suffix" aria-hidden="true">days</span>
							</div>
						</template>
					</SettingRow>
				</div>

				<div v-if="config.due_rule_type === 'fixed_date'" class="pp-field pp-field--wide">
					<span class="pp-setting-label">If the due date has already passed</span>
					<div class="pp-choice-grid">
						<button
							v-for="option in LATE_PURCHASE_POLICY_OPTIONS"
							:key="option.value"
							type="button"
							class="pp-choice-card pp-choice-card--compact"
							:class="{ 'is-active': config.late_purchase_policy === option.value }"
							:aria-pressed="config.late_purchase_policy === option.value"
							@click="emit('set-late-purchase-policy', option.value)"
						>
							<span class="pp-choice-card__head">
								<span class="pp-choice-card__radio" aria-hidden="true"></span>
								<strong>{{ option.label }}</strong>
							</span>
							<small>{{ option.description }}</small>
						</button>
					</div>
				</div>
			</div>

			<div v-else-if="activeTab === 'emails'" class="pp-advanced-pane" role="tabpanel">
				<div class="pp-schedule-card">
					<div class="pp-schedule-card__head">
						<div>
							<label class="pp-setting-label" for="pp-reminder-days">Before due date</label>
							<small class="pp-setting-help">Friendly reminders before the remaining balance is due.</small>
						</div>
						<div class="pp-schedule-card__meta">
							<Badge :type="config.reminder_days.length > 0 ? 'blue' : 'info'" size="small" :text="reminderSummary" />
							<button
								v-if="config.reminder_days.length > 0"
								type="button"
								class="pp-link-button"
								@click="emit('clear-day-list', 'reminder_days')"
							>
								Turn off
							</button>
						</div>
					</div>
					<div class="pp-schedule-card__controls">
						<div class="pp-chip-row">
							<button
								v-for="day in REMINDER_DAY_PRESETS"
								:key="`reminder-${day}`"
								type="button"
								class="pp-chip-button"
								:class="{ 'is-active': config.reminder_days.includes(day) }"
								:aria-pressed="config.reminder_days.includes(day)"
								@click="emit('toggle-day-preset', 'reminder_days', day)"
							>
								{{ day }}d before
							</button>
						</div>
						<input
							id="pp-reminder-days"
							class="pp-control pp-control--custom-days"
							:class="{ 'is-invalid': Boolean(fieldErrors.reminder_days) }"
							:value="reminderDaysText"
							:aria-invalid="Boolean(fieldErrors.reminder_days)"
							aria-label="Custom reminder days"
							placeholder="Custom: 14, 7, 1"
							@input="emit('input-day-list', 'reminder_days', $event)"
						/>
					</div>
					<small v-if="fieldErrors.reminder_days" class="pp-native-error">{{ fieldErrors.reminder_days }}</small>
				</div>

				<div class="pp-schedule-card">
					<div class="pp-schedule-card__head">
						<div>
							<label class="pp-setting-label" for="pp-overdue-days">Overdue follow-ups</label>
							<small class="pp-setting-help">Sent if the balance is still unpaid after the due date.</small>
						</div>
						<div class="pp-schedule-card__meta">
							<Badge :type="config.overdue_days.length > 0 ? 'blue' : 'info'" size="small" :text="overdueSummary" />
							<button
								v-if="config.overdue_days.length > 0"
								type="button"
								class="pp-link-button"
								@click="emit('clear-day-list', 'overdue_days')"
							>
								Turn off
							</button>
						</div>
					</div>
					<div class="pp-schedule-card__controls">
						<div class="pp-chip-row">
							<button
								v-for="day in OVERDUE_DAY_PRESETS"
								:key="`overdue-${day}`"
								type="button"
								class="pp-chip-button"
								:class="{ 'is-active': config.overdue_days.includes(day) }"
								:aria-pressed="config.overdue_days.includes(day)"
								@click="emit('toggle-day-preset', 'overdue_days', day)"
							>
								+{{ day }}d
							</button>
						</div>
						<input
							id="pp-overdue-days"
							class="pp-control pp-control--custom-days"
							:class="{ 'is-invalid': Boolean(fieldErrors.overdue_days) }"
							:value="overdueDaysText"
							:aria-invalid="Boolean(fieldErrors.overdue_days)"
							aria-label="Custom overdue days"
							placeholder="Custom: 1, 3, 7"
							@input="emit('input-day-list', 'overdue_days', $event)"
						/>
					</div>
					<small v-if="fieldErrors.overdue_days" class="pp-native-error">{{ fieldErrors.overdue_days }}</small>
				</div>

				<div v-if="usesAutomaticCollection" class="pp-schedule-card">
					<div class="pp-schedule-card__head">
						<div>
							<label class="pp-setting-label" for="pp-retry-days">Failed auto-charge retries</label>
							<small class="pp-setting-help">Days to wait before retrying a failed automatic payment.</small>
						</div>
						<div class="pp-schedule-card__meta">
							<Badge :type="config.retry_days.length > 0 ? 'blue' : 'info'" size="small" :text="retrySummary" />
							<button
								v-if="config.retry_days.length > 0"
								type="button"
								class="pp-link-button"
								@click="emit('clear-day-list', 'retry_days')"
							>
								Turn off
							</button>
						</div>
					</div>
					<div class="pp-schedule-card__controls">
						<div class="pp-chip-row">
							<button
								v-for="day in RETRY_DAY_PRESETS"
								:key="`retry-${day}`"
								type="button"
								class="pp-chip-button"
								:class="{ 'is-active': config.retry_days.includes(day) }"
								:aria-pressed="config.retry_days.includes(day)"
								@click="emit('toggle-day-preset', 'retry_days', day)"
							>
								After {{ day }}d
							</button>
						</div>
						<input
							id="pp-retry-days"
							class="pp-control pp-control--custom-days"
							:class="{ 'is-invalid': Boolean(fieldErrors.retry_days) }"
							:value="retryDaysText"
							:aria-invalid="Boolean(fieldErrors.retry_days)"
							aria-label="Custom retry days"
							placeholder="Custom: 1, 3, 7"
							@input="emit('input-day-list', 'retry_days', $event)"
						/>
					</div>
					<small v-if="fieldErrors.retry_days" class="pp-native-error">{{ fieldErrors.retry_days }}</small>
				</div>
			</div>

			<div v-else class="pp-advanced-pane" role="tabpanel">
				<div class="pp-subcard">
					<div class="pp-field">
						<label class="pp-setting-label" for="pp-plan-label">Plan label</label>
						<small class="pp-setting-help">Shown on the storefront selector, checkout, and admin summary.</small>
						<input
							id="pp-plan-label"
							class="pp-control"
							:class="{ 'is-invalid': Boolean(fieldErrors.plan_label) }"
							placeholder="Payment plan"
							:value="config.plan_label"
							:aria-invalid="Boolean(fieldErrors.plan_label)"
							@input="emit('input-copy-field', 'plan_label', $event)"
						/>
						<small v-if="fieldErrors.plan_label" class="pp-native-error">{{ fieldErrors.plan_label }}</small>
					</div>

					<div class="pp-field pp-field--divider">
						<div class="pp-field__head">
							<div>
								<label class="pp-setting-label" for="pp-checkout-disclosure">Checkout disclosure</label>
								<small class="pp-setting-help">Displayed beneath the payment selector and at checkout.</small>
							</div>
							<el-button size="small" @click="emit('use-recommended-copy')">
								Use recommended copy
							</el-button>
						</div>
						<textarea
							id="pp-checkout-disclosure"
							class="pp-control pp-control--textarea"
							:class="{ 'is-invalid': Boolean(fieldErrors.checkout_disclosure) }"
							:value="config.checkout_disclosure"
							:aria-invalid="Boolean(fieldErrors.checkout_disclosure)"
							@input="emit('input-copy-field', 'checkout_disclosure', $event)"
						></textarea>
						<small v-if="fieldErrors.checkout_disclosure" class="pp-native-error">{{ fieldErrors.checkout_disclosure }}</small>
					</div>

					<div v-if="usesAutomaticCollection" class="pp-field pp-field--divider">
						<label class="pp-setting-label" for="pp-customer-consent">Automatic billing consent</label>
						<small class="pp-setting-help">Required checkbox shown at checkout when automatic billing is available.</small>
						<textarea
							id="pp-customer-consent"
							class="pp-control pp-control--textarea"
							:class="{ 'is-invalid': Boolean(fieldErrors.customer_consent_text) }"
							:value="config.customer_consent_text"
							:aria-invalid="Boolean(fieldErrors.customer_consent_text)"
							@input="emit('input-copy-field', 'customer_consent_text', $event)"
						></textarea>
						<small v-if="fieldErrors.customer_consent_text" class="pp-native-error">{{ fieldErrors.customer_consent_text }}</small>
					</div>
				</div>
			</div>
		</div>
	</details>
</template>
