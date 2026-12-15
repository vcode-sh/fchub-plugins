import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';

const baseUrl = 'https://shop.test/nested/account/';
const source = new URL('../../blocks/dashboard/fluentcart-bridge.js', import.meta.url);
const legacyHook = 'fluent_cart/customer_portal/routes';
const aliasHook = 'fchub.customer_portal.routes';
function validatingHooks() {
 const filters = [], calls = [], rejected = [], registered = new Map(), counts = new Map();
 const service = {};
 const methods = {
  addFilter(name, namespace, callback, priority = 10) {
   filters.push([name, namespace, callback, priority]);
   registered.set(name, [...registered.get(name) || [], {namespace, callback, priority}].sort((a,b) => a.priority - b.priority));
  },
  removeFilter(name, namespace) { registered.set(name, (registered.get(name) || []).filter(row => row.namespace !== namespace)); },
  removeAllFilters(name) { registered.delete(name); },
  hasFilter(name, namespace) { return (registered.get(name) || []).some(row => namespace === undefined || row.namespace === namespace); },
  didFilter(name) { return counts.get(name) || 0; },
  applyFilters(name, value, ...args) {
   counts.set(name, (counts.get(name) || 0) + 1);
   return (registered.get(name) || []).reduce((result, row) => row.callback(result, ...args), value);
  },
  async applyFiltersAsync(name, value, ...args) {
   counts.set(name, (counts.get(name) || 0) + 1);
   for (const row of registered.get(name) || []) value = await row.callback(value, ...args);
   return value;
  },
  doAction:() => 'action', createHooks:() => 'independent hooks',
 };
 for (const [method, implementation] of Object.entries(methods)) {
  const callback = function (...args) {
   calls.push({method, args, receiver:this});
   if (method !== 'createHooks' && !/^[A-Za-z0-9_.-]+$/.test(args[0])) { rejected.push(args[0]); return; }
   return implementation(...args);
  };
  Object.defineProperty(service, method, {enumerable:true, get:() => callback});
 }
 return {service, filters, calls, rejected};
}
function load(config = {}, entry = baseUrl + 'reviews', hooks = true) {
 const assigned = [], boundary = hooks === true ? validatingHooks() : hooks;
 const filters = boundary?.filters || [];
 const wp = boundary ? {hooks:boundary.service} : undefined;
 const location = {href:entry, assign:destination => assigned.push(destination)};
 const window = {location, fchubCustomerPortalBridge:{baseUrl, licensesEnabled:true, profileHasSections:false, customEndpoints:[], ...config}};
 runInNewContext(readFileSync(source, 'utf8'), {window, URL, wp});
 return {assigned, filters, location, wp, boundary, filter:filters[0]?.[2]};
}
const entering = {matched:[{}]};
function destination(path, query = {}, suffix = '') { return {path, fullPath:path + suffix, query}; }
function guard(bridge, record) { return bridge.filter([record])[0].beforeEnter.at(-1); }

test('appends a final full-page guard without changing the original guard or record', () => {
 const bridge = load();
 const originalGuard = () => true;
 const record = Object.freeze({name:'subscriptions', path:'/subscriptions', beforeEnter:originalGuard});
 const filtered = bridge.filter([record]);
 assert.equal(bridge.filters[0][0], aliasHook);
 assert.equal(bridge.filters[0][1], 'fchub/customer-portal');
 assert.equal(bridge.filters[0][3], 100);
 assert.notEqual(filtered[0], record);
 assert.equal(record.beforeEnter, originalGuard);
 assert.equal(filtered[0].beforeEnter[0], originalGuard);
 assert.equal(filtered[0].beforeEnter.at(-1)(destination('/subscriptions', {}, '?fcp_page=2#next'), entering), false);
 assert.deepEqual(bridge.assigned, [baseUrl + 'subscriptions?fcp_page=2#next']);
});

