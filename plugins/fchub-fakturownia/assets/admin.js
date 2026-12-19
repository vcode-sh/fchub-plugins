(function () {
    'use strict';

    var settings = window.FCHubFakturowniaAdmin || {};
    var settingsLabel = settings.settingsLabel || 'Settings';
    var observer = null;

    function isIntegrationsRoute() {
        var hash = window.location.hash || '';
        return hash === '#/integrations' || hash === '#/integrations/' || hash.indexOf('#/integrations?') === 0;
    }

    function linkFakturowniaCard() {
        var cards = document.querySelectorAll('.fct-integration-card');
        var linked = false;

        cards.forEach(function (card) {
            var title = card.querySelector('.title');
            if (!title || title.textContent.indexOf('Fakturownia') === -1) {
                return;
            }

            linked = true;
            if (card.dataset.fchubLinked) {
                return;
            }

            card.dataset.fchubLinked = '1';
            card.style.cursor = 'pointer';

            var description = card.querySelector('.desc');
            if (description) {
                var buttonWrapper = document.createElement('div');
                buttonWrapper.className = 'addon-setting-btn';
                buttonWrapper.style.cssText = 'margin-top: 8px;';

                var button = document.createElement('button');
                button.type = 'button';
                button.textContent = settingsLabel;
                button.style.cssText = [
                    'display: inline-flex; align-items: center; gap: 4px;',
                    'padding: 5px 12px; font-size: 13px; font-weight: 500;',
                    'border-radius: 4px; border: 1px solid #d0d5dd;',
                    'background: #fff; color: #344054; cursor: pointer; line-height: 1.5;'
                ].join('');
                button.addEventListener('mouseenter', function () {
                    button.style.background = '#f9fafb';
                });
                button.addEventListener('mouseleave', function () {
                    button.style.background = '#fff';
                });
                button.addEventListener('click', function (event) {
                    event.stopPropagation();
                    window.location.hash = '#/integrations/fakturownia';
                });

                buttonWrapper.appendChild(button);
                description.parentNode.insertBefore(buttonWrapper, description.nextSibling);
            }

            card.addEventListener('click', function (event) {
                if (event.target.tagName === 'A' || event.target.tagName === 'BUTTON') {
                    return;
                }
                window.location.hash = '#/integrations/fakturownia';
            });
        });

        return linked;
    }

    function stopObserving() {
        if (observer) {
            observer.disconnect();
            observer = null;
        }
    }

    function watchIntegrationsRoute() {
        stopObserving();

        if (!isIntegrationsRoute()) {
            return;
        }

        if (linkFakturowniaCard()) {
            return;
        }

        var root = document.getElementById('fluent_cart_plugin_app')
            || document.getElementById('fluent_cart_app')
            || document.body;
        if (!root) {
            return;
        }

        observer = new MutationObserver(function () {
            if (!isIntegrationsRoute() || linkFakturowniaCard()) {
                stopObserving();
            }
        });
        observer.observe(root, { childList: true, subtree: true });
    }

    function wrapHistoryMethod(methodName) {
        if (!window.history || typeof window.history[methodName] !== 'function') {
            return;
        }
        var original = window.history[methodName];
        window.history[methodName] = function () {
            var result = original.apply(this, arguments);
            window.dispatchEvent(new Event('fchub_fakturownia_route_change'));
            return result;
        };
    }

    if (!window.__fchubFakturowniaHistoryWrapped) {
        window.__fchubFakturowniaHistoryWrapped = true;
        wrapHistoryMethod('pushState');
        wrapHistoryMethod('replaceState');
    }

    window.addEventListener('hashchange', watchIntegrationsRoute);
    window.addEventListener('popstate', watchIntegrationsRoute);
    window.addEventListener('fchub_fakturownia_route_change', watchIntegrationsRoute);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', watchIntegrationsRoute);
    } else {
        watchIntegrationsRoute();
    }
})();
