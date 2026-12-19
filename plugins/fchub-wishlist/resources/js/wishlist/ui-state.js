/**
 * In-memory wishlist state.
 * Tracks which product+variant combinations are wishlisted and updates DOM accordingly.
 */

var _items = new Map();

var UiState = {
    load(items) {
        _items.clear();
        if (items && items.length) {
            for (var i = 0; i < items.length; i++) {
                _items.set(this._key(items[i].product_id, items[i].variant_id), true);
            }
        }
        this._syncDom();
    },

    has(productId, variantId) {
        if (_items.has(this._key(productId, variantId))) {
            return true;
        }
        if (!variantId) {
            var prefix = productId + '-';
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

    add(productId, variantId) {
        _items.set(this._key(productId, variantId), true);
        this._syncDom();
    },

    remove(productId, variantId) {
        _items.delete(this._key(productId, variantId));
        this._syncDom();
    },

    removeOneForProduct(productId) {
        var exactKey = this._key(productId, 0);
        if (_items.has(exactKey)) {
            _items.delete(exactKey);
        } else {
            var prefix = productId + '-';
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

    snapshot() {
        return new Map(_items);
    },

    restore(snapshot) {
        _items = new Map(snapshot);
        this._syncDom();
    },

    getCount() {
        return _items.size;
    },

    _syncDom() {
        var buttons = document.querySelectorAll('[data-fchub-wishlist-toggle]');
        for (var i = 0; i < buttons.length; i++) {
            var btn = buttons[i];
            var pid = parseInt(btn.getAttribute('data-product-id'), 10);
            var vid = parseInt(btn.getAttribute('data-variant-id'), 10) || 0;
            var labels = this._labels(btn);
            var textEl = btn.querySelector('.fchub-wishlist-add-text');

            if (this.has(pid, vid)) {
                btn.classList.add('is-active');
                btn.setAttribute('aria-pressed', 'true');
                btn.setAttribute('aria-label', labels.remove);
                btn.setAttribute('title', labels.remove);
                if (textEl) {
                    textEl.textContent = labels.remove;
                }
            } else {
                btn.classList.remove('is-active');
                btn.setAttribute('aria-pressed', 'false');
                btn.setAttribute('aria-label', labels.add);
                btn.setAttribute('title', labels.add);
                if (textEl) {
                    textEl.textContent = labels.add;
                }
            }
        }
    },

    _labels(btn) {
        var i18n = (window.fchubWishlistVars && window.fchubWishlistVars.i18n) || {};
        return {
            add: btn.getAttribute('data-label-add') || i18n.add || 'Add to Wishlist',
            remove: btn.getAttribute('data-label-remove') || i18n.remove || 'Remove from Wishlist',
        };
    },

    _key(productId, variantId) {
        return productId + '-' + (variantId || 0);
    },
};

export default UiState;
