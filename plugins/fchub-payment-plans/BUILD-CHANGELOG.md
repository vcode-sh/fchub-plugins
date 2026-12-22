# FCHub Payment Plans Build Changelog

This is the build journal for `FCHub - Payment Plans`. It records what was implemented, what was proven, and what went wrong along the way, because future case studies deserve evidence, not heroic fog.

## 2026-04-25 - FluentCart UI Alignment Pass

The first admin app was technically functional and visually miles off. It looked like a separate branded dashboard dropped into WordPress after a long night, while FluentCart uses a much flatter, lighter admin grammar. That mismatch was real in the browser and ugly enough to deserve a proper rewrite rather than another layer of polite excuses.

### What Shipped

- Reworked the app shell from a dark left-rail dashboard into a FluentCart-like light admin frame with:
  - white top navigation;
  - pale grey application canvas;
  - restrained white panels;
  - darker utility buttons;
  - softer borders and table treatment.
- Rebuilt the Product Plan route into a more FluentCart-style operations screen:
  - top toolbar with product load + save actions;
  - left main editing column grouped into commercial setup, money rules, collection/recovery, and customer copy;
  - right sidebar cards for publishing state, preview, and operational summary.
- Tightened the dashboard and list surfaces so they read like admin tooling instead of a marketing microsite pretending to be one.
- Added route metadata and page chrome copy so each route has a clear title and explanation without inventing another navigation concept.

### Proof

- Browser proof against the live playground:
  - `/wp-admin/admin.php?page=fchub-payment-plans#/products`
  - `/wp-admin/admin.php?page=fchub-payment-plans#/`
  - compared directly with FluentCart references:
    - `/wp-admin/admin.php?page=fluent-cart#/settings/store-settings/`
    - `/wp-admin/admin.php?page=fluent-cart#/products/596`
- The live product route now exposes `Commercial setup` and `Publishing` panels, matching the intended FluentCart-like split rather than the previous full-height dark sidebar shell.
- The live dashboard now uses the new top nav and light panel system; browser console logs on the loaded page are clean.
- Frontend gate still passes after the UI rewrite: `npm run check`.

### Corrections

- The previous shell leaned on dark branding, serif headings, oversized icon tiles, and a layout rhythm that belonged nowhere near FluentCart. All of that was removed.
- The redesign was driven from browser evidence, not from vague memory of FluentCart's look. The store-settings and product-edit screens were used as direct reference surfaces before rewriting the CSS and layout.

## 2026-04-25 - Phase 0 Admin Frontend And Translation Wiring

Finished the deferred Phase 0 frontend lane properly instead of leaving the plugin with a polite little PHP fallback form forever. The admin app now exists, builds, loads through WordPress like a real plugin asset, and keeps its translation wiring attached to reality.

### What Shipped

- Vue 3 + TypeScript + Vite + Biome admin app under `frontend/`, using Element Plus and hash-routed views for dashboard, product plans, schedules, diagnostics, and settings.
- REST-backed admin stores and API clients for product-plan loading/saving, schedule listing/detail/recovery actions, and gateway diagnostics.
- Admin shell components for money breakdown, status badges, diagnostics/event views, destructive confirmation, and plan preview so the UI is not just a very expensive empty div.
- Manifest-backed `AdminAssets` loader in PHP, plus `AdminFallbackRenderer`, with built assets enqueued only when the manifest exists.
- `wp-i18n` dependency + `wp_set_script_translations()` + inline boot context for the admin handle, so JavaScript translations are wired through WordPress instead of improvised in a corner.
- Built assets committed to `assets/admin/` after the Vite production build, with the Element Plus import reduced to per-component usage so the shipped bundle stopped pretending it was a whole design system.

### Proof

