<script lang="ts">
export default {
	name: "FchubFluentCartProductPlanRoute",
	async beforeRouteLeave(this: { confirmRouteLeave?: () => Promise<boolean> }) {
		if (typeof this.confirmRouteLeave === "function") {
			return this.confirmRouteLeave();
		}
		return true;
	},
};
</script>

<script setup lang="ts">
import { Alert, Badge, Section, SettingRow } from "@fluent-cart/ui";
import { computed, onBeforeUnmount, onMounted, ref, watch } from "@fluent-cart/vue";

import { fetchProductPlan, updateProductPlan } from "@/api/products";
import {
	createDefaultConfig,
	createEmptyProductSummary,
	normaliseProductPlanConfig,
	normaliseProductSummary,
	type ProductPlanConfig,
	type ProductPlanPayload,
	type ProductPlanProduct,
} from "@/api/schemas";
import {
	COLLECTION_MODE_OPTIONS,
	isAutomaticCollectionMode,
	normaliseDayList,
	toggleDay,
	withRecommendedCopy,
} from "@/app/collection-copy-controls";
import { getAppContext } from "@/app/context";
import {
	DEFAULT_DEPOSIT_PERCENT,
	MAX_DEPOSIT_PERCENT,
	MIN_DEPOSIT_PERCENT,
	normaliseDepositPercent,
} from "@/app/deposit-percent-controls";
import {
	DEFAULT_DAYS_AFTER_PURCHASE,
	defaultDueRuleValue,
	DUE_RULE_OPTIONS,
	fixedDueDateFromInput,
	fixedDueDateValue,
	MAX_DAYS_AFTER_PURCHASE,
	MIN_DAYS_AFTER_PURCHASE,
	normaliseDaysAfterPurchase,
	type SimpleDueRuleType,
} from "@/app/due-rule-controls";
import { majorInputToMinorUnits, minorUnitsToMajorInput, normaliseMoneyInput } from "@/app/money-controls";
import { buildPlanPreview } from "@/app/plan-preview";
import PaymentPlanAdvancedPanel, {
	type AdvancedTabKey,
	type CopyFieldKey,
	type DayListConfigKey,
} from "@/spa/PaymentPlanAdvancedPanel.vue";
import PaymentPlanLiveSummary from "@/spa/PaymentPlanLiveSummary.vue";
import { createProductHeaderSync } from "@/spa/product-header-sync";
import { confirmAction, notifySuccess } from "@/spa/spa-runtime";

type MoneyConfigKey = "deposit_amount" | "fixed_balance_amount";

const ADVANCED_TAB_FIELDS: Record<AdvancedTabKey, Set<string>> = {
	rules: new Set([
		"balance_mode",
		"fixed_balance_amount",
		"late_purchase_policy",
		"allow_early_payment",
		"payment_link_ttl_days",
	]),
	emails: new Set(["reminder_days", "overdue_days", "retry_days"]),
	copy: new Set(["plan_label", "checkout_disclosure", "customer_consent_text"]),
};

const ADVANCED_FIELD_KEYS = new Set([
	...ADVANCED_TAB_FIELDS.rules,
	...ADVANCED_TAB_FIELDS.emails,
	...ADVANCED_TAB_FIELDS.copy,
]);

const props = withDefaults(
	defineProps<{
		productId?: number | string;
		product_id?: number | string;
	}>(),
	{
		productId: 0,
		product_id: 0,
	},
);

const context = getAppContext();
const shopTimezone = context.siteTimezone || "UTC";
const locale = context.locale.replace("_", "-");
const headerSync = createProductHeaderSync();

function productIdFromHash(): string {
	return window.location.hash.match(/\/products\/(\d+)(?:\/|$)/)?.[1] ?? "";
}

function numericProductId(value: number | string | undefined): number {
	const parsed = Number(value ?? 0);
	return Number.isInteger(parsed) && parsed > 0 ? parsed : 0;
}

