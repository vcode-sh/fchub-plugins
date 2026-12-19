/**
 * Click delegation handler for wishlist toggle buttons.
 * Implements optimistic UI updates with rollback on failure.
 */

import ApiClient from './api-client.js';
import UiState from './ui-state.js';
import CounterSync from './counter-sync.js';

var _debounceTimers = new Map();
var DEBOUNCE_MS = 300;

function getErrorMessage(error) {
    if (error && typeof error.message === 'string' && error.message.trim() !== '') {
        return error.message;
    }

    var i18n = (window.fchubWishlistVars && window.fchubWishlistVars.i18n) || {};
    return i18n.error || 'Something went wrong. Please try again.';
}

function notifyError(error) {
    var message = getErrorMessage(error);

    document.dispatchEvent(new CustomEvent('fchub_wishlist:error', {
        detail: { message: message },
    }));

    if (typeof window.alert === 'function') {
        window.alert(message);
    }
}

var ToggleHandler = {
    /**
     * Initialise event delegation on document for all wishlist toggle buttons.
     */
    init: function () {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-fchub-wishlist-toggle]');
            if (!btn) return;

            e.preventDefault();
            e.stopPropagation();

            var productId = parseInt(btn.getAttribute('data-product-id'), 10);
            var variantId = parseInt(btn.getAttribute('data-variant-id'), 10) || 0;

            if (!productId) return;

            var key = productId + '-' + variantId;

            // Debounce rapid clicks
            if (_debounceTimers.has(key)) {
                clearTimeout(_debounceTimers.get(key));
            }

            _debounceTimers.set(key, setTimeout(function () {
                _debounceTimers.delete(key);
                ToggleHandler._toggle(productId, variantId);
            }, DEBOUNCE_MS));
        });
    },

    /**
     * @param {number} productId
     * @param {number} variantId
     */
    _toggle: function (productId, variantId) {
        var previousState = UiState.snapshot();
        var wasActive = UiState.has(productId, variantId);

        // Optimistic update (never wipe sibling variants when variantId is 0)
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
                var resolvedVariantId = data.item && data.item.variant_id != null
                    ? parseInt(data.item.variant_id, 10)
                    : (data.variant_id != null ? parseInt(data.variant_id, 10) : variantId);

                UiState.restore(previousState);
                if (data.action === 'added') {
                    UiState.add(productId, resolvedVariantId);
                } else if (data.action === 'removed') {
                    UiState.remove(productId, resolvedVariantId);
                }
                CounterSync.update(data.count != null ? data.count : UiState.getCount());
            })
            .catch(function (error) {
                UiState.restore(previousState);
                CounterSync.update(UiState.getCount());
                notifyError(error);
            });
    },
};

export default ToggleHandler;
