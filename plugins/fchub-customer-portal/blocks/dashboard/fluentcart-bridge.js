(() => {
 const config = window.fchubCustomerPortalBridge;
 if (!config || typeof config.baseUrl !== 'string' || typeof config.licensesEnabled !== 'boolean'
  || typeof config.profileHasSections !== 'boolean' || !Array.isArray(config.customEndpoints)
  || config.customEndpoints.some(endpoint => typeof endpoint !== 'string')
  || typeof wp === 'undefined' || typeof wp.hooks?.addFilter !== 'function') return;

 let base, entry;
 try {
  entry = new URL(window.location.href);
  base = new URL(config.baseUrl);
 } catch { return; }
 if (base.origin !== entry.origin || !/^https?:$/.test(base.protocol)
  || base.username || base.password || base.search || base.hash) return;
 // WordPress rejects the legacy hook's slashes; retain its public API through one valid alias.
 const hooks = wp.hooks, facade = {...hooks};
 for (const method of ['addFilter', 'removeFilter', 'removeAllFilters', 'hasFilter', 'didFilter', 'applyFilters', 'applyFiltersAsync']) {
  facade[method] = (name, ...args) => hooks[method](
   name === 'fluent_cart/customer_portal/routes' ? 'fchub.customer_portal.routes' : name, ...args);
 }
 wp.hooks = facade;
 base.pathname = base.pathname.replace(/\/+$/, '') + '/';
 const initialUrl = entry.href;
 const customEndpoints = new Set(config.customEndpoints);
 const licensesEnabled = config.licensesEnabled;
 const profileHasSections = config.profileHasSections;
 const paths = {
  dashboard:'/', 'purchase-history':'/purchase-history', view_order:'/order/:order_id',
  subscriptions:'/subscriptions', view_subscription:'/subscription/:subscription_uuid',
  downloads:'/downloads', licenses:'/licenses', profile:'/profile',
 };

 function owned(name, to) {
  const path = '/' + to.path.split('/').filter(Boolean).join('/');
  if (name === 'view_order') return !customEndpoints.has('order') && /^\/order\/[A-Za-z0-9_-]+$/.test(path);
  if (name === 'view_subscription') return !customEndpoints.has('subscription')
   && /^\/subscription\/[A-Za-z0-9_-]+$/.test(path) && to.query?.fcp !== 'manage';
  if (name === 'licenses' && !licensesEnabled) return false;
  if (name === 'profile' && profileHasSections) return false;
  return path === paths[name];
 }

 function exitGuard(name) {
  // Existing guards run first; Vue owns their abort, redirect, async and next semantics.
  return function (to, from) {
   if (!owned(name, to) || typeof to.fullPath !== 'string'
    || to.fullPath.split(/[?#]/, 1)[0] !== to.path || !to.path.startsWith('/') || to.path.includes('\\')) return;
   const destination = new URL(base.href + to.fullPath.slice(1));
   if (destination.origin !== base.origin || !destination.pathname.startsWith(base.pathname)) return;
   if (from.matched.length === 0 && destination.href === initialUrl) return;
   window.location.assign(destination.href);
   return false;
  };
 }

 function bridgeRoutes(routes, parentPath = '') {
  if (!Array.isArray(routes)) return routes;
  let changed = false;
  const result = routes.map(record => {
   const path = record.path?.startsWith('/') ? record.path : parentPath.replace(/\/$/, '') + '/' + (record.path || '');
   const children = bridgeRoutes(record.children, path);
   let next = record;
   if (children !== record.children) next = {...next, children};
   if (Object.hasOwn(paths, record.name) && paths[record.name] === path) {
    const guards = record.beforeEnter === undefined ? []
     : Array.isArray(record.beforeEnter) ? record.beforeEnter : [record.beforeEnter];
    next = {...next, beforeEnter:[...guards, exitGuard(record.name)]};
   }
   if (next !== record) changed = true;
   return next;
  });
  return changed ? result : routes;
 }

 wp.hooks.addFilter('fluent_cart/customer_portal/routes', 'fchub/customer-portal', routes => bridgeRoutes(routes), 100);
})();