test('selects exact known name and declared path pairs, including relative children', () => {
 const bridge = load();
 const component = Object.freeze({render:() => null});
 const meta = Object.freeze({active_menu:'purchase-history'});
 const props = () => ({order:true});
 const child = Object.freeze({name:'view_order', path:':order_id', component, meta, props, alias:'/old-order'});
 const nativeChild = Object.freeze({name:'addon', path:'extra', component});
 const parent = Object.freeze({path:'/order', children:Object.freeze([child, nativeChild])});
 const native = Object.freeze({name:'reviews', path:'/reviews', beforeEnter:() => ({path:'/'})});
 const records = Object.freeze([parent, native]);
 const filtered = bridge.filter(records);
 assert.notEqual(filtered, records);
 assert.notEqual(filtered[0], parent);
 assert.equal(filtered[0].beforeEnter, undefined);
 assert.equal(filtered[0].children[0].component, component);
 assert.equal(filtered[0].children[0].meta, meta);
 assert.equal(filtered[0].children[0].props, props);
 assert.equal(filtered[0].children[0].alias, '/old-order');
 assert.equal(child.beforeEnter, undefined);
 assert.equal(filtered[0].children[1], nativeChild);
 assert.equal(filtered[1], native);
 assert.equal(filtered[0].children[0].beforeEnter[0](destination('/order/order-42_A'), entering), false);

 for (const [name, path, target] of [
  ['dashboard', '/', '/'], ['purchase-history', '/purchase-history', '/purchase-history'],
  ['view_order', '/order/:order_id', '/order/42'], ['subscriptions', '/subscriptions', '/subscriptions'],
  ['view_subscription', '/subscription/:subscription_uuid', '/subscription/sub-42'],
  ['downloads', '/downloads', '/downloads'], ['licenses', '/licenses', '/licenses'], ['profile', '/profile', '/profile'],
 ]) assert.equal(guard(bridge, {name, path})(destination(target), entering), false, name);

 const absolute = {path:'/other', children:[{name:'downloads', path:'/downloads'}]};
 assert.equal(bridge.filter([absolute])[0].children[0].beforeEnter.length, 1);
 for (const record of [
  {name:'subscriptions', path:'/addon'}, {name:'addon', path:'/subscriptions'},
  {name:'view_order', path:'/order/:different'}, {name:'manage_license', path:'/licenses/:license_key/view'},
  {name:'reviews', path:'/reviews'}, {name:'subscriptions', path:'/subscriptions/:extra'},
  {path:'/group', children:[{name:'subscriptions', path:'subscriptions'}]},
 ]) { const input = [record]; assert.equal(bridge.filter(input), input); }
});

test('preserves untouched route tables and non-array filter output', () => {
 const bridge = load();
 for (const value of [undefined, null, false, 'replacement', {}, []]) assert.equal(bridge.filter(value), value);
 const native = [{name:'reviews', path:'/reviews'}, {name:'addon', path:'/addon'}];
 assert.equal(bridge.filter(native), native);
});

test('retains guard arrays and all original function identities and arities', () => {
 const bridge = load();
 const abort = () => false;
 const redirect = () => ({path:'/reviews'});
 const asynchronous = async () => false;
 const callback = (to, from, next) => next(false);
 const original = Object.freeze([abort, redirect, asynchronous, callback]);
 const result = bridge.filter([{name:'downloads', path:'/downloads', beforeEnter:original}])[0];
 assert.notEqual(result.beforeEnter, original);
 assert.equal(result.beforeEnter.length, 5);
 for (let index = 0; index < original.length; index++) assert.equal(result.beforeEnter[index], original[index]);
 assert.equal(result.beforeEnter[3].length, 3);
 assert.equal(result.beforeEnter.at(-1).length, 2);
 assert.equal(bridge.assigned.length, 0);
});

