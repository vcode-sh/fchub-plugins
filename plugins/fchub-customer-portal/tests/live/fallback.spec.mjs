import { test, expect, login, record } from './helpers.mjs';

test('launcher-controlled incompatible Core metadata renders the complete native fallback', async ({ live }) => {
    expect(process.env.FCHUB_CP_LIVE_PHASE).toBe('incompatible');
    await login(live);
    const { page } = live;
    await expect(page.locator('[data-fluent-cart-customer-profile-app]')).toBeVisible();
    await expect(page.locator('.fcp-dashboard, .fcp-widget, .fcp-navigation, [data-wp-router-region="fchub-customer-portal"]')).toHaveCount(0);
    await expect(page.locator('[data-fluent-cart-customer-profile-app]')).toContainText(/dashboard|orders|purchase/i);
    expect(live.ledger.some(row => row.method === 'GET' && row.url.includes('/customer-profile') && row.status === 200)).toBe(true);
    await expect(page.locator('body')).not.toContainText(record.foreignSubscriptionUuid);
});