function inputValue(event: Event): string {
	const target = event.target;
	return target instanceof HTMLInputElement ||
		target instanceof HTMLSelectElement ||
		target instanceof HTMLTextAreaElement
		? target.value
		: "";
}

function normaliseError(err: unknown): string {
	return err instanceof Error ? err.message : "The request failed.";
}

function extractFieldErrors(err: unknown): Record<string, string> {
	if (err instanceof Error && "fieldErrors" in err && typeof err.fieldErrors === "object" && err.fieldErrors !== null) {
		return err.fieldErrors as Record<string, string>;
	}
	return {};
}

const initialProductId =
	numericProductId(props.productId) ||
	numericProductId(props.product_id) ||
	numericProductId(productIdFromHash());

const initialConfig = createDefaultConfig(shopTimezone);

const loadedProductId = ref(0);
const product = ref<ProductPlanProduct>(createEmptyProductSummary(initialProductId));
const config = ref<ProductPlanConfig>(initialConfig);
const savedSnapshot = ref("");
const loading = ref(false);
const saving = ref(false);
const error = ref("");
const success = ref("");
const loadFailed = ref(false);
const advancedOpen = ref(false);
const advancedTab = ref<AdvancedTabKey>("rules");
const selectedVariationId = ref(0);
const fieldErrors = ref<Record<string, string>>({});
const depositAmountDraft = ref("0.00");
const fixedBalanceDraft = ref("0.00");
const depositPercentDraft = ref(String(DEFAULT_DEPOSIT_PERCENT));
const daysAfterPurchaseDraft = ref(String(DEFAULT_DAYS_AFTER_PURCHASE));
const paymentLinkTtlDraft = ref(String(initialConfig.payment_link_ttl_days));

const productCurrency = computed(() => product.value.currency || "EUR");
const productPriceMinor = computed<number | null>(() => {
	const price = product.value.max_price ?? product.value.price ?? product.value.min_price;
	return typeof price === "number" && price > 0 ? price : null;
});
const productPriceLabel = computed(() => product.value.price_label || "");
const usesAutomaticCollection = computed(() => isAutomaticCollectionMode(config.value.collection_mode));
const fixedDueDatePicker = computed(() => fixedDueDateValue(config.value.due_rule_value));
const daysAfterPurchase = computed(() => normaliseDaysAfterPurchase(config.value.due_rule_value));
const depositPercent = computed(() => normaliseDepositPercent(config.value.deposit_percent));

const preview = computed(() =>
	buildPlanPreview(
		config.value,
		locale,
		product.value,
		selectedVariationId.value > 0 ? selectedVariationId.value : undefined,
	),
);

function configForSave(): ProductPlanConfig {
	return normaliseProductPlanConfig(config.value, shopTimezone);
}

const isDirty = computed(
	() => savedSnapshot.value !== "" && JSON.stringify(configForSave()) !== savedSnapshot.value,
);

const depositHelp = computed(() =>
	config.value.deposit_type === "fixed"
		? moneyFieldHelp("deposit_amount")
		: "100% is full payment, so a payment plan deposit stops at 99%.",
);

const dueHelp = computed(() =>
	config.value.due_rule_type === "fixed_date"
		? "Time is taken from the first deposit payment."
		: "Calculated from the deposit payment date.",
);

const depositFieldError = computed(
	() => fieldErrors.value.deposit_amount || fieldErrors.value.deposit_percent || "",
);

const rulesHasError = computed(() => advancedTabHasError("rules"));
const emailsHasError = computed(() => advancedTabHasError("emails"));
const copyHasError = computed(() => advancedTabHasError("copy"));

function advancedTabHasError(tab: AdvancedTabKey): boolean {
	return Object.keys(fieldErrors.value).some((key) => ADVANCED_TAB_FIELDS[tab].has(key));
}