- Frontend gate: `frontend/npm run check` passes.
- Frontend tests: `4 files, 5 tests` green across API error handling, route state, destructive dialog behaviour, and plan-preview output.
- Frontend build: `assets/admin/assets/main-DIaZLVot.js` and `assets/admin/assets/main-DjJSFXQl.css` generated successfully, with the JS bundle reduced to `464.20 kB` instead of the earlier one-megabyte stunt.
- PHP gate still passes after the frontend bridge landed: `composer check`, `84 tests, 497 assertions`, PHPStan clean, PHPCS clean, Composer audit clean.
- Playground runtime proof with WP-CLI:
  - plugin is active;
  - admin asset handle `fchub-payment-plans-admin` registers;
  - script dependency includes `wp-i18n`;
  - translation domain/path are set to `fchub-payment-plans` and the plugin `languages/` directory;
  - inline boot data is present before the script;
  - admin renderer outputs the Vue shell and does not fall back to the legacy form when built assets exist.
- REST route proof: product config, schedule list/detail, retry/reschedule/cancel/mark-paid/payment-link, schedule diagnostics, and gateway diagnostics routes all register through the current runtime container.
- i18n gate: `wp i18n make-pot ... --ignore-domain` regenerated `languages/fchub-payment-plans.pot` successfully after the new PHP and JS strings landed. The flag matters because the PHP side uses a constant-based text domain.

### Corrections

- The first npm install failed because `@wordpress/i18n` was pinned to a version that does not exist. Fixed by pinning to the actual published `6.17.0`.
- `npm audit` then called out a high-severity Vite advisory on `7.3.1`, so Vite was bumped to `7.3.2` before closing the frontend gate. Security theatre is still theatre.
- Vite initially tried to build `index.html`, which this plugin does not ship. The build now uses `src/main.ts` as the manifest entry, which is the thing WordPress actually enqueues.
- Importing the full Element Plus bundle produced a one-megabyte admin script. Switched to per-component imports and the built output dropped to a sane-enough size.
- WP-CLI is not an admin request and does not have a logged-in manager by default, so the live proof had to set the current user explicitly and call the asset/route services directly. The code was fine; the proof harness was simply not WordPress admin.

### Case Study Notes

- The placeholder PHP form was not wasted work. It let the REST/storage contract settle before the Vue app arrived, which made the frontend a thin operational client instead of a second source of truth.
- Translation-ready JavaScript in WordPress is a four-part contract: `@wordpress/i18n` imports, `wp-i18n` as a script dependency, `wp_set_script_translations()`, and generated extraction artefacts. Miss one and the nice intentions go straight in the bin.
- Asset loading deserves first-class PHP code, not scattered `wp_enqueue_script()` guesses. The manifest loader, translation hook, and inline context are now explicit, testable, and reusable.

## 2026-04-24 - Phase 1 Storage And Config Foundation

Built the first working version of `FCHub - Payment Plans` directly in the playground under `wp-content/plugins/fchub-payment-plans/`, matching the V1 decision to keep development local until the plugin is stable enough to move into the monorepo.

### What Shipped

- Plugin entry file, PHP 8.3 guard, Composer PSR-4 autoload, module bootstrap, service container, i18n text-domain loading, and immediate activation migration hook.
- Composer tooling with PHPCS `4.0.1`, PHPStan `2.1.51`, PHPUnit `13.1.7`, and Composer audit inside `composer check`.
- Custom tables for schedules, attempts, and audit events using `dbDelta`, DB version option `fchub_payment_plans_db_version`, and idempotent activation migration.
- Storage repositories for schedules, attempts, events, and product config, including JSON tolerance, prepared SQL helpers, idempotent schedule insert by deposit order, and FluentCart product-meta integration.
- Domain model for product kind, event schedule, due-date rules, late-purchase policy, capacity policy, variation overrides, config validation, due-date resolution, merchant text fallback, and labels.
- REST endpoints for `GET` and `PUT /wp-json/fchub-payment-plans/v1/products/{product_id}` with stable `{data: ...}` success envelopes and field-level validation errors.
- FluentCart product/global menu links and a deliberately boring fallback admin form. Glamour can wait until the data contract stops changing every five minutes.
- Shared PHPUnit WordPress/FluentCart test harness so storage, domain, REST, and admin tests run together instead of passing separately in private little snow globes.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `37 tests, 147 assertions`.
- Runtime gate: Docker WordPress activates the plugin, stores DB version `1`, and creates the three Phase 1 tables.
- Storage gate: a temporary FluentCart product config saves and reloads through the real repository path, then the smoke artefact is cleaned up.
- Composer audit reports no vulnerability advisories.

