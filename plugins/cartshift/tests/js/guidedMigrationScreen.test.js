import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { ref } from 'vue';

const { apiMock } = vi.hoisted(() => ({ apiMock: vi.fn() }));

vi.mock('@/composables/useApi.js', () => ({ useApi: () => ({ api: apiMock }) }));

const { default: GuidedMigrationScreen } = await import('@/components/GuidedMigrationScreen.vue');

function mountScreen(options = {}) {
  return mount(GuidedMigrationScreen, {
    ...options,
    global: { provide: { config: {}, theme: { themeMode: ref('light'), changeTheme: vi.fn() } } },
  });
}

/**
 * The shape `GuidedMigrationController::status()` really returns.
 *
 * `wc_subscriptions` is severity `pass` with `active: false` when the add-on is
 * absent — the product rule in its actual serialised form. A fixture that made
 * it `fail` would let the screen pass a test it should not.
 */
function status(overrides = {}) {
  return {
    guided_available: true,
    initialised: true,
    preflight: {
      ready: true,
      checks: {
        woocommerce: { label: 'WooCommerce', severity: 'pass', message: 'WooCommerce 11.0.1 is active.' },
        order_storage: { label: 'Order Storage (HPOS)', severity: 'pass', message: 'HPOS is enabled.' },
        wc_subscriptions: {
          label: 'WooCommerce Subscriptions',
          severity: 'pass',
          message: 'WC Subscriptions not detected. Subscription migration will be skipped.',
        },
      },
    },
    subscriptions: { available: false },
    setup: {
      complete: true,
      missing: [],
      cutover: {
        available: true,
        message: 'CartShift will stage the new records safely, verify them, then activate the FluentCart store after your review.',
      },
    },
    plan: [
      { label: 'Check source compatibility', completed: false },
      { label: 'Prepare target records', completed: false },
    ],
    plan_blocked: null,
    plan_message: null,
    run: null,
    ...overrides,
  };
}

function serve(payload) {
  let startIndex = 0;
  apiMock.mockImplementation(async (method, endpoint) => {
    if (method === 'GET' && endpoint.startsWith('migration/status')) {
      return payload;
    }
    if (method === 'POST' && endpoint === 'migration/initialise') {
      if (payload.initialiseError) throw new Error('setup failed');
      return { initialised: true };
    }
    if (method === 'POST' && endpoint === 'migration/decisions') {
      return payload.acceptResult || {
        accepted: 27,
        run: { phase: 'completed', completed_steps: 12, total_steps: 12, last_step: 'Finish the migration' },
      };
    }
    if (method === 'POST' && endpoint === 'migration/start') {
      if (payload.startResults) return payload.startResults[startIndex++];
      return (
        payload.startResult || {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'Review migration decisions',
          review: { blockers: [], items: [], proposal_counts: {} },
        }
      );
    }
    if (method === 'POST' && endpoint === 'migration/cancel') {
      return { phase: 'cancelled', completed_steps: 3, total_steps: 12, last_step: 'propose-decisions' };
    }
    if (method === 'POST' && endpoint === 'migration/rollback') {
      return { phase: 'rolled_back', completed_steps: 7, total_steps: 12, last_step: 'rollback' };
    }
    throw new Error(`Unexpected request: ${method} ${endpoint}`);
  });
}

// Block body, not an arrow returning the mock. `beforeEach(() => x.mockReset())`
// hands Vitest the mock as a return value and the implementation installed by
// `serve()` afterwards never took effect — every test failed with a request
// carrying no arguments at all.
beforeEach(() => {
  apiMock.mockReset();
});