function moneyFieldHelp(key: MoneyConfigKey): string {
	if (key === "deposit_amount" && productPriceLabel.value !== "") {
		return `Max: ${productPriceLabel.value}.`;
	}
	if (key === "fixed_balance_amount" && productPriceLabel.value !== "") {
		return `Checked against product price (${productPriceLabel.value}).`;
	}
	return "Enter the amount in shop currency.";
}

function setField<K extends keyof ProductPlanConfig>(key: K, value: ProductPlanConfig[K]): void {
	config.value = {
		...config.value,
		[key]: value,
	};
	if (String(key) in fieldErrors.value) {
		const nextErrors = { ...fieldErrors.value };
		delete nextErrors[String(key)];
		fieldErrors.value = nextErrors;
	}
	success.value = "";
	error.value = "";
}

function refreshMoneyDrafts(): void {
	depositAmountDraft.value = minorUnitsToMajorInput(config.value.deposit_amount);
	fixedBalanceDraft.value = minorUnitsToMajorInput(config.value.fixed_balance_amount);
}

function applyPayload(payload: ProductPlanPayload): void {
	loadedProductId.value = payload.product_id;
	product.value = normaliseProductSummary(payload.product, payload.product_id);
	config.value = normaliseProductPlanConfig(payload.config, shopTimezone);
	selectedVariationId.value = 0;
	loadFailed.value = false;
	refreshMoneyDrafts();
	depositPercentDraft.value = String(normaliseDepositPercent(config.value.deposit_percent));
	daysAfterPurchaseDraft.value = String(normaliseDaysAfterPurchase(config.value.due_rule_value));
	paymentLinkTtlDraft.value = String(config.value.payment_link_ttl_days);
	savedSnapshot.value = JSON.stringify(configForSave());
}

function selectedProductId(): number {
	return (
		numericProductId(props.productId) ||
		numericProductId(props.product_id) ||
		numericProductId(productIdFromHash()) ||
		context.defaultProductId
	);
}

async function loadProduct(productId: number): Promise<void> {
	loading.value = true;
	error.value = "";
	success.value = "";
	fieldErrors.value = {};
	loadedProductId.value = productId;
	loadFailed.value = false;

	try {
		const payload = await fetchProductPlan(productId);
		applyPayload(payload);
	} catch (err: unknown) {
		error.value = normaliseError(err);
		loadFailed.value = true;
	} finally {
		loading.value = false;
	}
}

async function loadCurrentProduct(): Promise<void> {
	const productId = selectedProductId();
	if (productId > 0 && productId !== loadedProductId.value) {
		await loadProduct(productId);
	}
}

async function save(): Promise<boolean> {
	const productId = loadedProductId.value || selectedProductId();
	if (productId <= 0) {
		error.value = "A FluentCart product ID is required.";
		return false;
	}
	if (loadFailed.value) {
		error.value = "Load the product plan before saving.";
		return false;
	}

	saving.value = true;
	error.value = "";
	success.value = "";
	fieldErrors.value = {};

	try {
		const payload = await updateProductPlan(productId, configForSave());
		applyPayload(payload);
		success.value = "Payment plan settings saved.";
		notifySuccess(success.value);
		return true;
	} catch (err: unknown) {
		const nextErrors = extractFieldErrors(err);
		fieldErrors.value = nextErrors;
		const errorKeys = Object.keys(nextErrors);
		if (errorKeys.some((key) => ADVANCED_FIELD_KEYS.has(key))) {
			advancedOpen.value = true;
			const matchingTab = (["rules", "emails", "copy"] as AdvancedTabKey[]).find((tab) =>
				errorKeys.some((key) => ADVANCED_TAB_FIELDS[tab].has(key)),
			);
			if (matchingTab) {
				advancedTab.value = matchingTab;
			}
		}
		error.value = normaliseError(err);
		return false;
	} finally {
		saving.value = false;
	}
}

function onEnabledChange(value: boolean | string | number): void {
	setField("enabled", Boolean(value));
}

