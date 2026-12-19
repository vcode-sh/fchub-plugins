/**
 * FCHub Wishlist v1.0.0
 * Bundled production build — IIFE wrapper around all modules.
 */
(function () {
	"use strict";

	/* ========================================================================
       Counter Sync
       ======================================================================== */

	var CounterSync = {
		update: function (count) {
			var badges = document.querySelectorAll("[data-fchub-wishlist-count]");
			var text = count > 0 ? String(count) : "";

			for (var i = 0; i < badges.length; i++) {
				badges[i].textContent = text;
				if (count > 0) {
					badges[i].classList.add("has-items");
				} else {
					badges[i].classList.remove("has-items");
				}
			}
		},
	};

	/* ========================================================================
       UI State
       ======================================================================== */

	var _items = new Map();

	var UiState = {
		load: function (items) {
			_items.clear();
			if (items && items.length) {
				for (var i = 0; i < items.length; i++) {
					_items.set(this._key(items[i].product_id, items[i].variant_id), true);
				}
			}
			this._syncDom();
		},

		has: function (productId, variantId) {
			if (_items.has(this._key(productId, variantId))) {
				return true;
			}
			if (!variantId) {
				var prefix = productId + "-";
				var matched = false;
				_items.forEach(function (_val, key) {
					if (key.indexOf(prefix) === 0) {
						matched = true;
					}
				});
				return matched;
			}
			return false;
		},

		add: function (productId, variantId) {
			_items.set(this._key(productId, variantId), true);
			this._syncDom();
		},

		remove: function (productId, variantId) {
			_items.delete(this._key(productId, variantId));
			this._syncDom();
		},

		removeOneForProduct: function (productId) {
			var exactKey = this._key(productId, 0);
			if (_items.has(exactKey)) {
				_items.delete(exactKey);
			} else {
				var prefix = productId + "-";
				var targetKey = null;
				_items.forEach(function (_val, key) {
					if (targetKey === null && key.indexOf(prefix) === 0) {
						targetKey = key;
					}
				});
				if (targetKey !== null) {
					_items.delete(targetKey);
				}
			}
			this._syncDom();
		},

		snapshot: function () {
			return new Map(_items);
		},

		restore: function (snapshot) {
			_items = new Map(snapshot);
			this._syncDom();
		},

		getCount: function () {
			return _items.size;
		},

		_syncDom: function () {
			var buttons = document.querySelectorAll("[data-fchub-wishlist-toggle]");
			for (var i = 0; i < buttons.length; i++) {
				var btn = buttons[i];
				var pid = parseInt(btn.getAttribute("data-product-id"), 10);
				var vid = parseInt(btn.getAttribute("data-variant-id"), 10) || 0;
				var labels = this._labels(btn);
				var textEl = btn.querySelector(".fchub-wishlist-add-text");
				if (this.has(pid, vid)) {
					btn.classList.add("is-active");
					btn.setAttribute("aria-pressed", "true");
					btn.setAttribute("aria-label", labels.remove);
					btn.setAttribute("title", labels.remove);
					if (textEl) {
						textEl.textContent = labels.remove;
					}
				} else {
					btn.classList.remove("is-active");
					btn.setAttribute("aria-pressed", "false");
					btn.setAttribute("aria-label", labels.add);
					btn.setAttribute("title", labels.add);
					if (textEl) {
						textEl.textContent = labels.add;
					}
				}
			}
		},

		_labels: function (btn) {
			var i18n =
				(window.fchubWishlistVars && window.fchubWishlistVars.i18n) || {};
			var addLabel =
				btn.getAttribute("data-label-add") || i18n.add || "Add to Wishlist";
			var removeLabel =
				btn.getAttribute("data-label-remove") ||
				i18n.remove ||
				"Remove from Wishlist";
			return { add: addLabel, remove: removeLabel };
		},

		_key: function (productId, variantId) {
			return productId + "-" + (variantId || 0);
		},
	};

	/* ========================================================================
       API Client
       ======================================================================== */

	var ApiClient = {
		toggle: function (productId, variantId) {
			return this._post("items/toggle", {
				product_id: productId,
				variant_id: variantId || 0,
			});
		},

		getStatus: function () {
			return this._get("status");
		},

		getItems: function (page) {
			return this._get("items?page=" + (page || 1));
		},

		addAllToCart: function () {
			return this._post("add-all-to-cart", {});
		},

		remove: function (productId, variantId) {
			return this._delete("items", {
				product_id: productId,
				variant_id: variantId || 0,
			});
		},

		_get: function (endpoint) {
			return fetch(this._url(endpoint), {
				method: "GET",
				headers: this._headers(),
				credentials: "same-origin",
				cache: "no-store",
			}).then(this._handleResponse);
		},

		_post: function (endpoint, body) {
			return fetch(this._url(endpoint), {
				method: "POST",
				headers: this._headers(),
				credentials: "same-origin",
				body: JSON.stringify(body),
			}).then(this._handleResponse);
		},

		_delete: function (endpoint, body) {
			return fetch(this._url(endpoint), {
				method: "DELETE",
				headers: this._headers(),
				credentials: "same-origin",
				body: JSON.stringify(body),
			}).then(this._handleResponse);
		},

		_url: function (endpoint) {
			var base =
				(window.fchubWishlistVars && window.fchubWishlistVars.restUrl) ||
				"/wp-json/fchub-wishlist/v1/";
			return base + endpoint;
		},

		_headers: function () {
			var headers = { "Content-Type": "application/json" };
			var nonce = window.fchubWishlistVars && window.fchubWishlistVars.nonce;
			if (nonce) {
				headers["X-WP-Nonce"] = nonce;
			}
			return headers;
		},

		_handleResponse: function (response) {
			return response.text().then(function (text) {
				var data = {};

				try {
					data = text ? JSON.parse(text) : {};
				} catch (e) {
					data = {};
				}

				if (!response.ok) {
					return Promise.reject(data);
				}
				return data;
			});
		},
	};

	function _errorMessage(error) {
		if (
			error &&
			typeof error.message === "string" &&
			error.message.trim() !== ""
		) {
			return error.message;
		}

		var i18n =
			(window.fchubWishlistVars && window.fchubWishlistVars.i18n) || {};
		return i18n.error || "Something went wrong. Please try again.";
	}

	function _notifyError(error) {
		var message = _errorMessage(error);

		document.dispatchEvent(
			new CustomEvent("fchub_wishlist:error", {
				detail: { message: message },
			}),
		);

		if (typeof window.alert === "function") {
			window.alert(message);
		}
	}

	/* ========================================================================
       Toggle Handler
       ======================================================================== */

	var _debounceTimers = new Map();
	var DEBOUNCE_MS = 300;

	var ToggleHandler = {
		init: function () {
			document.addEventListener("click", function (e) {
				var btn = e.target.closest("[data-fchub-wishlist-toggle]");
				if (!btn) return;

				e.preventDefault();
				e.stopPropagation();

				var productId = parseInt(btn.getAttribute("data-product-id"), 10);
				var variantId = parseInt(btn.getAttribute("data-variant-id"), 10) || 0;
				if (!productId) return;

				var key = productId + "-" + variantId;
				if (_debounceTimers.has(key)) {
					clearTimeout(_debounceTimers.get(key));
				}

				_debounceTimers.set(
					key,
					setTimeout(function () {
						_debounceTimers.delete(key);
						ToggleHandler._toggle(productId, variantId);
					}, DEBOUNCE_MS),
				);
			});
		},

		_toggle: function (productId, variantId) {
			var previousState = UiState.snapshot();
			var wasActive = UiState.has(productId, variantId);

			if (wasActive) {
				if (variantId > 0) {
					UiState.remove(productId, variantId);
				} else {
					UiState.removeOneForProduct(productId);
				}
			} else {
				UiState.add(productId, variantId);
			}
			CounterSync.update(UiState.getCount());

			ApiClient.toggle(productId, variantId)
				.then(function (res) {
					var data = res.data || res;
					var resolvedVariantId =
						data.item && data.item.variant_id != null
							? parseInt(data.item.variant_id, 10)
							: data.variant_id != null
								? parseInt(data.variant_id, 10)
								: variantId;

					UiState.restore(previousState);
					if (data.action === "added") {
						UiState.add(productId, resolvedVariantId);
					} else if (data.action === "removed") {
						UiState.remove(productId, resolvedVariantId);
					}
					CounterSync.update(
						data.count != null ? data.count : UiState.getCount(),
					);
				})
				.catch(function (error) {
					UiState.restore(previousState);
					CounterSync.update(UiState.getCount());
					_notifyError(error);
				});
		},
	};

	/* ========================================================================
       Page Handler (remove, add-to-cart, add-all)
       ======================================================================== */

	var PageHandler = {
		init: function () {
			document.addEventListener("click", function (e) {
				var btn = e.target.closest("[data-fchub-wishlist-remove]");
				if (!btn) return;

				e.preventDefault();
				var productId = parseInt(btn.getAttribute("data-product-id"), 10);
				var variantId = parseInt(btn.getAttribute("data-variant-id"), 10) || 0;
				if (!productId) return;

				PageHandler._remove(productId, variantId, btn);
			});

			document.addEventListener("click", function (e) {
				var btn = e.target.closest("[data-fchub-wishlist-add-to-cart]");
				if (!btn) return;

				e.preventDefault();
				var variantId = parseInt(btn.getAttribute("data-variant-id"), 10);
				if (!variantId) return;

				PageHandler._addToCart(variantId, btn);
			});

			document.addEventListener("click", function (e) {
				var btn = e.target.closest("[data-fchub-wishlist-add-all]");
				if (!btn) return;

				e.preventDefault();
				PageHandler._addAllToCart(btn);
			});
		},

		_remove: function (productId, variantId, btn) {
			var itemEl = btn.closest("[data-fchub-wishlist-item]");

			UiState.remove(productId, variantId);
			if (itemEl) itemEl.classList.add("fchub-wishlist-item--removing");

			ApiClient.remove(productId, variantId)
				.then(function (res) {
					var data = res.data || res;
					CounterSync.update(
						data.count != null ? data.count : UiState.getCount(),
					);
					if (itemEl) itemEl.remove();

					var page = document.querySelector("[data-fchub-wishlist-page]");
					if (page && !page.querySelector("[data-fchub-wishlist-item]")) {
						location.reload();
					}
				})
				.catch(function (error) {
					UiState.add(productId, variantId);
					if (itemEl) itemEl.classList.remove("fchub-wishlist-item--removing");
					_notifyError(error);
				});
		},

		_addToCart: function (variantId, btn) {
			if (!variantId) return;

			btn.disabled = true;
			PageHandler._pushToCart(variantId)
				.catch(function (error) {
					_notifyError(error);
				})
				.finally(function () {
					btn.disabled = false;
				});
		},

		_pushToCart: function (cartItemId) {
			if (window.fluentCartCart && window.fluentCartCart.addProduct) {
				try {
					var result = window.fluentCartCart.addProduct(cartItemId, 1);
					return Promise.resolve(result).then(function (res) {
						if (window.fluentCartCart.openModal) {
							window.fluentCartCart.openModal();
						}
						return res;
					});
				} catch (e) {
					return Promise.reject(e);
				}
			}

			var ajaxUrl =
				(window.fchubWishlistVars && window.fchubWishlistVars.ajaxUrl) ||
				"/wp-admin/admin-ajax.php";
			var cartAjax =
				(window.fchubWishlistVars && window.fchubWishlistVars.cartAjax) || {};
			var action = cartAjax.action || "fluent_cart_checkout_routes";
			var checkoutAction =
				cartAjax.checkout_action || "fluent_cart_cart_update";
			var params = new URLSearchParams();
			params.set("action", action);
			params.set("fc_checkout_action", checkoutAction);
			params.set("item_id", String(cartItemId));
			params.set("quantity", "1");

			return fetch(ajaxUrl + "?" + params.toString(), {
				method: "GET",
				credentials: "same-origin",
			}).then(function (response) {
				if (!response.ok) {
					return Promise.reject({ message: "Could not add item to cart." });
				}
				return response;
			});
		},

		_addAllToCart: function (btn) {
			btn.disabled = true;
			ApiClient.addAllToCart()
				.then(function (res) {
					var data = res.data || res;
					var items = Array.isArray(data.items) ? data.items : [];
					var queue = Promise.resolve();

					for (var i = 0; i < items.length; i++) {
						var item = items[i];
						var cartItemId = parseInt(item.variant_id || item.product_id, 10);
						if (!cartItemId) {
							continue;
						}

						queue = queue.then(
							(function (id) {
								return function () {
									return PageHandler._pushToCart(id);
								};
							})(cartItemId),
						);
					}

					return queue;
				})
				.catch(function (error) {
					_notifyError(error);
				})
				.finally(function () {
					btn.disabled = false;
				});
		},
	};

	/* ========================================================================
       Variant Sync
       ======================================================================== */

	var VariantSync = {
		init: function () {
			window.addEventListener(
				"fluentCartSingleProductVariationChanged",
				function (e) {
					var detail = e.detail || {};
					var productId = parseInt(detail.productId, 10);
					var variationId = parseInt(detail.variationId, 10);
					if (!productId || !variationId) return;

					var buttons = document.querySelectorAll(
						'[data-fchub-wishlist-toggle][data-product-id="' + productId + '"]',
					);

					for (var i = 0; i < buttons.length; i++) {
						buttons[i].setAttribute("data-variant-id", String(variationId));
						if (UiState.has(productId, variationId)) {
							buttons[i].classList.add("is-active");
							buttons[i].setAttribute("aria-pressed", "true");
						} else {
							buttons[i].classList.remove("is-active");
							buttons[i].setAttribute("aria-pressed", "false");
						}
					}
				},
			);

			function syncButtonsForProduct(productId) {
				var buttons = document.querySelectorAll(
					'[data-fchub-wishlist-toggle][data-product-id="' + productId + '"]',
				);
				for (var i = 0; i < buttons.length; i++) {
					var vid =
						parseInt(buttons[i].getAttribute("data-variant-id"), 10) || 0;
					if (UiState.has(productId, vid)) {
						buttons[i].classList.add("is-active");
						buttons[i].setAttribute("aria-pressed", "true");
					} else {
						buttons[i].classList.remove("is-active");
						buttons[i].setAttribute("aria-pressed", "false");
					}
				}
			}

			window.addEventListener(
				"fluentCartSingleProductModalOpened",
				function (e) {
					var detail = e.detail || {};
					var productId = parseInt(detail.productId, 10);
					if (!productId) return;

					var observer = new MutationObserver(function () {
						syncButtonsForProduct(productId);

						if (
							document.querySelector(
								'[data-fchub-wishlist-toggle][data-product-id="' +
									productId +
									'"]',
							)
						) {
							observer.disconnect();
						}
					});

					observer.observe(document.body, {
						childList: true,
						subtree: true,
					});

					syncButtonsForProduct(productId);

					setTimeout(function () {
						observer.disconnect();
					}, 3000);
				},
			);
		},
	};

	/* ========================================================================
       Init
       ======================================================================== */

	function boot() {
		ApiClient.getStatus()
			.then(function (res) {
				var data = res.data || res;
				UiState.load(data.items || []);
				CounterSync.update(
					data.count != null ? data.count : UiState.getCount(),
				);
			})
			.catch(function () {
				// Silent fail — buttons work without pre-loaded state
			});

		ToggleHandler.init();
		PageHandler.init();
		VariantSync.init();
	}

	// On the customer portal the script is enqueued inside a render_callback
	// that runs after DOMContentLoaded has already fired. Handle both cases.
	if (document.readyState === "loading") {
		document.addEventListener("DOMContentLoaded", boot);
	} else {
		boot();
	}

	// FluentCart renders product listings asynchronously via Vue.
	// When the app finishes rendering, it fires this event — re-sync hearts.
	document.addEventListener("fluent_cart_app_loaded", function () {
		UiState._syncDom();
	});
})();