### Corrections

- Activation migration registration was originally too late when wired only inside `plugins_loaded`; Docker proved the DB version stayed `missing` after activation. Fixed by registering the activation hook in the plugin entry file and moving migration execution to `Plugin::activate()`.
- The worker slices used separate local WordPress stubs. Full-root PHPUnit exposed those fake worlds fighting each other, so the test suite now uses the shared Phase 1 test harness.
- The REST/admin slice expected `getForProduct()` / `saveForProduct()`, while storage initially exposed `load()` / `save()`. Storage now exposes both repository contracts.
- The FluentCart product config path now uses `Product::query()->find()` rather than a non-existent static `Product::find()`; direct `wp_fct_product_meta` fallback is still available for tests and model-absent environments.
- PHPStan needed `--memory-limit=512M`; the Composer script now carries that instead of relying on local PHP defaults and wishful thinking.

### Case Study Notes

- Parallel agents worked well for splitting storage, domain, and REST/admin, but only after strict file ownership. The merge still needed a real integration pass because isolated stubs hide contract mismatches.
- WordPress activation hooks are not optional ceremony. Register them too late and the plugin activates with no tables, wearing a tiny green badge while doing absolutely nothing useful.
- The first admin UI should prove the data contract, not cosplay as a finished SaaS console. The Vue app can arrive after checkout projection stops moving under its feet.
- The useful proof was not one command. It was PHPUnit, PHPCS, PHPStan, Composer audit, Docker activation, DB table checks, and a real product-config save/reload smoke.

### Next Build Slice

Phase 2 should implement quote and checkout projection:

- cart plan detection;
- quote calculation;
- late-purchase handling;
- checkout validation;
- checkout disclosure fragments;
- gateway subscription capability detection;
- native one-renewal subscription projection;
- manual native payment-link fallback.

## 2026-04-24 - Phase 2 Quote And Checkout Projection

Built the checkout brain before building the pretty admin console. A radical act in WordPress plugin development, apparently.

### What Shipped

- Pure checkout domain layer under `app/Domain/Checkout`: cart item context, cart plan detection, product-plan resolution, quote calculation, projection modes, checkout text snapshots, and cart amount projection.
- FluentCart runtime hook module for checkout projection:
  - `fluent_cart/checkout/before_patch_checkout_data`;
  - `fluent_cart/checkout/after_patch_checkout_data_fragments`;
  - `fluent_cart/checkout/validate_before_process`.
- Gateway capability resolver that asks FluentCart's real gateway instance whether it supports `subscriptions`.
- Automatic checkout projection into a native one-renewal FluentCart subscription with:
  - `payment_type = subscription`;
  - `trial_days` calculated from checkout time to the fixed due date;
  - `times = 1`;
  - `signup_fee = deposit`.
- Manual and fallback checkout projection into deposit-only cart data, with the future balance preserved in `checkout_data.fchub_payment_plan`.
- Localized checkout disclosure and consent snapshots with requested locale, source locale, fallback flag, consent version, and exact displayed text.
- Validation guard for blocked late-purchase policy, unsupported `require_auto` gateways, and lower posted quote tampering.
- WordPress/FluentCart test stubs for gateway capabilities, current cart lookup, locale resolution, and `is_wp_error()`.
- Refreshed `languages/fchub-payment-plans.pot` with the Phase 2 checkout/runtime strings using WP-CLI i18n extraction.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `47 tests, 197 assertions`.
- Runtime smoke: Docker WordPress reports `fchub-payment-plans` active.
- Runtime hook smoke: WP-CLI confirms `fluent_cart/checkout/before_patch_checkout_data` is registered.
- Runtime quote smoke: `450 EUR` checkout resolves to `native_subscription`, `200 EUR` deposit, `250 EUR` balance, and `144` trial days for the September 15, 2026 balance date.
- Runtime gateway smoke: local Stripe gateway reports `subscriptions` support.
- i18n gate: `wp i18n make-pot ... --ignore-domain` generated the updated POT, because constant-based text domains are neat in code and mildly invisible to extraction unless told otherwise.
- File-size correction: `CheckoutProjectionHooks` was split after it hit 295 lines. The final hook class is 226 lines; the runtime context helper owns the WordPress/FluentCart plumbing. One large class was enough theatre for the day.

