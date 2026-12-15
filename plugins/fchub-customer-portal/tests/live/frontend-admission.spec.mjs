import { test, expect, login, inspect, account, record } from './helpers.mjs';

test('fresh logged-out document exposes native admission and no private widgets or controls', async ({ live }) => {
    const { page } = live;
    const before = await inspect();
    await page.goto(account);
    await expect(page.locator('.fct_auth_wrap')).toBeVisible();
    await expect(page.locator('.fcp-widget, .fcp-customer-name, .fcp-action-form, form[data-wp-key]')).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText(record.productTitle);
    await expect(page.locator('body')).not.toContainText(before.customer.email);
    expect((await inspect()).subscriptions).toEqual(before.subscriptions);
});

test('real unverified login sees the native verification gate without private account data', async ({ live }) => {
    const { page } = live;
    await login(live, 'unverified');
    await expect(page.locator('body')).toContainText(/verif(?:y|ication)/i);
    await expect(page.locator('.fcp-widget, .fcp-customer-name, .fcp-navigation, form[data-wp-key]')).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText(record.productTitle);
    await expect(page.locator('body')).not.toContainText(record.orderUuid);
    expect(live.ledger.filter(row => row.method === 'POST')).toHaveLength(1);
});

test('native logout removes issued authentication and returns the account to admission', async ({ live }) => {
    const { page, context } = live;
    await login(live);
    await page.locator('.fcp-logout').click();
    expect((await context.cookies()).some(cookie => cookie.name.startsWith('wordpress_logged_in_'))).toBe(false);
    await page.goto(account);
    await expect(page.locator('.fct_auth_wrap')).toBeVisible();
    await expect(page.locator('.fcp-widget, .fcp-customer-name, form[data-wp-key]')).toHaveCount(0);
});