describe('GuidedMigrationScreen', () => {
  it('keeps each journey label together so the connector begins after its copy', async () => {
    serve(status());
    const wrapper = mountScreen();
    await flushPromises();

    const steps = wrapper.findAll('.cartshift-journey li');

    expect(steps).toHaveLength(3);
    expect(steps[0].find('.cartshift-step-copy').text()).toBe('CheckStore readiness');
    expect(steps[1].find('.cartshift-step-copy').text()).toBe('ReviewYour choices');
    expect(steps[2].find('.cartshift-step-copy').text()).toBe('MoveSafe migration');
  });

  it('asks for the shop once on mount, without the expensive audit', async () => {
    serve(status());
    mountScreen();
    await flushPromises();

    expect(apiMock.mock.calls).toEqual([['GET', 'migration/status']]);
  });

  /**
   * The rule the whole workstream exists for. A shop without the optional add-on
   * is a shop that migrates everything else.
   */
  it('treats a missing WooCommerce Subscriptions as skipped, never as blocked', async () => {
    serve(status());
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="wcs-skipped"]').exists()).toBe(true);
    expect(wrapper.find('[data-test="preflight-ready"]').exists()).toBe(true);
    expect(wrapper.find('[data-test="preflight-blocked"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('cannot migrate');
  });

  it('still reports a genuine blocker', async () => {
    serve(
      status({
        preflight: {
          ready: false,
          checks: {
            order_storage: { label: 'Order Storage (HPOS)', severity: 'fail', message: 'HPOS is off.' },
            wc_subscriptions: { label: 'WooCommerce Subscriptions', severity: 'pass', active: false, message: 'Skipped.' },
          },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="preflight-blocked"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('HPOS is off.');
  });

  it('keeps non-blocking loss warnings visible without adding another primary action', async () => {
    const payload = status();
    payload.preflight.checks.product_types = {
      label: 'Unsupported product types',
      severity: 'warn',
      message: '41 orders contain product types that need review.',
    };
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="preflight-warnings"]').text()).toContain('41 orders');
    expect(wrapper.find('[data-test="preflight-warnings"]').attributes('open')).toBeUndefined();
    expect(wrapper.find('[data-test="preflight-ready"]').text()).toContain('No blocking');
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
  });

  it('finishes private setup automatically without exposing server instructions', async () => {
    serve(
      status({
        setup: {
          complete: false,
          cutover: { available: false, message: 'Cutover is not ready yet.' },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.text()).not.toContain('wp-config.php');
    expect(wrapper.text()).not.toContain('CARTSHIFT_TRANSFER_');
    expect(wrapper.find('[data-test="setup-copy"]').exists()).toBe(false);
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="check-store"]').text()).toContain('Check my store');

    await wrapper.find('[data-test="check-store"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual(['POST', 'migration/initialise']);
  });

  it('introduces the migration in plain language and prepares the site only when asked', async () => {
    serve(status({ initialised: false, message: 'This site has not been named for transfer yet.' }));
    const wrapper = mountScreen();
    await flushPromises();

    expect(apiMock.mock.calls.every(([method]) => method === 'GET')).toBe(true);
    expect(wrapper.find('[data-test="readiness-hero"]').text()).toContain('Ready to check your store?');
    expect(wrapper.text()).not.toContain('named for transfer');
    expect(wrapper.text()).not.toContain('transfer identity');

    await wrapper.find('[data-test="check-store"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual(['POST', 'migration/initialise']);
  });

  it('keeps the clear setup action visible when private preparation fails', async () => {
    const payload = status({ initialised: false, message: 'CartShift is ready to check this store.' });
    payload.initialiseError = true;
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="check-store"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[role="alert"]').text()).toContain('private migration workspace');
    expect(wrapper.find('[data-test="check-store"]').exists()).toBe(true);
  });

  it('offers one obvious primary action for the readiness flow', async () => {
    serve(status());
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="start"]').text()).toContain('Review my store');
    expect(wrapper.find('[data-test="readiness-hero"]').text()).toContain('Ready for review');
    expect(wrapper.text()).not.toContain('Inspect the source first');
  });

  it('keeps an occupied FluentCart store reviewable without hiding the warning', async () => {
    serve(
      status({
        preflight: {
          ready: true,
          checks: {
            fc_data: {
              label: 'Existing FluentCart records',
              severity: 'warn',
              message: 'FluentCart already has 97 customers, 34 orders and 4 subscriptions. CartShift will check for safe matches during review. Unrelated records will stay untouched, and existing records will not be overwritten.',
            },
          },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="preflight-warnings"]').text()).toContain('97 customers');
    expect(wrapper.find('[data-test="start"]').attributes('disabled')).toBeUndefined();
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
  });

  it('turns blockers into one clear next step and keeps warnings secondary', async () => {
    const payload = status({
      preflight: {
        ready: false,
        checks: {
          fc_data: {
            label: 'Existing FluentCart records',
            severity: 'fail',
            message: 'Remove test records in FluentCart, then check again.',
          },
          product_types: {
            label: 'Product types',
            severity: 'warn',
            message: 'Two products will need manual review after migration.',
          },
        },
      },
    });
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="readiness-hero"]').text()).toContain('Your store needs attention');
    expect(wrapper.find('[data-test="blocking-checks"]').text()).toContain('Remove test records');
    expect(wrapper.find('[data-test="preflight-warnings"]').text()).toContain('Worth knowing');
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="check-again"]').text()).toContain('Check again');
  });

  it('shows known blockers before automatic setup instead of claiming readiness', async () => {
    serve(
      status({
        setup: { complete: false, cutover: { available: false, message: 'Cutover is not ready yet.' } },
        plan_blocked: true,
        plan_message: 'Active subscriptions need a supported migration route.',
        subscriptions: { available: true },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="readiness-hero"]').text()).toContain('Your store needs attention');
    expect(wrapper.text()).toContain('Subscriptions need a supported migration route');
    expect(wrapper.find('[data-test="check-store"]').exists()).toBe(false);
    expect(wrapper.find('[data-test="check-again"]').exists()).toBe(true);
  });

  it('starts the durable migration and shows persisted progress', async () => {
    const payload = status();
    payload.startResult = {
      phase: 'failed',
      completed_steps: 7,
      total_steps: 12,
      last_step: 'Preparing target records',
      failure: {
        message: 'Target verification stopped after records were prepared.',
        can_restart: false,
      },
      review: null,
      rollback: {
        safe: true,
        deletion_count: 1,
        review_id: 'rollback-0123456789ab',
      },
    };
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual(['POST', 'migration/start']);
    expect(wrapper.find('[data-test="run-progress"]').text()).toContain('7 of 12');
    expect(wrapper.find('[data-test="run-failure"]').text()).toContain('Target verification stopped');
    expect(wrapper.text()).not.toContain('site-x');

    await wrapper.find('[data-test="rollback"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual([
      'POST',
      'migration/rollback',
      { review_id: 'rollback-0123456789ab' },
    ]);
    expect(wrapper.find('[data-test="run-progress"]').text()).toContain('rollback');
  });

  it('shows every friendly review item and sends only opaque approvals', async () => {
    const item = {
      review_id: 'customer-0123456789ab',
      kind: 'customer_ownership',
      title: 'Ada Lovelace',
      summary: 'Attach this customer to the exact same WordPress account on this site.',
    };
    serve(
      status({
        run: {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'Review migration decisions',
          review: { blockers: [], items: [item], proposal_counts: {} },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="review-decision"]').text()).toContain('Ada Lovelace');
    expect(wrapper.find('[data-test="review-decision"]').text()).toContain('same WordPress account');
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();
    await wrapper.find('[data-test="review-decision"] input').setValue(true);
    await wrapper.find('[data-test="accept-run-decisions"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual([
      'POST',
      'migration/decisions',
      { approved_reviews: [item.review_id] },
    ]);
  });

  it('turns the review into a short commerce story with safe batches and only genuine choices', async () => {
    const safeItems = [116, 117].map((order, index) => ({
      review_id: `decision-order-${order}`,
      kind: 'migration_decision',
      group: 'orders',
      section: 'safe_plan',
      title: index === 0 ? 'Ada Lovelace' : 'Grace Hopper',
      summary: 'Keep the reviewed historical notes private.',
      story: {
        kind: 'order',
        customer_name: index === 0 ? 'Ada Lovelace' : 'Grace Hopper',
        created_utc: '2025-01-20 11:12:13',
        status: 'completed',
        currency: 'PLN',
        gross_total: 2400,
        items: [{ name: 'Store membership', quantity: 1 }],
        item_count: 1,
      },
    }));
    const customerItems = ['Ada Lovelace', 'Grace Hopper'].map((name, index) => ({
      review_id: `customer-${index}`,
      kind: 'customer_match',
      group: 'customers',
      section: 'choices',
      title: name,
      summary: 'A matching FluentCart customer was found.',
      recommended_choice_id: `reuse-${index}`,
      story: {
        kind: 'customer',
        name,
        email: `${name.split(' ')[0].toLowerCase()}@example.test`,
        classification: 'registered',
        dependent_orders: 3,
        dependent_subscriptions: 0,
        purchases: ['Store membership'],
      },
      choices: [
        { choice_id: `reuse-${index}`, label: 'Use this FluentCart customer', description: 'Orders will be attached to the existing customer.' },
        { choice_id: `create-${index}`, label: 'Create a separate customer', description: 'Keep both customer records.' },
      ],
    }));
    const productItem = {
      review_id: 'product-0123456789ab',
      kind: 'product_conflict',
      group: 'products',
      section: 'choices',
      title: 'Store membership',
      summary: 'A likely match already exists in FluentCart.',
      recommended_choice_id: 'choice-111111111111',
      story: {
        kind: 'product',
        name: 'Store membership',
        sku: 'MEMBERSHIP',
        status: 'publish',
        product_type: 'simple',
        dependent_orders: 12,
        dependent_subscriptions: 0,
      },
      choices: [{
        choice_id: 'choice-111111111111',
        label: 'Use existing product',
        description: 'Use the existing FluentCart product without changing it.',
      }, {
        choice_id: 'choice-222222222222',
        label: 'Skip this product',
        description: 'Leave this product and its related history in WooCommerce.',
      }],
    };
    const collisionItem = {
      review_id: 'collision-0123456789ab',
      kind: 'record_collision',
      group: 'orders',
      section: 'stays_behind',
      title: 'Ada Lovelace',
      summary: 'An equivalent order already exists in FluentCart.',
      recommended_choice_id: 'skip-0123456789ab',
      story: safeItems[0].story,
      target_story: safeItems[0].story,
      choices: [{
        choice_id: 'skip-0123456789ab',
        label: 'Skip this WooCommerce copy',
        description: 'Keep the FluentCart order unchanged.',
      }],
    };
    const groupedSkipItems = [9101, 8602].map((order) => ({
      review_id: `skip-order-${order}`,
      kind: 'migration_decision',
      group: 'orders',
      section: 'stays_behind',
      title: `Order ${order}`,
      summary: 'Skip this order because its historical totals cannot be reproduced safely.',
    }));
    serve(status({
      run: {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: { blockers: [], items: [...safeItems, ...customerItems, productItem, collisionItem, ...groupedSkipItems], proposal_counts: {} },
      },
    }));
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="review-summary"]').text()).toContain('0 of 4 steps complete');
    expect(wrapper.find('[data-test="review-safe-plan"]').text()).toContain('Ready to move');
    expect(wrapper.find('[data-test="review-choices"]').text()).toContain('Needs your choice');
    expect(wrapper.find('[data-test="review-stays-behind"]').text()).toContain('Stays in WooCommerce');
    expect(wrapper.text()).not.toContain('Order 116');
    expect(wrapper.text()).toContain('Ada Lovelace');
    expect(wrapper.text()).toContain('Store membership');
    expect(wrapper.text()).toContain('12 related orders');
    expect(wrapper.text()).toContain('PLN');
    expect(wrapper.text()).toContain('24.00');
    expect(wrapper.text()).toContain('Already in FluentCart');
    expect(wrapper.text()).not.toContain('Equivalent records');
    expect(wrapper.text()).toContain('2 orders');
    expect(wrapper.text()).not.toContain('Order 9101');
    expect(wrapper.text()).not.toContain('Order 8602');

    await wrapper.find('[data-test="approve-safe-plan"]').trigger('click');
    await wrapper.find('[data-test="apply-suggested-customer-matches"]').trigger('click');
    const customerCards = wrapper.findAll('.cartshift-review-recommendations [data-test="review-decision"]');
    await customerCards[1].findAll('input')[1].setValue(true);

    expect(wrapper.find('[data-test="review-summary"]').text()).toContain('2 of 4 steps complete');
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();

    await wrapper.find('[data-test="explicit-choice-product-0123456789ab"] input').setValue(true);
    await wrapper.find('[data-test="acknowledge-stays-behind"]').trigger('click');

    expect(wrapper.find('[data-test="review-summary"]').text()).toContain('4 of 4 steps complete');
    expect(wrapper.find('[data-test="accept-run-decisions"]').text()).toContain('Confirm review');
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    await wrapper.find('[data-test="accept-run-decisions"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual([
      'POST',
      'migration/decisions',
      {
        approved_reviews: [
          ...safeItems.map(({ review_id }) => review_id),
          ...customerItems.map(({ review_id }) => review_id),
          productItem.review_id,
          collisionItem.review_id,
          ...groupedSkipItems.map(({ review_id }) => review_id),
        ],
        review_answers: [
          { review_id: customerItems[0].review_id, choice_id: 'reuse-0' },
          { review_id: customerItems[1].review_id, choice_id: 'create-1' },
          { review_id: productItem.review_id, choice_id: 'choice-111111111111' },
          { review_id: collisionItem.review_id, choice_id: 'skip-0123456789ab' },
        ],
      },
    ]);
  });

  it('keeps a large routine review out of the DOM until requested and reveals 20 rows at a time', async () => {
    const items = Array.from({ length: 1599 }, (_, index) => ({
      review_id: `decision-${String(index).padStart(12, '0')}`,
      kind: 'migration_decision',
      group: 'orders',
      section: 'safe_plan',
      title: `Customer ${index + 1}`,
      summary: 'Keep the reviewed historical notes private.',
    }));
    serve(status({
      run: {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: { blockers: [], items, proposal_counts: {} },
      },
    }));
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.findAll('[data-test="review-decision"]')).toHaveLength(0);
    await wrapper.get('[data-test="review-safe-plan"] summary').trigger('click');
    expect(wrapper.findAll('[data-test="review-decision"]')).toHaveLength(20);
    await wrapper.get('[data-test="show-more-safe_plan"]').trigger('click');
    expect(wrapper.findAll('[data-test="review-decision"]')).toHaveLength(40);
  });

  it('requires one clear product choice and never offers overwrite', async () => {
    const item = {
      review_id: 'product-0123456789ab',
      kind: 'product_conflict',
      title: 'Store membership',
      summary: 'A likely match already exists in FluentCart.',
      choices: [
        {
          choice_id: 'choice-111111111111',
          label: 'Use existing product',
          description: 'Use Store membership in FluentCart. It will not be changed.',
        },
        {
          choice_id: 'choice-222222222222',
          label: 'Skip this product',
          description: 'Do not migrate this WooCommerce product.',
        },
      ],
    };
    serve(
      status({
        run: {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'Review migration decisions',
          review: { blockers: [], items: [item], proposal_counts: {} },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="review-decision"]').text()).toContain('Use existing product');
    expect(wrapper.find('[data-test="review-decision"]').text()).toContain('Skip this product');
    expect(wrapper.text()).not.toContain('Overwrite');
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();

    await wrapper.find('[data-test="product-choice"] input').setValue(true);
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeUndefined();
    await wrapper.find('[data-test="accept-run-decisions"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual([
      'POST',
      'migration/decisions',
      {
        approved_reviews: [item.review_id],
        review_answers: [{ review_id: item.review_id, choice_id: 'choice-111111111111' }],
      },
    ]);
  });

  it('explains when shop changes replace a review and focuses the new review', async () => {
    const oldItem = {
      review_id: 'decision-old00000001',
      kind: 'migration_decision',
      title: 'Order 116',
      summary: 'Keep two historical notes private.',
    };
    const newItem = { ...oldItem, review_id: 'decision-new00000002', summary: 'Keep three historical notes private.' };
    const payload = status({
      run: {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: { blockers: [], items: [oldItem], proposal_counts: {} },
      },
    });
    payload.acceptResult = {
      review_changed: true,
      run: {
        ...payload.run,
        review: { blockers: [], items: [newItem], proposal_counts: {} },
      },
    };
    serve(payload);
    const wrapper = mountScreen({ attachTo: document.body });
    await flushPromises();

    await wrapper.find('[data-test="review-decision"] input').setValue(true);
    await wrapper.find('[data-test="accept-run-decisions"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-test="review-changed"]').text()).toContain('Nothing was recorded');
    expect(wrapper.find('[data-test="review-decision"]').text()).toContain('three historical notes');
    expect(wrapper.find('[data-test="review-decision"] input').element.checked).toBe(false);
    expect(document.activeElement).toBe(wrapper.find('[data-test="run-review"] h3').element);
    wrapper.unmount();
  });

  it('drives one persisted server step at a time until review is required', async () => {
    const payload = status();
    payload.startResults = [
      { phase: 'running', completed_steps: 1, total_steps: 12, last_step: 'Checking source compatibility' },
      { phase: 'running', completed_steps: 2, total_steps: 12, last_step: 'Checking target compatibility' },
      {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: { blockers: [], items: [], proposal_counts: {} },
      },
    ];
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls.filter(([method, endpoint]) => method === 'POST' && endpoint === 'migration/start')).toHaveLength(3);
    expect(wrapper.find('[data-test="run-review"]').exists()).toBe(true);
  });

  it('drives more than twenty batched staging requests to completion when staged_records advances', async () => {
    const payload = status({
      run: {
        phase: 'running',
        completed_steps: 7,
        total_steps: 12,
        last_step: 'Prepare target records',
        staged_records: 0,
      },
    });
    const batches = Array.from({ length: 24 }, (_, index) => ({
      phase: 'running',
      completed_steps: 7,
      total_steps: 12,
      last_step: 'Stage target records',
      staged_records: (index + 1) * 50,
    }));
    payload.startResults = [
      ...batches,
      { phase: 'running', completed_steps: 8, total_steps: 12, last_step: 'Stage target records', staged_records: 1250 },
      { phase: 'running', completed_steps: 9, total_steps: 12, last_step: 'Verify staged records', staged_records: 0 },
      { phase: 'completed', completed_steps: 12, total_steps: 12, last_step: 'Finish the migration', staged_records: 0 },
    ];
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    const startCalls = apiMock.mock.calls.filter(([method, endpoint]) => method === 'POST' && endpoint === 'migration/start');
    expect(startCalls).toHaveLength(27);
    expect(wrapper.text()).toContain('Migration complete');
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it('aborts when a running staging request makes zero forward progress', async () => {
    const payload = status({
      run: {
        phase: 'running',
        completed_steps: 7,
        total_steps: 12,
        last_step: 'Stage target records',
        staged_records: 50,
      },
    });
    payload.startResults = [
      { phase: 'running', completed_steps: 7, total_steps: 12, last_step: 'Stage target records', staged_records: 50 },
    ];
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    const startCalls = apiMock.mock.calls.filter(([method, endpoint]) => method === 'POST' && endpoint === 'migration/start');
    expect(startCalls).toHaveLength(1);
    expect(wrapper.find('[role="alert"]').text()).toContain('could not continue');
  });

  it('uses one explicit action to confirm paused renewals and continue the saved migration', async () => {
    const payload = status({
      run: {
        phase: 'awaiting_renewal_pause',
        completed_steps: 11,
        total_steps: 15,
        last_step: 'Prepare subscription transfer',
        renewal_pause: {
          title: 'Pause WooCommerce renewals',
          message: 'Pause checkout, subscription changes and scheduled renewal jobs, then continue.',
          action: 'I have paused renewals — continue',
        },
      },
    });
    payload.startResults = [
      { phase: 'running', completed_steps: 12, total_steps: 15, last_step: 'Stop WooCommerce subscription renewals' },
      { phase: 'completed', completed_steps: 15, total_steps: 15, last_step: 'Finish the migration' },
    ];
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    const action = wrapper.find('[data-test="confirm-renewals-paused"]');
    expect(action.text()).toContain('I have paused renewals');
    await action.trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual([
      'POST',
      'migration/start',
      { renewals_paused: true },
    ]);
    expect(wrapper.text()).toContain('Migration complete');
  });

  it('lets a cancelled review start a fresh migration', async () => {
    serve(
      status({
        run: {
          phase: 'cancelled',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'propose-decisions',
          review: null,
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="start"]').text()).toContain('Start a new check');
    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual(['POST', 'migration/start']);
  });

  it('explains the complete guided move without exposing commands', async () => {
    serve(status());
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="cutover"]').text()).toContain('verify');
    expect(wrapper.find('[data-test="cutover"]').text()).toContain('activate');
    expect(wrapper.find('[data-test="cutover"]').text()).not.toContain('rehearsal');
    expect(wrapper.find('[data-test="cutover"]').text()).not.toContain('WP-CLI');
    expect(wrapper.text()).not.toContain('command');
  });

  it('shows the shared-stock compromise and manual choices without blocking the whole migration', async () => {
    serve(
      status({
        run: {
          phase: 'failed',
          completed_steps: 5,
          total_steps: 12,
          last_step: 'Validate the migration package',
          failure: {
            message: 'The migration stopped before target preparation.',
            can_restart: false,
          },
          migration_exceptions: [
            {
              type: 'shared_stock',
              title: 'Trail harness',
              variations: [
                { title: 'Harness size: Large', sku: 'HARNESS-L' },
                { title: 'Harness size: Small', sku: 'HARNESS-S' },
              ],
              source_quantity: 11,
              source_quantity_state: 'known',
              message: 'These variations will start unavailable with zero stock and backorders disabled.',
              suggestions: [
                'Allocate stock across the FluentCart variations without exceeding the original shared total.',
                'Enable only the variations you want to sell.',
                'Leave the variations unavailable until stock is confirmed.',
              ],
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('Shared stock needs manual setup');
    expect(report.text()).toContain('Trail harness');
    expect(report.text()).toContain('Original product-wide shared quantity: 11');
    expect(report.text()).toContain('Harness size: Small');
    expect(report.text()).toContain('without exceeding the original shared total');
    expect(wrapper.find('[data-test="start"]').exists()).toBe(false);
  });

  it('asks for a physical count when WooCommerce has no usable shared quantity', async () => {
    serve(
      status({
        run: {
          phase: 'failed',
          completed_steps: 5,
          total_steps: 12,
          failure: { message: 'The safe check stopped.', can_restart: false },
          migration_exceptions: [
            {
              type: 'shared_stock',
              title: 'Mystery stock',
              variations: [{ title: 'Large', sku: '' }],
              source_quantity: null,
              source_quantity_state: 'unknown',
              target_state: 'planned',
              message: 'WooCommerce did not provide a usable stock total.',
              suggestions: ['Count the available stock before entering quantities in FluentCart.'],
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('did not provide a shared quantity');
    expect(report.text()).toContain('Count physical stock');
    expect(report.text()).not.toContain('Original product-wide shared quantity');
  });

  it('shows skipped records as follow-up instead of pretending they migrated', async () => {
    serve(
      status({
        run: {
          phase: 'completed',
          completed_steps: 12,
          total_steps: 12,
          migration_exceptions: [
            {
              type: 'skipped_record',
              title: 'Store membership',
              message: 'This WooCommerce product stayed in WooCommerce. CartShift also skipped 1 related order.',
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('Migration follow-up');
    expect(report.text()).toContain('Store membership');
    expect(report.text()).toContain('stayed in WooCommerce');
    expect(report.text()).not.toContain('shared quantity');
  });

  it('explains generated variation SKUs without suggesting that products were skipped', async () => {
    serve(
      status({
        run: {
          phase: 'completed',
          completed_steps: 12,
          total_steps: 12,
          migration_exceptions: [
            {
              type: 'sku_change',
              title: 'Trail harness',
              message: 'FluentCart requires every variation SKU to be unique.',
              variations: [
                { title: 'Size: Small', source_sku: 'HARNESS', target_sku: 'CS-11111111111111111111' },
                { title: 'Size: Large', source_sku: 'HARNESS', target_sku: 'CS-22222222222222222222' },
              ],
              suggestions: ['Review any fulfilment or inventory integration that uses the original SKU.'],
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('All variations were kept');
    expect(report.text()).toContain('HARNESS → CS-11111111111111111111');
    expect(report.text()).toContain('Review any fulfilment');
    expect(report.text()).not.toContain('stayed in WooCommerce');
  });

  it('summarises physical order history without listing every order', async () => {
    serve(
      status({
        run: {
          phase: 'completed',
          completed_steps: 12,
          total_steps: 12,
          migration_exceptions: [
            {
              type: 'fulfilment_summary',
              title: 'Physical order history',
              message: 'CartShift used the WooCommerce order status to preserve historical fulfilment.',
              order_count: 9,
              delivered_count: 6,
              unshipped_count: 3,
              mixed_count: 2,
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('9 orders reviewed together');
    expect(report.text()).toContain('6 marked delivered');
    expect(report.text()).toContain('3 kept unshipped');
    expect(report.text()).toContain('2 mixed physical and digital orders');
    expect(report.text()).not.toContain('Order 116');
  });

  it('explains historical lines whose original variation no longer exists', async () => {
    serve(
      status({
        run: {
          phase: 'completed',
          completed_steps: 12,
          total_steps: 12,
          migration_exceptions: [
            {
              type: 'historical_line_summary',
              title: 'Historical product links',
              message: 'The original WooCommerce variation no longer exists.',
              line_count: 2,
            },
          ],
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('2 order items kept with their names, prices and product links');
    expect(report.text()).toContain('No replacement variation was guessed');
  });

  it('presents a completed migration as finished', async () => {
    serve(
      status({
        run: {
          phase: 'completed',
          completed_steps: 12,
          total_steps: 12,
          last_step: 'Finish the migration',
          failure: null,
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.text()).toContain('12 of 12 checks complete');
    expect(wrapper.text()).toContain('Migration complete');
    expect(wrapper.find('[data-test="run-failure"]').exists()).toBe(false);
    expect(wrapper.find('[data-test="start"]').exists()).toBe(false);
  });

  it('reports a cross-runtime shop as a different route, not a broken one', async () => {
    serve({
      guided_available: false,
      message: 'This WordPress holds only one side of the migration.',
    });
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="cross-runtime"]').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('error');
    expect(wrapper.text()).not.toContain('wp cartshift');
  });

  it('requires a fresh approval after cancelling and restarting the same review', async () => {
    const item = {
      review_id: 'decision-0123456789ab',
      kind: 'migration_decision',
      title: 'Order 116',
      summary: 'Keep the reviewed note private.',
    };
    const payload = status({
      run: {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: { blockers: [], items: [item], proposal_counts: {} },
      },
    });
    payload.startResult = {
      phase: 'awaiting_decisions',
      completed_steps: 3,
      total_steps: 12,
      last_step: 'Review migration decisions',
      review: { blockers: [], items: [item], proposal_counts: {} },
    };
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="review-decision"] input').setValue(true);
    await wrapper.find('[data-test="cancel-review"]').trigger('click');
    await flushPromises();
    await wrapper.find('[data-test="start"]').trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-test="review-decision"] input').element.checked).toBe(false);
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();
  });

  it('explains the narrow customer, guest and subscription scope before approval', async () => {
    serve(
      status({
        run: {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 15,
          last_step: 'Review migration decisions',
          review: {
            blockers: [],
            source_scope: {
              included_subscriptions: 13,
              omitted_subscriptions: 17,
              included_registered_customers: 361,
              omitted_wordpress_accounts: 322,
              guest_order_profiles: 7,
              unique_guest_emails: 2,
              unlinked_order_profiles: 0,
            },
            items: [{
              review_id: 'decision-0123456789ab',
              kind: 'migration_decision',
              group: 'orders',
              title: 'Order 116',
              summary: 'Keep the reviewed note private.',
            }],
          },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    const scope = wrapper.find('[data-test="source-scope-summary"]');
    expect(scope.text()).toContain('17 ended subscriptions stay in WooCommerce');
    expect(scope.text()).toContain('322 unrelated WordPress accounts stay untouched');
    expect(scope.text()).toContain('7 guest checkouts move only with their orders');
    expect(scope.text()).toContain('2 guest email addresses');
    expect(scope.findAll('input')).toHaveLength(0);
  });

  it('keeps the same scope explanation in the migration follow-up', async () => {
    serve(status({
      run: {
        phase: 'completed',
        completed_steps: 15,
        total_steps: 15,
        migration_exceptions: [{
          type: 'source_scope',
          title: 'What stays in WooCommerce',
          message: 'Historical subscriptions and unrelated WordPress accounts stay untouched.',
          included_subscriptions: 13,
          omitted_subscriptions: 17,
          included_registered_customers: 361,
          omitted_wordpress_accounts: 322,
          guest_order_profiles: 7,
          unique_guest_emails: 2,
          unlinked_order_profiles: 0,
        }],
      },
    }));
    const wrapper = mountScreen();
    await flushPromises();

    const report = wrapper.find('[data-test="migration-exceptions"]');
    expect(report.text()).toContain('17 ended subscriptions stayed in WooCommerce');
    expect(report.text()).toContain('322 unrelated WordPress accounts stayed untouched');
    expect(report.text()).toContain('No WordPress accounts were created for guests');
  });

  it('keeps a changed subscription run visible but prevents stale approval', async () => {
    const item = {
      review_id: 'decision-0123456789ab',
      kind: 'migration_decision',
      title: 'Order 116',
      summary: 'Keep the reviewed note private.',
    };
    serve(
      status({
        run: {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'Review migration decisions',
          mode_changed: 'Subscription availability changed after this check started. Cancel or restart it.',
          review: { blockers: [], items: [item], proposal_counts: {} },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="review-decision"] input').setValue(true);

    expect(wrapper.find('[data-test="run-mode-changed"]').text()).toContain('Subscription availability changed');
    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();
  });

  it('shows one stop action when a running check has outdated subscription mode', async () => {
    const payload = status({
      run: {
        phase: 'running',
        completed_steps: 2,
        total_steps: 12,
        last_step: 'Inspect source records',
        mode_changed: 'Subscription availability changed after this check started. Stop this outdated check.',
      },
    });
    payload.startResult = {
      phase: 'failed',
      completed_steps: 2,
      total_steps: 12,
      last_step: 'Check compatibility',
      failure: {
        message: 'Subscription availability changed after this check started. Start a new check when the shop setup is stable.',
        can_restart: false,
      },
    };
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="stop-outdated-run"]').exists()).toBe(true);

    await wrapper.find('[data-test="stop-outdated-run"]').trigger('click');
    await flushPromises();

    expect(apiMock.mock.calls).toContainEqual(['POST', 'migration/start']);
    expect(wrapper.find('[data-test="run-failure"]').text()).toContain('Subscription availability changed');
  });

  it('keeps one stop action when an outdated running check also blocks the current plan', async () => {
    serve(
      status({
        plan_blocked: true,
        plan_message: 'Active subscriptions need a supported migration route.',
        run: {
          phase: 'running',
          completed_steps: 2,
          total_steps: 12,
          last_step: 'Inspect source records',
          mode_changed: 'Subscription availability changed after this check started.',
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="stop-outdated-run"]').exists()).toBe(true);
    expect(wrapper.find('[data-test="check-again"]').exists()).toBe(false);
  });

  it('makes cancellation the one clear action for an outdated owner review', async () => {
    const item = {
      review_id: 'decision-outdated0001',
      kind: 'migration_decision',
      title: 'Order 116',
      summary: 'Keep the reviewed note private.',
    };
    serve(
      status({
        plan_blocked: true,
        plan_message: 'Active subscriptions need a supported migration route.',
        run: {
          phase: 'awaiting_decisions',
          completed_steps: 3,
          total_steps: 12,
          mode_changed: 'Subscription availability changed after this check started.',
          review: { blockers: [], items: [item], proposal_counts: {} },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('.cartshift-review-actions .button-primary').text()).toContain('Cancel outdated review');
    expect(wrapper.find('[data-test="check-again"]').exists()).toBe(false);
  });

  it('keeps a saved failure visible when the current plan is blocked', async () => {
    serve(
      status({
        plan: [],
        plan_blocked: true,
        plan_message: 'Active subscriptions are not supported yet.',
        run: {
          phase: 'failed',
          completed_steps: 3,
          total_steps: 12,
          last_step: 'Check compatibility',
          failure: {
            message: 'Subscription availability changed after this check started. Start a new check when the shop setup is stable.',
            can_restart: false,
          },
        },
      })
    );
    const wrapper = mountScreen();
    await flushPromises();

    expect(wrapper.find('[data-test="run-progress"]').exists()).toBe(true);
    expect(wrapper.find('[data-test="run-failure"]').text()).toContain('Subscription availability changed');
  });

  it('disables approval when a new shop blocker appears during review', async () => {
    const payload = status({
      preflight: {
        ready: false,
        checks: {
          fc_data: {
            label: 'Existing FluentCart records',
            severity: 'fail',
            message: 'Continuing could create duplicates.',
          },
        },
      },
      run: {
        phase: 'awaiting_decisions',
        completed_steps: 3,
        total_steps: 12,
        last_step: 'Review migration decisions',
        review: {
          blockers: [],
          items: [{
            review_id: 'decision-0123456789ab',
            kind: 'migration_decision',
            title: 'Order 116',
            summary: 'Keep the reviewed note private.',
          }],
          proposal_counts: {},
        },
      },
    });
    serve(payload);
    const wrapper = mountScreen();
    await flushPromises();

    await wrapper.find('[data-test="review-decision"] input').setValue(true);

    expect(wrapper.find('[data-test="accept-run-decisions"]').attributes('disabled')).toBeDefined();
    expect(wrapper.find('[data-test="preflight-blocked"]').exists()).toBe(true);
    expect(wrapper.findAll('.button-primary')).toHaveLength(1);
    expect(wrapper.find('[data-test="check-again"]').classes()).toContain('button-primary');
    expect(wrapper.find('[data-test="accept-run-decisions"]').classes()).not.toContain('button-primary');
  });
});