### Corrections

- The first quote pass used the wrong `ResolvedDueDate` accessor names. Tests caught it immediately, which is less romantic than debugging checkout in a browser and far more useful.
- PHPStan rejected generic service-container `object` returns where typed constructors expected concrete services. `Services` now uses typed resolver helpers instead of shrugging at the container.
- The checkout hook file originally breached the plan's 250-line hard cap. Runtime context extraction brought it back under the limit.
- The long-running parallel agents were not useful enough to merge. The critical implementation continued locally, then the full gate and Docker smoke decided what was true. Glamorous? No. Correct? Yes.

### Case Study Notes

- The important product decision was to keep Phase 2 as projection, not persistence. Checkout now knows the buyer's commercial deal; schedules and balance orders still begin in Phase 3/4.
- `prefer_auto` and `require_auto` must not mean "hope the gateway copes". The code now asks FluentCart's gateway object directly.
- The checkout snapshot is already case-study material: amount math, due-date decision, locale fallback, consent text, gateway capability, and fingerprint in one place.
- The hostile tests matter more than happy-path demos: quantity changes, unsupported gateways, late buyers, and tampered lower quotes are precisely where this plugin would otherwise lie to merchants.

### Next Build Slice

Phase 3 should turn a successful deposit into one idempotent schedule:

- create the draft/pending schedule after checkout;
- write deposit order meta and immutable snapshot;
- link native FluentCart subscription IDs for automatic mode;
- schedule due jobs and reminders;
- define deposit refund/cancel behaviour before the balance due date.

## 2026-04-24 - Phase 3 Deposit Schedule Creation

Turned the successful deposit into an actual payment-plan schedule. This is the point where the checkout promise stops being a pretty fragment and becomes a row with state, dates, money, links, and enough audit trail to be useful when a merchant asks what happened.

### What Shipped

- Deterministic schedule creation from paid deposit orders, with idempotency based on deposit order, checkout fingerprint, product/variation, currency, balance amount, and resolved due date.
- Immutable deposit order metadata for `_fchub_payment_plan_schedule_id`, `_fchub_payment_plan_snapshot`, and `_fchub_payment_plan_order_role=deposit`, while leaving FluentCart's native `order.type` alone.
- Runtime hooks for draft snapshot capture, paid deposit settlement, paid-payment compatibility events, native subscription activation, deposit cancellation, and full deposit refund handling.
- Native subscription linking for automatic-mode deposits, including FluentCart subscription ID, UUID, and status snapshots.
- Action Scheduler due/reminder enqueueing in the `fchub-payment-plans` group, with duplicate scheduling guarded by the Action Scheduler uniqueness contract.
- FluentCart order widget output for linked schedules, so the order screen shows payment-plan status without pretending FluentCart has a new order type.
- Checkout `product_profile` snapshots for plan kind, due-rule source, late-purchase policy, capacity policy, and event context, so schedules do not have to guess from edited product config later.
- WordPress/FluentCart test stubs for order models, subscription models, and Action Scheduler helpers used by the schedule lifecycle tests.
- Refreshed `languages/fchub-payment-plans.pot` with the Phase 3 runtime/order-widget strings.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `57 tests, 318 assertions`.
- PHPCS: clean.
- PHPStan: level 8 clean.
- Composer audit: no vulnerability advisories.
- Targeted schedule-domain proof: `DepositScheduleCreatorTest` covers manual and automatic schedule payloads, event snapshots, and invalid/irrelevant paid orders.
- Targeted hostile integration proof: `DepositScheduleHooksTest` covers one-schedule idempotency, duplicate paid hooks, native subscription linking, order meta snapshot/role writes, and refund/cancel transition to `canceled`.
- Runtime hook smoke in Docker/WP-CLI confirms these hooks are registered:
  - `fluent_cart/order/after_items_calculated`;
  - `fluent_cart/order_paid_done`;
  - `fluent_cart/payments/after_payment_paid`;
  - `fluent_cart/subscription_activated`;
  - `fluent_cart/widgets/single_order`.
