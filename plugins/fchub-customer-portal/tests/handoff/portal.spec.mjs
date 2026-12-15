import {test, expect} from '@playwright/test';
import {base, finish, fixture, manage, mounted, ownedHydrated, setup} from './harness.mjs';

test.afterEach(async ({page}, info) => finish(page, info.title));

test('actual native entry exits through its breadcrumb with full navigation and history', async ({page, browser}) => {
    console.log(`Actual Chromium ${browser.version()}; installed native entry ${fixture.native.entry}`);
    const state = await setup(page, {extension: true});
    await mounted(page);
    expect(state.gets.map(get => get.key)).toEqual(['subscription']);
    console.log(`Actual hook-supplied Vue ${await page.evaluate(() => handoffProbe.vueVersion)}`);
    expect(await page.evaluate(() => ({registered: handoffProbe.bridgeRegistered, applications: handoffProbe.applications})))
        .toEqual({registered: true, applications: 1});
    await page.evaluate(() => window.handoffDocument = 'native');
    await page.locator('.fcp-fluentcart').getByRole('navigation').getByRole('link').first().click();
    await expect(page).toHaveURL(base + 'subscriptions');
    await expect(page.locator('[data-wp-router-region="fchub-customer-portal"]')).toBeVisible();
    await ownedHydrated(page);
    expect(await page.evaluate(() => window.handoffDocument)).toBeUndefined();
    expect(state.gets.map(get => get.key)).toEqual(['subscription']);
    await page.goBack();
    await expect(page).toHaveURL(base + manage);
    await expect(page.locator('#subscription-details-title')).toBeVisible();
    await page.goForward();
    await expect(page).toHaveURL(base + 'subscriptions');
});

test('native View Order uses owned full-document navigation', async ({page}) => {
    const state = await setup(page);
    await mounted(page);
    await page.evaluate(() => window.handoffDocument = 'native');
    await page.locator(`.fcp-fluentcart a[href$="/order/${fixture.orderUuid}"]`).first().click();
    await expect(page).toHaveURL(base + `order/${fixture.orderUuid}`);
    await expect(page.locator('.fcp-view')).toContainText('CONTRACT-1');
    expect(await page.evaluate(() => window.handoffDocument)).toBeUndefined();
});

test('actual guard composition honours abort, async redirect, next and query/hash', async ({page}) => {
    const state = await setup(page, {extension: true});
    await mounted(page);
    const probe = await page.evaluate(() => ({composition: handoffProbe.guardComposition,
        untouched: handoffProbe.untouched, profile: handoffProbe.profileComponentPreserved}));
    expect(probe).toEqual({composition: true, untouched: true, profile: true});
    await page.evaluate(() => handoffRouter.push('/subscriptions?guard=abort'));
    await expect(page).toHaveURL(base + manage);
    expect(await page.evaluate(() => handoffProbe.guards)).toEqual(['sync']);
    await page.evaluate(() => handoffRouter.push('/subscriptions?guard=redirect'));
    await expect(page.locator('#handoff-addon')).toHaveText('Actual extension route');
    expect(await page.evaluate(() => handoffProbe.guards)).toEqual(['sync', 'sync', 'async', 'extension']);
    await page.evaluate(() => handoffRouter.push('/subscriptions?fcp_search=Contract&x=1&x=2#result'));
    await expect(page).toHaveURL(base + 'subscriptions?fcp_search=Contract&x=1&x=2#result');
    await expect(page.locator('.fcp-view')).toBeVisible();
    expect(await page.evaluate(() => JSON.parse(sessionStorage.getItem('handoff-guards')))).toEqual(
        ['sync', 'sync', 'async', 'extension', 'sync', 'async', 'next']);
    expect(state.documents.at(-1)).toBe(base + 'subscriptions?fcp_search=Contract&x=1&x=2');
});

test('PHP-selected duplicate-query initial entry remains native; backend extension is plain', async ({page}) => {
    const state = await setup(page);
    const path = `subscription/${fixture.subscriptionUuid}?fcp=owned&fcp=manage`;
    await mounted(page, path);
    await expect(page).toHaveURL(base + path);
    await page.evaluate(() => window.handoffDocument = 'native');
    await page.locator(`a[href="${base}handoff-extension"]`).click();
    await expect(page.locator('#handoff-custom')).toHaveText('Custom backend extension');
    expect(await page.evaluate(() => window.handoffDocument)).toBeUndefined();
    expect(await page.locator('[data-wp-router-region]').count()).toBe(0);
});

for (const priority of [5, 500]) {
    test(`actual native fallback mounts for non-array hook output at priority ${priority}`, async ({page}) => {
        const state = await setup(page, {nonArray: priority});
        await mounted(page);
        expect(state.gets.map(get => get.key)).toEqual(['subscription']);
    });
}

test('profile sections remain on the actual native router from another native record', async ({page}) => {
    const state = await setup(page, {extension: true});
    await mounted(page);
    await page.evaluate(() => { window.handoffDocument = 'preserved'; return handoffRouter.push('/profile'); });
    await expect(page.locator('#handoff-profile-section')).toHaveText('Request-local profile section');
    expect(await page.evaluate(() => window.handoffDocument)).toBe('preserved');
    expect(state.documents).toHaveLength(1);
    expect(state.gets.map(get => get.key)).toEqual(['subscription', 'profile', 'sections']);
});