function setDepositType(value: "fixed" | "percent"): void {
	setField("deposit_type", value);
	if (value === "percent") {
		if (config.value.deposit_percent <= 0) {
			setField("deposit_percent", DEFAULT_DEPOSIT_PERCENT);
		}
		depositPercentDraft.value = String(normaliseDepositPercent(config.value.deposit_percent));
	}
}

function setDepositPercent(event: Event): void {
	const raw = inputValue(event);
	depositPercentDraft.value = raw;
	if (raw.trim() === "") {
		return;
	}
	const parsed = Number(raw);
	if (Number.isFinite(parsed)) {
		setField("deposit_percent", normaliseDepositPercent(parsed));
	}
}

function commitDepositPercent(event?: Event): void {
	const raw = event ? inputValue(event) : depositPercentDraft.value;
	const clamped =
		raw.trim() === ""
			? normaliseDepositPercent(config.value.deposit_percent)
			: normaliseDepositPercent(raw);
	setField("deposit_percent", clamped);
	depositPercentDraft.value = String(clamped);
}

function setDueRuleType(rule: SimpleDueRuleType): void {
	const nextValue = defaultDueRuleValue(rule, config.value.due_rule_value);
	setField("due_rule_type", rule);
	setField("due_rule_value", nextValue);
	if (rule === "days_after_purchase") {
		daysAfterPurchaseDraft.value = nextValue;
	}
}

function onFixedDueDateChange(value: string | null): void {
	setField("due_rule_value", fixedDueDateFromInput(value ?? ""));
}

function setDaysAfterPurchase(event: Event): void {
	const raw = inputValue(event);
	daysAfterPurchaseDraft.value = raw;
	if (raw.trim() === "") {
		return;
	}
	const parsed = Number(raw);
	if (Number.isFinite(parsed)) {
		setField("due_rule_value", String(normaliseDaysAfterPurchase(parsed)));
	}
}

function commitDaysAfterPurchase(event?: Event): void {
	const raw = event ? inputValue(event) : daysAfterPurchaseDraft.value;
	const clamped =
		raw.trim() === ""
			? normaliseDaysAfterPurchase(config.value.due_rule_value)
			: normaliseDaysAfterPurchase(raw);
	setField("due_rule_value", String(clamped));
	daysAfterPurchaseDraft.value = String(clamped);
}

function setMoneyField(key: MoneyConfigKey, event: Event): void {
	const value = normaliseMoneyInput(inputValue(event), { maxMinorUnits: productPriceMinor.value });
	if (key === "deposit_amount") {
		depositAmountDraft.value = value;
	} else {
		fixedBalanceDraft.value = value;
	}
	if (event.target instanceof HTMLInputElement && event.target.value !== value) {
		event.target.value = value;
	}
	setField(key, majorInputToMinorUnits(value, { maxMinorUnits: productPriceMinor.value }));
}

function focusMoneyField(key: MoneyConfigKey): void {
	if (key === "deposit_amount") {
		depositAmountDraft.value = depositAmountDraft.value || minorUnitsToMajorInput(config.value.deposit_amount);
		return;
	}
	fixedBalanceDraft.value = fixedBalanceDraft.value || minorUnitsToMajorInput(config.value.fixed_balance_amount);
}

function blurMoneyField(key: MoneyConfigKey): void {
	if (key === "deposit_amount") {
		depositAmountDraft.value = minorUnitsToMajorInput(config.value.deposit_amount);
		return;
	}
	fixedBalanceDraft.value = minorUnitsToMajorInput(config.value.fixed_balance_amount);
}

function setCollectionMode(value: string): void {
	setField("collection_mode", value);
	if (isAutomaticCollectionMode(value) && config.value.customer_consent_text.trim() === "") {
		setField("customer_consent_text", withRecommendedCopy(config.value).customer_consent_text);
	}
}

function setBalanceMode(value: "remaining" | "fixed"): void {
	setField("balance_mode", value);
}

function setAllowEarlyPayment(value: boolean): void {
	setField("allow_early_payment", value);
}

function setLatePurchasePolicy(value: string): void {
	setField("late_purchase_policy", value);
}