- Runtime schedule smoke created a temporary paid-deposit event schedule with `status=pending`, `deposit_amount=20000`, `balance_amount=25000`, `collection_engine=native_payment_link`, and one order widget.
- Runtime cleanup proof returned the temporary schedule and related scheduled-action rows to zero.
- i18n extraction proof: `wp i18n make-pot ... --ignore-domain` regenerated the POT file successfully.

### Corrections

- The three parallel implementation slices had useful pieces but different class names and hook expectations. The final runtime contract now uses `DepositScheduleHooks`, `DepositScheduleCreator`, `ScheduleStatePolicy`, and `ScheduleJobScheduler` consistently.
- The initial hook implementation was too large, so snapshot extraction and order-meta writes moved into `PaymentPlanSnapshotExtractor` and `PaymentPlanOrderMeta`. The hook class is now 245 lines, which is close enough to the cap to deserve side-eye and not enough to deserve another abstraction today.
- `PaymentPlanCheckoutSnapshot` became the compatibility reader for old checkout snapshots, current `product_profile` snapshots, and test fixtures. It is intentionally recorded as Phase 4 refactor debt rather than hidden under the rug like a traditional WordPress inheritance hierarchy.
- The fake integration database did not update rows reliably because it tried to mutate a coalesced copy by reference. That is now fixed, so cancel/refund transition tests prove the stored state rather than a comforting local variable.
- The manual collection engine snapshot now uses `native_payment_link`, matching the schedule table contract and the Phase 4 native balance-order path.
- `ServiceContainer::get()` is now documented as a typed class-string lookup, which lets `Services` stay under the 250-line cap without a zoo of resolver methods.

### Case Study Notes

- Parallel agents were worth using for Phase 3 because the write sets were genuinely separate: schedule domain, hostile integration tests, and order widgets. The merge still needed a contract pass. Distributed speed is not distributed correctness, sadly.
- The snapshot is the product. Once the buyer pays the deposit, edited product settings must not rewrite their due amount, due date, locale text, or collection mode.
- Idempotency has to sit below hook choice. FluentCart can report payment through more than one event surface, and the plugin must treat that as normal runtime weather, not a surprise.
- Order widgets are boring in the best possible way. A tiny native status panel beats a large admin screen that cannot answer whether this exact order has a linked balance schedule.
- Realistic test doubles matter. A fake database that does not mutate rows like the real one will cheerfully certify nonsense with a straight face.

### Next Build Slice

Phase 4 should implement native manual balance orders and payment links:

- create or reuse a real pending FluentCart balance order from the schedule;
- generate the native custom checkout/payment link from the balance order UUID;
- guard expired, canceled, unauthorized, and already-paid links before FluentCart builds a checkout cart;
- mark the schedule paid only after FluentCart records the balance payment;
- prove the `total_paid` due-amount behaviour before relying on the core custom checkout path.

## 2026-04-24 - Phase 4 Native Manual Balance Orders And Payment Links

Built the manual balance path as real FluentCart infrastructure, not a plugin-shaped IOU with a checkout URL glued on. The schedule now creates a native pending order first, then the customer pays through FluentCart's own custom checkout flow.

### What Shipped