test('leaves managed, custom, disabled and sectioned destinations native', () => {
 const bridge = load({licensesEnabled:false, profileHasSections:true, customEndpoints:['order', 'subscription', 'subscriptions', 'licenses']});
 for (const [record, to] of [
  [{name:'view_order', path:'/order/:order_id'}, destination('/order/42')],
  [{name:'view_subscription', path:'/subscription/:subscription_uuid'}, destination('/subscription/abc')],
  [{name:'licenses', path:'/licenses'}, destination('/licenses')],
  [{name:'profile', path:'/profile'}, destination('/profile')],
 ]) assert.equal(guard(bridge, record)(to, entering), undefined);
 assert.equal(guard(bridge, {name:'subscriptions', path:'/subscriptions'})(destination('/subscriptions'), entering), false);
 const ordinary = load();
 const subscriptionGuard = guard(ordinary, {name:'view_subscription', path:'/subscription/:subscription_uuid'});
 assert.equal(subscriptionGuard(destination('/subscription/abc', {fcp:'manage'}, '?fcp=manage#payment'), entering), undefined);
 assert.equal(subscriptionGuard(destination('/subscription/abc', {fcp:'other'}, '?fcp=other'), entering), false);
 assert.deepEqual(ordinary.assigned, [baseUrl + 'subscription/abc?fcp=other']);
});

test('rejects invalid IDs and destinations outside the selected owned route', () => {
 const bridge = load();
 const order = guard(bridge, {name:'view_order', path:'/order/:order_id'});
 for (const path of ['/order/', '/order/a.b', '/order/%2F', '/order/a/b', '/order/é', '/order/a%20b', '/subscription/abc']) {
  assert.equal(order(destination(path), entering), undefined, path);
 }
 assert.equal(order(destination('/order/AZaz09_-'), entering), false);
 const subscriptions = guard(bridge, {name:'subscriptions', path:'/subscriptions'});
 for (const fullPath of ['https://evil.test/subscriptions', '//evil.test/subscriptions', '/../../outside', '/subscriptions-other', '/subscriptions\\evil']) {
  assert.equal(subscriptions({path:'/subscriptions', fullPath, query:{}}, entering), undefined, fullPath);
 }
 assert.deepEqual(bridge.assigned, [baseUrl + 'order/AZaz09_-']);
});

test('validates the same-origin base once, retaining the nested base boundary', () => {
 for (const invalid of ['https://evil.test/account/', 'https://user@shop.test/account/', 'javascript:alert(1)', 'not a URL', baseUrl + '?mode=bad', baseUrl + '#bad']) {
  const bridge = load({baseUrl:invalid});
  assert.equal(bridge.filters.length, 0, invalid);
 }
 assert.equal(load({}, baseUrl, false).filters.length, 0);
 for (const base of [baseUrl, baseUrl.slice(0, -1), 'https://shop.test/']) {
  const bridge = load({baseUrl:base});
  assert.equal(guard(bridge, {name:'downloads', path:'/downloads'})(destination('/downloads', {}, '?q=a%20b#file'), entering), false);
  assert.equal(bridge.assigned[0], base.replace(/\/$/, '') + '/downloads?q=a%20b#file');
 }
});

test('exempts only the exact captured native entry, including duplicate management query keys', () => {
 const entry = baseUrl + 'subscription/sub-42?fcp=ordinary&fcp=manage#payment';
 const bridge = load({}, entry);
 const subscription = guard(bridge, {name:'view_subscription', path:'/subscription/:subscription_uuid'});
 const to = destination('/subscription/sub-42', {fcp:['ordinary', 'manage']}, '?fcp=ordinary&fcp=manage#payment');
 assert.equal(subscription(to, {matched:[]}), undefined);
 bridge.location.href = baseUrl + 'other';
 assert.equal(subscription(to, {matched:[]}), undefined);
 assert.equal(subscription(to, entering), false);
 const dashboard = guard(bridge, {name:'dashboard', path:'/'});
 assert.equal(dashboard(destination('/'), {matched:[]}), false);
 assert.deepEqual(bridge.assigned, [entry, baseUrl]);
});

