import { test, expect, login, openAccount, inspect, expand, submit, nonce, record } from './helpers.mjs';

test('name UI save persists in both native identity stores and survives a document reload', async ({ live }) => {
    const { page } = live;
    await login(live);
    await openAccount(page, 'profile');
    const before = await inspect();
    const form = page.locator('form[data-wp-key="profile::"]');
    await expand(form);
    await form.locator('[name="first_name"]').fill('Updated');
    await form.locator('[name="last_name"]').fill('Customer');
    await submit(page, '/update', () => form.getByRole('button', { name: 'Save name' }).click());
    await expect(page.locator('.fcp-customer-name')).toHaveText('Updated Customer');
    const after = await inspect();
    expect(after.customer.first_name).toBe('Updated');
    expect(after.customer.last_name).toBe('Customer');
    expect(after.user.first_name).toBe('Updated');
    expect(after.user.last_name).toBe('Customer');
    expect(after.customer.email).toBe(before.customer.email);
    expect(after.user.user_email).toBe(before.user.user_email);
    await page.reload();
    await expect(page.locator('.fcp-customer-name')).toHaveText('Updated Customer');
    await expand(form);
    await expect(form.locator('[name="first_name"]')).toHaveValue('Updated');
    await expect(form.locator('[name="last_name"]')).toHaveValue('Customer');
});

test('authenticated missing and invalid nonces plus foreign mutations leave native records unchanged', async ({ live }) => {
    const { page } = live;
    await login(live);
    await openAccount(page, 'profile');
    const before = await inspect();
    const restNonce = await nonce(page);
    const response = await page.evaluate(async ({ restNonce, record }) => {
        const root = '/wp-json/fluent-cart/v2/customer-profile/';
        async function send(path, body, nonce) {
            const response = await fetch(root + path, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', ...(nonce ? { 'X-WP-Nonce': nonce } : {}) },
                body: JSON.stringify(body),
            });
            return response.status;
        }
        return {
            missing: await send('update', { first_name: 'Rejected', last_name: 'Missing', email: 'buyer@example.invalid' }),
            invalid: await send('update', { first_name: 'Rejected', last_name: 'Invalid', email: 'buyer@example.invalid' }, 'invalid-live-nonce'),
            foreignAddress: await send('delete-address', { addressId: Number(record.foreignAddressId) }, restNonce),
            foreignSubscription: await send(`subscriptions/${record.foreignSubscriptionUuid}/cancel-auto-renew`, {}, restNonce),
        };
    }, { restNonce, record });
    expect(response.missing).toBe(401);
    expect(response.invalid).toBe(403);
    expect([400, 403, 404, 422]).toContain(response.foreignAddress);
    expect([400, 403, 404, 422]).toContain(response.foreignSubscription);
    const after = await inspect();
    for (const key of ['customer', 'user', 'addresses', 'subscriptions', 'orders', 'orderAddresses', 'transactions', 'activity', 'events']) {
        expect(after[key], `${key} must remain unchanged after rejected requests.`).toEqual(before[key]);
    }
});