- Native balance-order factory that creates or reuses one pending FluentCart `payment` order per schedule and writes the schedule, role, snapshot, and checkout metadata onto the order.
- Native custom payment-link generation from the balance order UUID via FluentCart's custom checkout URL.
- Balance-link guard that rejects canceled, expired, already-paid, unauthorized customer, invalid guest-token, partial-payment, and wrong-amount links before FluentCart builds a checkout cart.
- Balance completion service that marks the schedule `paid` only after the linked FluentCart balance order is paid for the full balance amount.
- Due-schedule runtime hook that creates the balance order, moves the schedule to `manual_required`, sends the payment link when a customer email is available, and records audit events.
- Customer portal endpoint under FluentCart's customer dashboard, listing the current user's schedules and exposing the native balance payment link when payable.
- Payment-link expiry handling in the guard, including transition to `expired`.
- Test stubs for native FluentCart order creation, order items, customers, payment links, and mail interception.
- Refreshed `languages/fchub-payment-plans.pot` with the Phase 4 balance-link and customer-portal strings.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `68 tests, 388 assertions`.
- PHPCS: clean.
- PHPStan: level 8 clean.
- Composer audit: no vulnerability advisories.
- Targeted hostile proof: `NativeBalanceOrderFactoryTest`, `NativeBalancePaymentLinkGuardTest`, `BalanceCompletionServiceTest`, and `CustomerPortalEndpointTest`.
- Runtime hook smoke confirms `fchub_payment_plans/process_due_schedule`, `fluent_cart_action_custom_checkout`, and the FluentCart customer portal `payment-plans` endpoint are registered.
- Runtime end-to-end smoke created a temporary native FluentCart `payment` balance order, sent the native payment link with `wp_mail` intercepted, exposed the link in the customer portal, accepted the owned checkout guard, marked the schedule `paid` only after a simulated FluentCart paid order, linked transaction `98769`, and cleaned temporary schedule/order rows back to zero.
- i18n extraction proof: `wp i18n make-pot ... --ignore-domain` regenerated the POT file successfully. The flag matters because constant text domains otherwise vanish from extraction like a very small, very boring magic trick.

### Corrections

- The first parallel implementation workers went too broad in the hook layer and disagreed with the hostile tests. Final code keeps factory, guard, completion, and hook bridge separate.
- The factory result now carries the actual FluentCart order object plus the native URL, because tests and runtime both need to prove the order exists before the link is handed out.
- The custom checkout guard is intentionally stricter than FluentCart core: it blocks partial payments and stale schedules before core computes outstanding amount. Accounting can have drama elsewhere.
- Customer portal rendering is deliberately plain. It proves the customer-facing access path without pretending the deferred Vue admin app exists.

### Case Study Notes

- The useful parallel split was the hostile test worker. The two implementation workers produced incompatible partials, so the merge strategy became: trust the tests, simplify the implementation, and throw away the ceremony.
- The central product rule held: balance collection is a native FluentCart order and link, not a private payment endpoint.
- The case-study-worthy moment is the proof ladder: red tests first, green PHP gate, real Docker/WP-CLI order creation, intercepted email delivery, customer portal visibility, completion idempotency, and cleanup verification.
- The manual path is now good enough to become the fallback for unsupported subscription gateways in Phase 6, without inventing a tiny payment processor in a WordPress plugin. Which is how civilisation survives another afternoon.

### Next Build Slice

Phase 5 should implement native renewal tracking, reminders, retries, and recovery:

- track FluentCart subscription renewal, cancel, EOT, expiry, and failed-payment events;
- dedupe reminder and overdue jobs;
- add retry planning and schedule locks;
- add admin retry, reschedule, cancel, and mark-paid actions;
- prove automatic renewal cannot race manual fallback into duplicate balance completion.

## 2026-04-24 - Phase 5 Native Renewal Tracking, Reminders, Retries, And Recovery

Built the part where scheduled payments stop pretending the future is well behaved. Phase 5 now tracks native FluentCart renewal proof, retries failures, sends reminders once, and gives admins recovery actions that do not involve editing SQL like it is 2009.

### What Shipped