function setPaymentLinkTtlDays(event: Event): void {
	const raw = inputValue(event);
	paymentLinkTtlDraft.value = raw;
	if (raw.trim() === "") {
		return;
	}
	const parsed = Number(raw);
	if (Number.isFinite(parsed)) {
		setField("payment_link_ttl_days", Math.max(1, Math.min(365, Math.trunc(parsed))));
	}
}

function commitPaymentLinkTtlDays(event?: Event): void {
	const raw = event ? inputValue(event) : paymentLinkTtlDraft.value;
	const parsed = raw.trim() === "" ? config.value.payment_link_ttl_days : Number(raw);
	const days = Number.isFinite(parsed) ? Math.max(1, Math.min(365, Math.trunc(parsed))) : 30;
	setField("payment_link_ttl_days", days);
	paymentLinkTtlDraft.value = String(days);
}

function toggleDayPreset(key: DayListConfigKey, day: number): void {
	setField(key, toggleDay(config.value[key], day));
}

function clearDayList(key: DayListConfigKey): void {
	setField(key, []);
}

function setDayListField(key: DayListConfigKey, event: Event): void {
	setField(key, normaliseDayList(inputValue(event)));
}

function setCopyField(key: CopyFieldKey, event: Event): void {
	setField(key, inputValue(event));
}

function useRecommendedCopy(): void {
	const next = withRecommendedCopy(config.value);
	setField("customer_consent_text", next.customer_consent_text);
	setField("checkout_disclosure", next.checkout_disclosure);
}

function setSelectedVariation(event: Event): void {
	const parsed = Number(inputValue(event));
	selectedVariationId.value = Number.isInteger(parsed) && parsed > 0 ? parsed : 0;
}

async function confirmRouteLeave(): Promise<boolean> {
	if (!isDirty.value) {
		return true;
	}
	return confirmAction(
		"You have unsaved payment plan changes. Leave this tab and discard them?",
		"Unsaved changes",
		"Leave without saving",
		"warning",
	);
}

async function handleHashChange(): Promise<void> {
	headerSync.sync();
	await loadCurrentProduct();
	headerSync.sync();
}

function handleKeyDown(event: KeyboardEvent): void {
	if ((event.metaKey || event.ctrlKey) && !event.shiftKey && event.key.toLowerCase() === "s") {
		event.preventDefault();
		if (!saving.value && !loading.value) {
			void save();
		}
	}
}

function handleBeforeUnload(event: BeforeUnloadEvent): void {
	if (isDirty.value) {
		event.preventDefault();
		event.returnValue = "";
	}
}

watch(
	() => [props.productId, props.product_id],
	() => {
		void loadCurrentProduct();
	},
);

onMounted(() => {
	headerSync.sync();
	headerSync.observe();
	window.addEventListener("hashchange", handleHashChange);
	window.addEventListener("keydown", handleKeyDown);
	window.addEventListener("beforeunload", handleBeforeUnload);
	void loadCurrentProduct();
});

onBeforeUnmount(() => {
	window.removeEventListener("hashchange", handleHashChange);
	window.removeEventListener("keydown", handleKeyDown);
	window.removeEventListener("beforeunload", handleBeforeUnload);
	headerSync.cleanup();
});

defineExpose({
	confirmRouteLeave,
	save,
	isDirty,
});
</script>

