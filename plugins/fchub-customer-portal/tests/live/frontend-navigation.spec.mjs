import { test, expect, login, openAccount, hydrated, inspect, account, record, widget } from './helpers.mjs';

test('Home widgets read native records and owned navigation preserves document identity through search and history', async ({ live }) => {
    const { page } = live;
    await login(live);
    await hydrated(page);
    const state = await inspect();
    await expect(page.locator('.fcp-widget')).toHaveCount(4);
    await expect(page.getByRole('heading', { name: `Welcome back, ${state.customer.first_name} ${state.customer.last_name}`, exact: true })).toBeVisible();
    const orders = widget(page, 'Recent orders');
    const subscriptions = widget(page, 'Active subscriptions');
    const downloads = widget(page, 'Downloads');
    await expect(orders).toContainText(record.productTitle);
    await expect(orders.locator('li')).toHaveCount(3);
    const ownedOrders = state.orders.filter(order => Number(order.customer_id) === Number(record.customerId) && order.type !== 'renewal');
    expect(new Set(ownedOrders.map(order => order.created_at)).size, 'Fixture dates must distinguish chronological order.').toBe(ownedOrders.length);
    const latest = ownedOrders.slice().sort((left, right) => right.created_at.localeCompare(left.created_at)).slice(0, 3);
    expect(await orders.locator('li a[href*="/order/"]').evaluateAll(links => links.map(link => new URL(link.href).pathname.split('/').at(-1))))
        .toEqual(latest.map(order => order.uuid));
    for (const row of await orders.locator('li').all()) {
        const link = row.locator('a[href*="/order/"]');
        const uuid = new URL(await link.getAttribute('href')).pathname.split('/').at(-1);
        const stored = state.orders.find(order => order.uuid === uuid);
        expect(stored).toBeDefined();
        expect(Number(stored.customer_id)).toBe(Number(record.customerId));
        await expect(link).toHaveText(stored.invoice_no || uuid);
        await expect(row).toContainText((Number(stored.total_amount) / 100).toFixed(2));
    }
    await expect(subscriptions.locator(`a[href$="/subscription/${record.managedSubscriptionUuid}"]`)).toBeVisible();
    const active = state.subscriptions.filter(subscription => Number(subscription.customer_id) === Number(record.customerId)
        && ['active', 'trialing'].includes(subscription.status));
    await expect(subscriptions.locator('li')).toHaveCount(Math.min(3, active.length));
    await expect(downloads).toContainText(record.downloadTitle);
    const download = downloads.getByRole('link', { name: 'Download', exact: true }).first();
    await expect(download).not.toHaveAttribute('data-wp-on--click');
    const downloadUrl = new URL(await download.getAttribute('href'));
    expect(['http:', 'https:']).toContain(downloadUrl.protocol);
    expect(downloadUrl.searchParams.get('fluent-cart')).toBe('download-by-id');
    expect(downloadUrl.origin).toBe(new URL(account).origin);
    for (const [region, label, path] of [[orders, 'View all orders', 'purchase-history'],
        [subscriptions, 'View all subscriptions', 'subscriptions'], [downloads, 'View all downloads', 'downloads']]) {
        await expect(region.getByRole('link', { name: label })).toHaveAttribute('href', account + path);
    }
    await page.evaluate(() => { window.liveDocumentIdentity = 'owned'; });
    await orders.getByRole('link', { name: 'View all orders' }).click();
    await expect(page).toHaveURL(account + 'purchase-history');
    await expect(page.locator('.fcp-table tbody tr')).toHaveCount(10);
    await page.getByRole('navigation', { name: 'Pagination' }).getByRole('link', { name: 'Next' }).click();
    await expect(page).toHaveURL(/fcp_page=2/);
    const pageTwo = await page.locator('.fcp-table tbody tr th').allTextContents();
    expect(pageTwo).toHaveLength(10);
    await page.locator('[name="fcp_search"]').fill('PORTAL');
    await page.locator('[name="fcp_search"]').press('Enter');
    await expect(page).toHaveURL(/fcp_search=PORTAL/);
    await expect(page).not.toHaveURL(/fcp_page=2/);
    await page.goBack();
    await expect(page).toHaveURL(/fcp_page=2/);
    await expect(page.locator('.fcp-table tbody tr th')).toHaveText(pageTwo);
    await page.goForward();
    await expect(page).toHaveURL(/fcp_search=PORTAL/);
    await page.locator('.fcp-table tbody a').first().click();
    await expect(page).toHaveURL(/\/order\//);
    await expect(page.locator('.fcp-view')).toContainText(record.productTitle);
    expect(await page.evaluate(() => window.liveDocumentIdentity)).toBe('owned');
    expect(live.ledger.filter(row => row.method === 'POST')).toHaveLength(1); // Ordinary login only.
});

for (const exit of ['breadcrumb', 'View Order']) {
    test(`real native subscription mount returns through ${exit} using a full document`, async ({ live }) => {
        const { page } = live;
        await login(live);
        await openAccount(page, `subscription/${record.managedSubscriptionUuid}`);
        await page.evaluate(() => { window.liveDocumentIdentity = 'owned-before-native'; });
        await page.getByRole('link', { name: 'Manage subscription', exact: true }).click();
        await expect(page).toHaveURL(/fcp=manage/);
        await expect(page.locator('#subscription-details-title')).toBeVisible();
        expect(await page.evaluate(() => window.liveDocumentIdentity)).toBeUndefined();
        expect(live.ledger.some(row => row.method === 'GET'
            && row.url.includes(`/customer-profile/subscriptions/${record.managedSubscriptionUuid}`) && row.status === 200)).toBe(true);
        await page.evaluate(() => { window.liveDocumentIdentity = 'native'; });
        if (exit === 'breadcrumb') {
            await page.locator('.fcp-fluentcart').getByRole('navigation').getByRole('link').first().click();
            await expect.poll(() => new URL(page.url()).pathname.replace(/\/$/, '')).toBe(new URL(account + 'subscriptions').pathname);
        } else {
            await page.locator(`.fcp-fluentcart a[href*="/order/${record.orderUuid}"]`).first().click();
            await expect.poll(() => new URL(page.url()).pathname.replace(/\/$/, '')).toBe(new URL(account + `order/${record.orderUuid}`).pathname);
        }
        await hydrated(page);
        expect(await page.evaluate(() => window.liveDocumentIdentity)).toBeUndefined();
        await page.goBack();
        await expect(page.locator('#subscription-details-title')).toBeVisible();
        await page.goForward();
        await hydrated(page);
    });
}

test('real account widgets and address controls fit narrow layout with visible keyboard focus and static loading', async ({ live }) => {
    const { page } = live;
    await login(live);
    await page.setViewportSize({ width: 390, height: 844 });
    await hydrated(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    const link = widget(page, 'Recent orders').getByRole('link', { name: 'View all orders' });
    await link.focus();
    await page.keyboard.press('Tab');
    const focus = await page.locator(':focus').evaluate(element => ({
        visible: element.matches(':focus-visible'), outline: getComputedStyle(element).outlineStyle,
    }));
    expect(focus.visible).toBe(true);
    expect(focus.outline).not.toBe('none');
    expect(await page.locator('.fcp-dashboard').evaluate(root => [root, ...root.querySelectorAll('*')].some(element => {
        const css = getComputedStyle(element);
        return css.animationName !== 'none' && css.animationIterationCount.split(',').some(value => value.trim() === 'infinite');
    }))).toBe(false);
    await openAccount(page, 'profile');
    const form = page.locator('form[data-wp-key^="address-edit:"]').first();
    await form.locator('xpath=ancestor::details[1]').locator(':scope > summary').click();
    await form.locator('[name="state"]').focus();
    await expect(form.locator('[name="state"]')).toBeFocused();
    expect(await form.evaluate(element => [...element.querySelectorAll('input:not([type="hidden"]),select,fieldset')]
        .every(input => input.getBoundingClientRect().right <= element.getBoundingClientRect().right + 1))).toBe(true);
});