- Runtime scheduler bridge for due jobs, reminder jobs, and retry jobs using Action Scheduler hooks in the `fchub-payment-plans` group.
- Schedule locks with stale-lock recovery so duplicate jobs do not create duplicate balance orders, duplicate attempts, or duplicate "paid" transitions.
- Reminder and overdue email handling with event-level dedupe and localized WordPress strings.
- Retry planning from the stored checkout snapshot, using `retry_days_after_failure` and `attempt_count`.
- Native FluentCart subscription tracking for renewal, cancel, EOT, expiry, and failing-payment events.
- Native renewal order classification with `_fchub_payment_plan_order_role=renewal_balance`, while FluentCart keeps the real order type as `renewal`.
- Admin REST recovery actions for retry, reschedule, cancel, mark paid, and native payment-link preparation.
- Diagnostics output that explains the next operational action and redacts tokens, secrets, raw gateway payloads, signatures, keys, and script-shaped junk.
- Refreshed `languages/fchub-payment-plans.pot` with Phase 5 runtime, recovery, diagnostics, and email strings.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `76 tests, 451 assertions`.
- PHPCS: clean.
- PHPStan: level 8 clean.
- Composer audit: no vulnerability advisories.
- Runtime hook smoke confirms:
  - `fchub_payment_plans/process_due_schedule`;
  - `fchub_payment_plans/send_reminder`;
  - `fchub_payment_plans/process_retry`;
  - `fluent_cart/subscription_renewed`;
  - `fluent_cart/subscription_canceled`;
  - `fluent_cart/subscription_eot`;
  - `fluent_cart/subscription_expired_validity`;
  - `fluent_cart/payments/subscription_failing`.
- Runtime REST smoke confirms schedule list/detail/retry/diagnostics routes are registered under `/wp-json/fchub-payment-plans/v1`.
- i18n extraction proof: `wp i18n make-pot wp-content/plugins/fchub-payment-plans wp-content/plugins/fchub-payment-plans/languages/fchub-payment-plans.pot --ignore-domain` succeeds.

### Corrections

- The parallel worker drafts were useful as pressure tests but too divergent to merge directly. The final code keeps the accepted contract small: `ScheduleRuntimeHooks`, `DueScheduleProcessor`, `NativeRenewalTracker`, `ScheduleRecoveryService`, and `ScheduleDiagnostics`.
- Manual fallback is now explicit. A failed automatic subscription can retry and fall back to the native FluentCart payment-link path, but `require_auto` does not silently become manual because that would be a lovely way to lie to a merchant.
- Native renewal payment is not inferred from "a renewal event happened". The renewal order must be paid for at least the schedule balance before the schedule becomes `paid`.
- Duplicate renewal callbacks, duplicate reminders, duplicate due jobs, and terminal schedule recovery attempts are covered by tests. Runtime optimism has been asked to leave the building.
- Redaction became a first-class support helper after diagnostics started handling gateway-ish context. Future case study headline: "Do not put secrets in your helpful admin panel, absolute visionary."

### Case Study Notes

- Parallel agents helped expose competing designs quickly, but the useful implementation still needed one integration owner. Distributed typing is easy; distributed correctness remains rude.
- The most important product rule survived Phase 5: automatic collection rides FluentCart subscriptions and renewals. The plugin tracks and recovers; it does not become a payment gateway in a trench coat.
- The proof ladder matters: hostile PHPUnit tests, full PHP gate, Docker/WP-CLI hook proof, REST route proof, and POT extraction. One green command would have been adorable and insufficient.
- Admin recovery is not a side quest. Payment automation fails in boring ways, and boring operational buttons beat a dramatic database console every time.

### Next Build Slice

Phase 6 should prove the gateway matrix:

- run at least one automatic subscription-capable gateway through the playground;
- prove Redsys only through its FluentCart subscription support;
- prove unsupported gateways fall back in `prefer_auto`;
- prove unsupported gateways block in `require_auto`;
- keep manual fallback green while the automatic path gets its public audition.

## 2026-04-25 - Phase 6 Gateway Matrix Proof

Built the gateway proof layer without turning Payment Plans into a gateway plugin. The plugin now shows how every registered FluentCart gateway behaves for payment plans, then lets FluentCart's `subscriptions` capability decide whether automatic collection is allowed. Revolutionary stuff: asking the payment system what it supports.

### What Shipped

