// Registered after the classic bridge facade, before native Vue Router construction; priorities retain filter order.
export const extension = `
window.handoffProbe = {guards: [], applications: 0};
wp.hooks.addFilter('fluent_cart/customer_portal/routes', 'handoff/test-extension', (routes, {vue}) => {
 const probe = window.handoffProbe;
 probe.applications++;
 probe.vueVersion = vue.version;
 probe.original = routes;
 const subscription = routes.find(route => route.name === 'view_subscription');
 subscription.component.mixins = [...(subscription.component.mixins || []), {
  mounted() { window.handoffRouter = this.$router; }
 }];
 const subscriptions = routes.find(route => route.name === 'subscriptions');
 const log = value => { probe.guards.push(value); sessionStorage.setItem('handoff-guards', JSON.stringify(probe.guards)); };
 const sync = to => { log('sync'); if (to.query.guard === 'abort') return false; };
 const asyncGuard = async to => { await Promise.resolve(); log('async');
  if (to.query.guard === 'redirect') return '/handoff-addon'; };
 const nextGuard = (to, from, next) => { log('next'); next(); };
 subscriptions.beforeEnter = [sync, asyncGuard, nextGuard];
 probe.existing = subscriptions.beforeEnter;
 routes.push({path:'/handoff-addon', name:'handoff-addon', meta:{handoff:'preserved'},
  beforeEnter: () => { log('extension'); },
  component: {setup() { return () => vue.h('p', {id:'handoff-addon'}, 'Actual extension route'); }}
 });
 return routes;
}, 1);
wp.hooks.addFilter('fluent_cart/customer_portal/routes', 'handoff/test-observer', routes => {
 const probe = window.handoffProbe;
 probe.bridgeRegistered = wp.hooks.hasFilter('fluent_cart/customer_portal/routes', 'fchub/customer-portal');
 if (Array.isArray(routes)) {
  const current = routes.find(route => route.name === 'subscriptions');
  probe.guardComposition = probe.existing.every((guard, index) => current.beforeEnter[index] === guard)
   && current.beforeEnter.length === probe.existing.length + 1;
  probe.untouched = ['reviews', 'manage_license', 'handoff-addon'].every(name =>
   routes.find(route => route.name === name) === probe.original.find(route => route.name === name));
  const profile = routes.find(route => route.name === 'profile');
  probe.profileComponentPreserved = profile.component === probe.original.find(route => route.name === 'profile').component;
 }
 return routes;
}, 200);
`;