<template>
	<div id="fchub-payment-plans-admin" class="pp-product-route-root fct-layout-width">
		<div class="pp-page">
			<Alert v-if="loading" type="info" content="Loading payment plan settings…" />
			<Alert v-if="error" type="error" :content="error" />
			<Alert v-if="success" type="success" :content="success" />

			<section class="pp-grid pp-grid--workspace">
				<div class="pp-stack">
					<Section
						title="Payment plan"
						description="Split payment into an upfront deposit and a scheduled balance."
						divided
					>
						<template #actions>
							<div class="pp-panel__header-actions">
								<Badge v-if="isDirty" type="warning" size="small" text="Unsaved changes" />
								<label class="pp-header-toggle">
									<span class="pp-header-toggle__label">{{ config.enabled ? "Enabled" : "Disabled" }}</span>
									<el-switch
										:model-value="config.enabled"
										aria-label="Plan enabled"
										@update:model-value="onEnabledChange"
									/>
								</label>
							</div>
						</template>

						<div class="pp-settings-list">
							<SettingRow
								label="Deposit"
								:description="depositHelp"
								:error="depositFieldError"
								layout="columns"
								group
							>
								<div class="pp-setting-control">
									<div class="pp-segmented-control" role="group" aria-label="Deposit type">
										<button
											type="button"
											class="pp-segmented-control__button"
											:class="{ 'is-active': config.deposit_type === 'fixed' }"
											:aria-pressed="config.deposit_type === 'fixed'"
											@click="setDepositType('fixed')"
										>
											Fixed amount
										</button>
										<button
											type="button"
											class="pp-segmented-control__button"
											:class="{ 'is-active': config.deposit_type === 'percent' }"
											:aria-pressed="config.deposit_type === 'percent'"
											@click="setDepositType('percent')"
										>
											Percent
										</button>
									</div>

									<template v-if="config.deposit_type === 'fixed'">
										<div class="pp-money-input" :class="{ 'is-invalid': Boolean(fieldErrors.deposit_amount) }">
											<span class="pp-money-input__currency" aria-hidden="true">{{ productCurrency }}</span>
											<input
												class="pp-control pp-money-input__field"
												type="text"
												inputmode="decimal"
												aria-label="Deposit amount"
												placeholder="200.00"
												:value="depositAmountDraft"
												:aria-invalid="Boolean(fieldErrors.deposit_amount)"
												@focus="focusMoneyField('deposit_amount')"
												@input="setMoneyField('deposit_amount', $event)"
												@blur="blurMoneyField('deposit_amount')"
											/>
										</div>
									</template>

									<template v-else>
										<div class="pp-percent-control">
											<input
												class="pp-range-control"
												type="range"
												aria-label="Deposit percent slider"
												:min="MIN_DEPOSIT_PERCENT"
												:max="MAX_DEPOSIT_PERCENT"
												step="1"
												:value="depositPercent"
												@input="setDepositPercent"
											/>
											<div class="pp-unit-input" :class="{ 'is-invalid': Boolean(fieldErrors.deposit_percent) }">
												<input
													class="pp-control pp-control--percent"
													type="number"
													aria-label="Deposit percent"
													:min="MIN_DEPOSIT_PERCENT"
													:max="MAX_DEPOSIT_PERCENT"
													step="1"
													:value="depositPercentDraft"
													:aria-invalid="Boolean(fieldErrors.deposit_percent)"
													@input="setDepositPercent"
													@change="commitDepositPercent"
													@blur="commitDepositPercent"
												/>
												<span class="pp-unit-input__suffix" aria-hidden="true">%</span>
											</div>
										</div>
									</template>
								</div>
							</SettingRow>

							<SettingRow
								label="Balance due"
								:description="dueHelp"
								:error="fieldErrors.due_rule_value"
								layout="columns"
								group
							>
								<div class="pp-setting-control">
									<div class="pp-segmented-control" role="group" aria-label="Due rule">
										<button
											v-for="option in DUE_RULE_OPTIONS"
											:key="option.value"
											type="button"
											class="pp-segmented-control__button"
											:class="{ 'is-active': config.due_rule_type === option.value }"
											:aria-pressed="config.due_rule_type === option.value"
											@click="setDueRuleType(option.value)"
										>
											{{ option.label }}
										</button>
									</div>

									<el-date-picker
										v-if="config.due_rule_type === 'fixed_date'"
										:model-value="fixedDueDatePicker"
										class="pp-element-date-picker"
										:class="{ 'is-invalid': Boolean(fieldErrors.due_rule_value) }"
										type="date"
										format="YYYY-MM-DD"
										value-format="YYYY-MM-DD"
										placeholder="Select balance due date"
										popper-class="pp-element-date-popper"
										:clearable="false"
										:teleported="false"
										@update:model-value="onFixedDueDateChange"
									/>

									<div v-else class="pp-days-control">
										<div class="pp-unit-input" :class="{ 'is-invalid': Boolean(fieldErrors.due_rule_value) }">
											<input
												class="pp-control pp-control--days"
												type="number"
												aria-label="Days after purchase"
												:min="MIN_DAYS_AFTER_PURCHASE"
												:max="MAX_DAYS_AFTER_PURCHASE"
												step="1"
												:value="daysAfterPurchaseDraft"
												:aria-invalid="Boolean(fieldErrors.due_rule_value)"
												@input="setDaysAfterPurchase"
												@change="commitDaysAfterPurchase"
												@blur="commitDaysAfterPurchase"
											/>
											<span class="pp-unit-input__suffix" aria-hidden="true">days</span>
										</div>
										<input
											class="pp-range-control"
											type="range"
											aria-label="Days after purchase slider"
											:min="MIN_DAYS_AFTER_PURCHASE"
											:max="MAX_DAYS_AFTER_PURCHASE"
											step="1"
											:value="daysAfterPurchase"
											@input="setDaysAfterPurchase"
										/>
									</div>
								</div>
							</SettingRow>

							<div class="pp-field pp-field--wide pp-field--spaced">
								<span class="pp-setting-label">How should the balance be collected?</span>
								<div class="pp-choice-grid">
									<button
										v-for="option in COLLECTION_MODE_OPTIONS"
										:key="option.value"
										type="button"
										class="pp-choice-card"
										:class="{ 'is-active': config.collection_mode === option.value }"
										:aria-pressed="config.collection_mode === option.value"
										@click="setCollectionMode(option.value)"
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
					</Section>

					<PaymentPlanAdvancedPanel
						:open="advancedOpen"
						:active-tab="advancedTab"
						:config="config"
						:field-errors="fieldErrors"
						:product-currency="productCurrency"
						:fixed-balance-help="moneyFieldHelp('fixed_balance_amount')"
						:fixed-balance-draft="fixedBalanceDraft"
						:payment-link-ttl-draft="paymentLinkTtlDraft"
						:uses-automatic-collection="usesAutomaticCollection"
						:rules-has-error="rulesHasError"
						:emails-has-error="emailsHasError"
						:copy-has-error="copyHasError"
						@update:open="advancedOpen = $event"
						@update:active-tab="advancedTab = $event"
						@set-balance-mode="setBalanceMode"
						@focus-fixed-balance="focusMoneyField('fixed_balance_amount')"
						@input-fixed-balance="setMoneyField('fixed_balance_amount', $event)"
						@blur-fixed-balance="blurMoneyField('fixed_balance_amount')"
						@set-allow-early-payment="setAllowEarlyPayment"
						@input-payment-link-ttl="setPaymentLinkTtlDays"
						@commit-payment-link-ttl="commitPaymentLinkTtlDays"
						@set-late-purchase-policy="setLatePurchasePolicy"
						@toggle-day-preset="toggleDayPreset"
						@clear-day-list="clearDayList"
						@input-day-list="setDayListField"
						@input-copy-field="setCopyField"
						@use-recommended-copy="useRecommendedCopy"
					/>
				</div>

				<aside class="pp-stack">
					<PaymentPlanLiveSummary
						:enabled="config.enabled"
						:variations="product.variations"
						:selected-variation-id="selectedVariationId"
						:product-currency="productCurrency"
						:locale="locale"
						:preview="preview"
						:product-price-label="productPriceLabel"
						:shop-timezone="shopTimezone"
						:error="error"
						:success="success"
						:saving="saving"
						:loading="loading"
						@select-variation="setSelectedVariation"
						@save="save"
					/>
				</aside>
			</section>
		</div>
	</div>
</template>