- Gateway capability matrix domain service that enumerates FluentCart's runtime `GatewayManager`, reports slug, title, enabled state, `subscriptions` support, collection behaviour, and last local proof result by payment method.
- Admin REST diagnostic endpoint: `GET /wp-json/fchub-payment-plans/v1/diagnostics/gateways`.
- Schedule repository lookup for the latest proof row by payment method, so diagnostics can show whether a gateway last produced automatic paid proof, manual fallback readiness, recovery need, or no proof yet.
- Runtime route registration for the gateway diagnostics endpoint behind the existing admin REST permission boundary.
- Focused gateway tests for subscription-capable automatic projection, unsupported `prefer_auto` fallback, unsupported `require_auto` blocking, and a Redsys-like gateway with private recurring-looking methods that still does not unlock automatic collection unless FluentCart reports `has('subscriptions')`.
- Renewal recovery tests for exhausted failed native renewals: fallback to manual when allowed, and stay failed when `require_auto` forbids fallback.
- Refreshed POT file with the new diagnostics route string.

### Proof

- Full PHP gate: `composer check` passes.
- Unit/integration tests: `82 tests, 491 assertions`.
- PHPCS: clean.
- PHPStan: level 8 clean.
- Composer audit: no vulnerability advisories.
- Targeted gateway/recovery proof: `./vendor/bin/phpunit tests/Integration/AutomaticCollection tests/Integration/Http/ScheduleRecoveryHttpTest.php` passes with `11 tests, 78 assertions`.
- Manual fallback regression proof: `./vendor/bin/phpunit tests/Integration/Balance` passes with `11 tests, 70 assertions`.
- REST route smoke: unauthenticated `curl http://localhost:9081/wp-json/fchub-payment-plans/v1/diagnostics/gateways` returns HTTP `401` with `fchub_payment_plans_forbidden`, proving the route exists and is permission-protected.
- Gateway matrix smoke: WP-CLI `GatewayCapabilityMatrix::rows('require_auto')` lists the current registered gateways. Enabled rows are `offline_payment` and `redsys`; both report `subscriptions_support=true` and `require_auto -> fluentcart_subscription` in this playground.
- Redsys boundary smoke: `GatewayManager::getInstance('redsys')` returns `FChubRedsys\Gateway\RedsysGateway`; `has('subscriptions')` returns `yes`.
- Quote smoke: `redsys` resolves to `native_subscription`, `20000` deposit, `25000` balance, and `144` trial days; unsupported `square` resolves to `manual_payment_link` in `prefer_auto`; unsupported `square` resolves to `blocked` with `automatic_collection_unsupported_gateway` in `require_auto`.
- i18n extraction proof: `wp i18n make-pot wp-content/plugins/fchub-payment-plans wp-content/plugins/fchub-payment-plans/languages/fchub-payment-plans.pot --ignore-domain` succeeds.

### Corrections

- The matrix uses FluentCart's runtime registry, not DB settings alone. The playground has active-looking payment settings for gateways that are not actually registered at runtime, because WordPress remains committed to performance art.
- Diagnostics include disabled registered gateways too, with explicit behaviour `disabled`, so operators can see why a gateway is not eligible instead of guessing from a blank list.
- Redsys gets no special Payment Plans adapter. It works because its FluentCart gateway reports `subscriptions`; if that flips off, Payment Plans falls back or blocks using the same rules as every other gateway.
- The route is intentionally admin-protected, so HTTP smoke proves the permission boundary while WP-CLI proves the matrix payload.

### Case Study Notes

- Phase 6 is a contract proof, not a fake bank transaction. Local/runtime proof shows the gateway matrix, quote decisions, fallback rules, and Redsys capability boundary. A real hosted provider renewal still needs a separate external smoke.
- The most useful test is the Redsys-like bait test: a gateway can have private recurring-looking methods and Payment Plans still refuses to use them. Only FluentCart `has('subscriptions')` unlocks automatic collection.
- Gateway diagnostics need to show disabled and unsupported states. "Nothing here" is not an operational answer; it is an invitation to open the database and start ruining the afternoon.

### Next Build Slice

Phase 7 can migrate the plugin to the monorepo only after the owner accepts that Phase 6 is local/runtime proven, not live-bank proven. If live provider proof is required first, run that against `redsys` before moving source of truth.