test('does not carry entry query flags into an order exit', () => {
 const bridge = load({}, baseUrl + 'subscription/sub-42?fcp=manage');
 const order = guard(bridge, {name:'view_order', path:'/order/:order_id'});
 assert.equal(order(destination('/order/order-42', {}, '?fcp_page=2#details'), entering), false);
 assert.deepEqual(bridge.assigned, [baseUrl + 'order/order-42?fcp_page=2#details']);
});

test('aliases the legacy public filter APIs while retaining read-only hook exports', () => {
 const bridge = load(), hooks = bridge.wp.hooks, original = bridge.boundary.service;
 assert.notEqual(hooks, original);
 assert.deepEqual(Object.keys(hooks).sort(), Object.keys(original).sort());
 assert.equal(Object.getOwnPropertyDescriptor(original, 'addFilter').set, undefined);
 assert.equal(hooks.createHooks, original.createHooks);
 assert.equal(hooks.doAction, original.doAction);
 assert.equal(hooks.hasFilter(legacyHook, 'fchub/customer-portal'), true);
 const context = {vue:{}};
 const input = [{name:'downloads', path:'/downloads'}];
 let supplied;
 hooks.addFilter(legacyHook, 'addon/routes', (value, ctx) => { supplied = ctx; return value; });
 const filtered = hooks.applyFilters(legacyHook, input, context);
 assert.equal(supplied, context);
 assert.equal(filtered[0].beforeEnter.at(-1)(destination('/downloads'), entering), false);
 assert.equal(hooks.didFilter(legacyHook), 1);
 assert.equal(hooks.hasFilter(aliasHook, 'addon/routes'), true);
 hooks.removeFilter(legacyHook, 'addon/routes');
 assert.equal(hooks.hasFilter(legacyHook, 'addon/routes'), false);
 hooks.removeAllFilters(legacyHook);
 assert.equal(hooks.hasFilter(legacyHook), false);
 assert.equal(hooks.applyFilters(legacyHook, input), input);
 assert.deepEqual(bridge.boundary.rejected, []);
});

test('forwards other hook names and arguments to the original service without changing results', () => {
 const bridge = load(), hooks = bridge.wp.hooks, original = bridge.boundary.service;
 const value = {}, context = {}, callback = (result, ctx) => { assert.equal(ctx, context); return result; };
 hooks.addFilter('other.route', 'addon/other', callback, 23);
 assert.equal(hooks.applyFilters('other.route', value, context), value);
 hooks.addFilter(legacyHook + '/other', 'addon/invalid', callback);
 assert.deepEqual(bridge.boundary.rejected, [legacyHook + '/other']);
 const calls = bridge.boundary.calls.filter(call => call.args[0] === 'other.route');
 assert.deepEqual(calls[0].args, ['other.route', 'addon/other', callback, 23]);
 assert.deepEqual(calls[1].args, ['other.route', value, context]);
 for (const call of calls) assert.equal(call.receiver, original);
 const invalidConfig = load({baseUrl:'https://evil.test/'}, baseUrl, validatingHooks());
 assert.equal(invalidConfig.wp.hooks, invalidConfig.boundary.service);
});

test('preserves async public filtering and later non-array replacements', async () => {
 const bridge = load(), hooks = bridge.wp.hooks;
 const context = {}, replacement = {nativeFallback:true};
 hooks.addFilter(legacyHook, 'addon/async', async (value, ctx) => { assert.equal(ctx, context); return replacement; }, 120);
 assert.equal(await hooks.applyFiltersAsync(legacyHook, [], context), replacement);
 assert.equal(hooks.didFilter(legacyHook), 1);
 hooks.removeFilter(legacyHook, 'addon/async');
 hooks.addFilter(legacyHook, 'addon/replacement', () => replacement, 120);
 assert.equal(hooks.applyFilters(legacyHook, []), replacement);
 hooks.removeFilter(legacyHook, 'addon/replacement');
 assert.equal(hooks.applyFilters(legacyHook, replacement), replacement);
});
