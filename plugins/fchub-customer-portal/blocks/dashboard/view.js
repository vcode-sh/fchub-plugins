import { store, getConfig, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';
import { actions as routerActions } from '@wordpress/interactivity-router';
import { write, checkoutUrl, countryInfo } from './requests.js';
import { clickUrl, ownedUrl, remember, navigatePage, refreshPages, refreshPopstate } from './navigation.js';

const namespace = 'fchub/customer-portal';
const lookups = new WeakMap();
let popstateBound = false;
const assign = url => window.location.assign(url);
const scopedRouter = () => ({ navigate:routerActions.navigate });
function updateAddressFields(form, locale) {
 for (const wrapper of form.querySelectorAll('[data-fcp-field]')) {
  const field = wrapper.getAttribute('data-fcp-field');
  const metadata = locale[field] || {};
  const fixedRequired = wrapper.getAttribute('data-fcp-required') === 'true';
  wrapper.hidden = !fixedRequired && Boolean(metadata.hidden);
  const input = form.elements.namedItem(field);
  if (input) input.required = fixedRequired || Boolean(metadata.required);
  const label = wrapper.querySelector('[data-fcp-label]');
  if (label) label.textContent = metadata.label || label.getAttribute('data-fcp-default-label') || label.textContent;
 }
}

const { actions } = store(namespace, {
 state: {
  get formLocked() {
   const context = getContext();
   return context.busy || context.mustReload;
  },
  get actionDisabled() {
   const context = getContext();
   return context.busy || context.lookupBusy || context.mustReload;
  },
 },
 callbacks: {
  ready() {
   getContext().ready = true;
   remember(window.location.href);
   if (!popstateBound && typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
    popstateBound = true;
    window.addEventListener('popstate', () => {
     refreshPopstate(scopedRouter(), window.location.href, assign).catch(() => {});
    });
   }
  },
 },
 actions: {
  navigate: withSyncEvent(event => {
   const context = getContext();
   const url = clickUrl(event,getElement().ref,getConfig().baseUrl,window.location.href);
   if (!url) return;
   event.preventDefault();
   return actions.loadPage(context,url);
  }),
  search: withSyncEvent(event => {
   const form = getElement().ref;
   let url;
   try {
    url = ownedUrl(form.action,getConfig().baseUrl,window.location.href);
    url.searchParams.delete('fcp_page');
    url.searchParams.set('fcp_search',String(new FormData(form).get('fcp_search') || ''));
   } catch { return; }
   event.preventDefault();
   return actions.loadPage(getContext(),url.href);
  }),
  *loadPage(context,url) {
   if (context.navigationBusy) return;
   context.navigationBusy = true;
   context.navigationError = '';
   try { yield navigatePage(url,scopedRouter(),window.location.href,assign); }
   catch { context.navigationError = 'The account page could not be loaded. Please try again.'; }
   finally { context.navigationBusy = false; }
  },
  submit: withSyncEvent(event => {
   event.preventDefault();
   const context = getContext();
   const form = getElement().ref;
   if (context.busy || context.lookupBusy || context.mustReload) return;
   if (['cancel-auto-renew','address-delete'].includes(context.operation) && (!context.confirmation || !window.confirm(context.confirmation))) return;
   const values = Object.fromEntries(new FormData(form));
   return actions.mutate(context,values,getConfig());
  }),
  *mutate(context,values,config) {
   context.busy = true;
   context.error = '';
   context.success = '';
   try {
    const result = yield write(config,context,values,window.location.href);
    if (!result.ok) {
     context.error = result.message;
     context.mustReload = Boolean(result.uncertain);
     return;
    }
    context.success = result.message;
    if (context.operation === 'initiate-early-payment') {
     try { assign(checkoutUrl(result.payload.checkout_url,context.id,window.location.href)); }
     catch (error) { context.error = error.message; context.mustReload = true; }
     return;
    }
    try { yield refreshPages(scopedRouter(),window.location.href,assign); }
    catch {
     context.mustReload = true;
     context.error = 'Your changes were saved, but the updated account page could not be loaded. Reload this page before making more changes.';
    }
   } catch (error) { context.error = error.message; }
   finally { context.busy = false; }
  },
  countryChange: withSyncEvent(event => {
   const context = getContext();
   const field = getElement().ref;
   const country = field.value;
   if (country === context.country) return;
   const form = field.form;
   const state = form?.elements.namedItem('state');
   if (state) state.value = '';
   state?.list?.replaceChildren();
   context.country = country;
   context.states = [];
   const token = {};
   lookups.set(form,token);
   return actions.loadCountry(context,form,country,token,getConfig());
  }),
  *loadCountry(context,form,country,token,config) {
   context.lookupBusy = true;
   context.lookupError = '';
   try {
    const data = yield countryInfo(config,country,window.location.href);
    if (lookups.get(form) !== token) return;
    context.states = data.states;
    updateAddressFields(form,data.address_locale || {});
    const state = form.elements.namedItem('state');
    if (state?.list) {
     state.list.replaceChildren(...data.states.map(option => {
      const node = form.ownerDocument.createElement('option');
      node.value = option.value;
      node.label = option.name;
      return node;
     }));
    }
    context.stateRequired = Boolean(data.address_locale?.state?.required);
   } catch (error) {
    if (lookups.get(form) === token) context.lookupError = error.message;
   } finally {
    if (lookups.get(form) === token) context.lookupBusy = false;
   }
  },
 },
});
