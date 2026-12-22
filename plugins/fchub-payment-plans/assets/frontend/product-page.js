(() => {
	const CARD_SELECTOR = "[data-fchub-payment-plan-product-card]";
	const BUY_SECTION_SELECTOR = "[data-fluent-cart-product-pricing-section]";
	const BUY_BUTTON_SELECTOR =
		"[data-fluent-cart-direct-checkout-button], [data-fluent-cart-add-to-cart-button]";
	const DIRECT_CHECKOUT_SELECTOR = "[data-fluent-cart-direct-checkout-button]";
	const PRODUCT_CARD_ADD_TO_CART_SELECTOR =
		"[data-fct-product-card] [data-fluent-cart-add-to-cart-button][data-cart-id]";
	const COOKIE_PREFIX = "fchub_pp_mode_";
	const PRODUCT_COOKIE_PREFIX = "fchub_pp_product_";
	const MODE_QUERY_KEY = "fchub_payment_plan_mode";
	const PAYMENT_PLAN = "payment_plan";
	const FULL_PAYMENT = "full_payment";

	const FRONTEND_CONFIG = window.fchubPaymentPlansFrontend || {};
	const VIEW_OPTIONS_TEXT =
		typeof FRONTEND_CONFIG.viewOptionsText === "string" && FRONTEND_CONFIG.viewOptionsText !== ""
			? FRONTEND_CONFIG.viewOptionsText
			: "View Options";

	const controllers = new WeakMap();
	const activeControllers = new Set();

	class SectionController {
		constructor(section, card) {
			this.section = section;
			this.card = card;
			this.productId = parsePositiveInt(
				card.dataset.productId || section.dataset.productId || "",
			);
			this.variations = parseVariationMap(card);
			this.selectedMode = readCheckedMode(card);
			this.currentVariationId = -1;
			this.observer = null;

			this.bindCardEvents();
			this.bindSectionEvents();
			this.bindVariationObserver();
			this.syncToVariation(resolveVariationId(section), true);
		}

		bindCardEvents() {
			this.card.addEventListener("change", (event) => {
				const target = event.target;
				if (!(target instanceof HTMLInputElement) || target.type !== "radio") {
					return;
				}

				const mode = normalizeMode(target.value);
				if (!mode) {
					return;
				}

				this.selectedMode = mode;
				this.applyModeVisuals();
				this.persistActiveChoice();
			});
		}

		bindSectionEvents() {
			const captureChoice = (event) => {
				const target = event.target;
				if (!(target instanceof Element)) {
					return;
				}

				const button = target.closest(BUY_BUTTON_SELECTOR);
				if (!button || !this.section.contains(button)) {
					return;
				}

				const variationId = resolveVariationId(this.section);
				if (variationId !== this.currentVariationId) {
					this.syncToVariation(variationId, false);
				}

				this.persistActiveChoice();
			};

			this.section.addEventListener("pointerdown", captureChoice, true);
			this.section.addEventListener("click", captureChoice, true);
		}

		bindVariationObserver() {
			this.observer = new MutationObserver(() => {
				const nextId = resolveVariationId(this.section);
				if (nextId !== this.currentVariationId) {
					this.syncToVariation(nextId, false);
				}
			});

			this.observer.observe(this.section, {
				attributes: true,
				attributeFilter: ["data-cart-id", "href", "disabled"],
				subtree: true,
			});
		}

		destroy() {
			if (this.observer) {
				this.observer.disconnect();
				this.observer = null;
			}
		}

		syncToVariation(variationId, isInitial) {
			const effectiveId =
				variationId > 0
					? variationId
					: isInitial
						? parsePositiveInt(this.card.dataset.variationId || "")
						: 0;

			this.currentVariationId = effectiveId;

			if (effectiveId <= 0) {
				this.card.hidden = true;
				this.stripBuyNowModeParam();
				return;
			}

			const entry = this.variations[String(effectiveId)];
			if (!entry) {
				this.card.hidden = true;
				this.stripBuyNowModeParam();
				return;
			}

			this.card.hidden = false;
			this.card.dataset.variationId = String(effectiveId);
			this.card.dataset.allowFull = entry.allow_full ? "yes" : "no";
			this.card.dataset.forcedFull = entry.forced_full ? "yes" : "no";

			this.renderVariationData(entry);
			this.applyModeVisuals();
			this.persistActiveChoice();
		}

		renderVariationData(entry) {
			const forcedNotice = this.card.querySelector("[data-fchub-forced-notice]");
			const forcedText = this.card.querySelector("[data-fchub-forced-text]");
			const choicesGroup = this.card.querySelector("[data-fchub-choices-group]");
			const soloSummary = this.card.querySelector("[data-fchub-solo-summary]");
			const planTitle = this.card.querySelector("[data-fchub-plan-title]");
			const planSub = this.card.querySelector("[data-fchub-plan-sub]");
			const depositAmount = this.card.querySelector("[data-fchub-deposit-amount]");
			const fullAmount = this.card.querySelector("[data-fchub-full-amount]");
			const soloTitle = this.card.querySelector("[data-fchub-solo-title]");
			const soloSub = this.card.querySelector("[data-fchub-solo-sub]");
			const soloDeposit = this.card.querySelector("[data-fchub-solo-deposit]");
			const disclosure = this.card.querySelector("[data-fchub-disclosure]");

			if (forcedText) forcedText.textContent = entry.forced_text || "";
			if (planTitle) planTitle.textContent = entry.plan_title || "";
			if (planSub) planSub.textContent = entry.plan_subtitle || "";
			if (depositAmount) depositAmount.textContent = entry.deposit_label || "";
			if (fullAmount) fullAmount.textContent = entry.price_label || "";
			if (soloTitle) soloTitle.textContent = entry.plan_title || "";
			if (soloSub) soloSub.textContent = entry.plan_subtitle || "";
			if (soloDeposit) soloDeposit.textContent = entry.deposit_label || "";
			if (disclosure) disclosure.textContent = entry.disclosure || "";

			if (forcedNotice instanceof HTMLElement) {
				forcedNotice.hidden = !entry.forced_full;
			}
			if (choicesGroup instanceof HTMLElement) {
				choicesGroup.hidden = entry.forced_full || !entry.allow_full;
			}
			if (soloSummary instanceof HTMLElement) {
				soloSummary.hidden = entry.forced_full || entry.allow_full;
			}
		}

		effectiveMode() {
			if (this.card.dataset.forcedFull === "yes") {
				return FULL_PAYMENT;
			}

			if (this.card.dataset.allowFull !== "yes") {
				return PAYMENT_PLAN;
			}

			return this.selectedMode || PAYMENT_PLAN;
		}

		applyModeVisuals() {
			const mode = this.effectiveMode();
			const forced = this.card.dataset.forcedFull === "yes";

			this.card.querySelectorAll('input[type="radio"]').forEach((input) => {
				if (input instanceof HTMLInputElement) {
					input.checked = input.value === mode;
				}
			});

			this.card.querySelectorAll("[data-fchub-mode-option]").forEach((option) => {
				option.classList.toggle("is-selected", option.getAttribute("data-mode") === mode);
			});

			const disclosure = this.card.querySelector("[data-fchub-disclosure]");
			if (disclosure instanceof HTMLElement) {
				const hasText = (disclosure.textContent || "").trim() !== "";
				disclosure.hidden = !hasText || forced;
				const inactive = !hasText || forced || mode !== PAYMENT_PLAN;
				disclosure.classList.toggle("is-inactive", inactive);
				disclosure.setAttribute("aria-hidden", inactive ? "true" : "false");
			}
		}

		persistActiveChoice() {
			if (this.card.hidden || this.currentVariationId <= 0) {
				return;
			}

			const mode = this.effectiveMode();
			setCookie(`${COOKIE_PREFIX}${this.currentVariationId}`, mode);
			if (this.productId > 0) {
				setCookie(`${PRODUCT_COOKIE_PREFIX}${this.productId}`, mode);
			}

			this.syncBuyNowModeParam(mode);
		}

		syncBuyNowModeParam(mode) {
			this.section.querySelectorAll(DIRECT_CHECKOUT_SELECTOR).forEach((link) => {
				const rawHref = link.getAttribute("href");
				if (!rawHref) {
					return;
				}

				try {
					const url = new URL(rawHref, window.location.origin);
					if (url.searchParams.get(MODE_QUERY_KEY) === mode) {
						return;
					}
					url.searchParams.set(MODE_QUERY_KEY, mode);
					link.setAttribute("href", url.toString());
				} catch {
					// Ignore non-URL hrefs.
				}
			});
		}

		stripBuyNowModeParam() {
			this.section.querySelectorAll(DIRECT_CHECKOUT_SELECTOR).forEach((link) => {
				const rawHref = link.getAttribute("href");
				if (!rawHref || !rawHref.includes(MODE_QUERY_KEY)) {
					return;
				}

				try {
					const url = new URL(rawHref, window.location.origin);
					if (!url.searchParams.has(MODE_QUERY_KEY)) {
						return;
					}
					url.searchParams.delete(MODE_QUERY_KEY);
					link.setAttribute("href", url.toString());
				} catch {
					// Ignore non-URL hrefs.
				}
			});
		}
	}

	function parseVariationMap(card) {
		const script = card.querySelector("script[data-fchub-plan-variations]");
		if (!script || !script.textContent) {
			return {};
		}

		try {
			const parsed = JSON.parse(script.textContent);
			return parsed && typeof parsed === "object" ? parsed : {};
		} catch {
			return {};
		}
	}

	function readCheckedMode(card) {
		const checked = card.querySelector('input[type="radio"]:checked');
		if (checked instanceof HTMLInputElement) {
			return normalizeMode(checked.value) || PAYMENT_PLAN;
		}

		return card.dataset.forcedFull === "yes" ? FULL_PAYMENT : PAYMENT_PLAN;
	}

	function normalizeMode(value) {
		if (value === PAYMENT_PLAN || value === FULL_PAYMENT) {
			return value;
		}

		return "";
	}

	function parsePositiveInt(value) {
		const parsed = Number.parseInt(String(value || ""), 10);

		return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
	}

	function setCookie(name, value) {
		const secure = window.location.protocol === "https:" ? "; secure" : "";
		document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=1800; samesite=lax${secure}`;
	}

	function resolveVariationId(section) {
		const buttons = section.querySelectorAll(BUY_BUTTON_SELECTOR);
		for (const button of buttons) {
			if (!(button instanceof HTMLElement)) {
				continue;
			}

			if (button.hasAttribute("disabled") && button.getAttribute("data-cart-id") === "") {
				return 0;
			}

			const fromAttr = parsePositiveInt(button.getAttribute("data-cart-id") || "");
			if (fromAttr > 0) {
				return fromAttr;
			}

			const href = button.getAttribute("href") || "";
			const match = href.match(/[?&]item_id=(\d+)/);
			if (match) {
				const fromHref = parsePositiveInt(match[1]);
				if (fromHref > 0) {
					return fromHref;
				}
			}
		}

		return 0;
	}

	function initSection(section) {
		if (!(section instanceof HTMLElement)) {
			return;
		}

		const existing = controllers.get(section);
		if (existing) {
			if (existing.card.isConnected) {
				existing.syncToVariation(resolveVariationId(section), false);
				return;
			}
			existing.destroy();
			activeControllers.delete(existing);
			controllers.delete(section);
		}

		const card = section.querySelector(CARD_SELECTOR);
		if (card instanceof HTMLElement) {
			const controller = new SectionController(section, card);
			controllers.set(section, controller);
			activeControllers.add(controller);
			return;
		}

		if (section.dataset.fchubPlanFallbackChecked === "yes") {
			return;
		}

		const productId = parsePositiveInt(section.dataset.productId || "");
		if (productId <= 0) {
			return;
		}

		const enabledProductIds = window.fchubPaymentPlansFrontend?.enabledProductIds;
		if (
			Array.isArray(enabledProductIds) &&
			!enabledProductIds.includes(productId) &&
			!enabledProductIds.includes(String(productId))
		) {
			section.dataset.fchubPlanFallbackChecked = "yes";
			return;
		}

		section.dataset.fchubPlanFallbackChecked = "yes";
		void fetchAndInjectFallbackCard(section, productId);
	}

	async function fetchAndInjectFallbackCard(section, productId) {
		const base =
			typeof FRONTEND_CONFIG.previewRestBase === "string" && FRONTEND_CONFIG.previewRestBase !== ""
				? FRONTEND_CONFIG.previewRestBase
				: `${window.location.origin}/wp-json/fchub-payment-plans/v1/product-preview/`;

		try {
			const url = new URL(`${base.replace(/\/+$/, "")}/${productId}`, window.location.origin);
			const variationId = resolveVariationId(section);
			if (variationId > 0) {
				url.searchParams.set("variation_id", String(variationId));
			}

			const response = await fetch(url.toString(), { credentials: "same-origin" });
			const payload = await response.json().catch(() => ({}));
			const data = payload?.data ?? payload;
			if (!response.ok || !data?.html || !section.isConnected || section.querySelector(CARD_SELECTOR)) {
				return;
			}

			const template = document.createElement("template");
			template.innerHTML = String(data.html).trim();
			const card = template.content.firstElementChild;
			if (!(card instanceof HTMLElement)) {
				return;
			}

			const buttonsWrap = section.querySelector(".fct-product-buttons-wrap");
			if (buttonsWrap) {
				buttonsWrap.prepend(card);
			} else {
				section.prepend(card);
			}

			initSection(section);
		} catch (error) {
			console.error("Payment plan preview load failed.", error);
		}
	}

	function initAllSections(root = document) {
		if (!(root instanceof Document || root instanceof HTMLElement)) {
			return;
		}

		root.querySelectorAll(BUY_SECTION_SELECTOR).forEach((section) => {
			initSection(section);
		});
	}

	function initShopCards(root = document) {
		const choiceMap = FRONTEND_CONFIG.shopCardChoices;
		if (!choiceMap || typeof choiceMap !== "object") {
			return;
		}

		root.querySelectorAll(PRODUCT_CARD_ADD_TO_CART_SELECTOR).forEach((button) => {
			if (!(button instanceof HTMLElement) || button.dataset.fchubChoiceApplied === "yes") {
				return;
			}

			const variationId = parsePositiveInt(button.getAttribute("data-cart-id") || "");
			const productId = parsePositiveInt(choiceMap[String(variationId)] || "");
			if (productId <= 0) {
				return;
			}

			button.dataset.fchubChoiceApplied = "yes";
			button.removeAttribute("data-fluent-cart-add-to-cart-button");
			button.removeAttribute("data-variation-type");
			button.removeAttribute("data-is-custom");
			button.setAttribute("data-fluent-cart-single-product-card-view-button", "");
			button.setAttribute("data-product-id", String(productId));
			button.classList.remove("fluent-cart-add-to-cart-button");
			button.classList.add("fct-product-view-button", "fct-single-product-card-view-button");

			const text = button.querySelector(".fct-button-text, .text");
			if (text) {
				text.textContent = VIEW_OPTIONS_TEXT;
			}
		});
	}

	window.addEventListener("fluentCartSingleProductVariationChanged", (event) => {
		const detail = event instanceof CustomEvent ? event.detail || {} : {};
		const productId = parsePositiveInt(detail.productId || "");
		const variationId = parsePositiveInt(detail.variationId || "");

		activeControllers.forEach((controller) => {
			if (!controller.section.isConnected || !controller.card.isConnected) {
				controller.destroy();
				activeControllers.delete(controller);
				controllers.delete(controller.section);
				return;
			}

			if (productId > 0 && controller.productId !== productId) {
				return;
			}

			controller.syncToVariation(variationId, false);
		});
	});

	window.addEventListener("fluentCartSingleProductModalOpened", (event) => {
		activeControllers.forEach((controller) => {
			if (!controller.section.isConnected || !controller.card.isConnected) {
				controller.destroy();
				activeControllers.delete(controller);
				controllers.delete(controller.section);
			}
		});
		const detail = event instanceof CustomEvent ? event.detail || {} : {};
		const root = detail.root instanceof HTMLElement ? detail.root : document;
		initAllSections(root);
	});

	const shopGrid = document.querySelector("[data-fluent-cart-shop-app-product-list]");
	if (shopGrid instanceof HTMLElement) {
		new MutationObserver(() => initShopCards(shopGrid)).observe(shopGrid, {
			childList: true,
			subtree: true,
		});
	}

	initAllSections(document);
	initShopCards(document);
})();
