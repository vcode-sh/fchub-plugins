import {
    test, expect, fixture, record, account, inspect, login, hydrated, editorState, openEditor, saveEditor, postBlocks,
} from './helpers.mjs';

const dashboard = 'fchub-customer-portal/dashboard';
const widgetNames = ['greeting', 'active-subscriptions', 'recent-orders', 'downloads'].map(name => `fchub-customer-portal/${name}`);

async function canvas(page) {
    await page.locator('iframe[name="editor-canvas"], .block-editor-block-list__layout').first().waitFor();
    const iframe = page.locator('iframe[name="editor-canvas"]');
    return await iframe.count() ? page.frameLocator('iframe[name="editor-canvas"]') : page;
}

async function selectBlock(page, name) {
    const root = await canvas(page);
    const block = root.locator(`[data-type="${name}"]`).first();
    if (name === dashboard) await block.getByText('Place this block on the FluentCart customer account page. Inner blocks form its home view.', { exact: true }).click();
    else await block.getByText('Sample customer preview', { exact: true }).click();
    const settings = page.getByRole('button', { name: 'Settings', exact: true });
    if (await settings.count() && await settings.getAttribute('aria-pressed') === 'false') await settings.click();
    const tab = page.getByRole('tab', { name: 'Block', exact: true });
    if (await tab.count()) await tab.click();
    return block;
}

async function buyerView(live, url, execute) {
    const { page, context } = await live.newSession();
    try {
        await login({ page, context }, 'buyer', url);
        await hydrated(page);
        await execute(page);
    } finally {
        await context.close();
    }
}

async function insertWithStaticLoading(page, root) {
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    const matches = url => url.origin === new URL(account).origin
        && decodeURIComponent(url.pathname).includes('/block-renderer/fchub-customer-portal/');
    await page.route(matches, async route => { await gate; await route.continue(); });
    try {
        await page.getByRole('button', { name: /Toggle block inserter|Block Inserter/i }).first().click();
        await page.getByRole('searchbox', { name: /Search/i }).first().fill('Customer Portal');
        await page.getByText('Customer Portal', { exact: true }).click();
        const loading = root.locator('[role="status"]').filter({ hasText: 'Loading sample preview…' });
        await expect(loading).toHaveCount(4);
        expect(await loading.evaluateAll(elements => elements.every(element =>
            getComputedStyle(element).animationName === 'none' && element.getAnimations({ subtree: true }).length === 0))).toBe(true);
    } finally {
        release();
    }
}

async function inertSamples(page, root, ledger) {
    const before = page.url();
    const requests = ledger.filter(row => row.url.includes('/customer-profile/')).length;
    const link = root.locator('.fcp-widget a').first();
    const box = await link.boundingBox();
    expect(box).not.toBeNull();
    await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(before);
    await expect(root.locator('.fcp-widget a:focus')).toHaveCount(0);
    expect(ledger.filter(row => row.url.includes('/customer-profile/')).length).toBe(requests);
}

test('a saved empty dashboard stays empty when Gutenberg opens, saves and reloads it', async ({ live }) => {
    const { page } = live;
    const before = await inspect('post', fixture.emptyPage.id);
    expect(postBlocks(before)[0].innerBlocks).toHaveLength(0);
    await openEditor(live, fixture.emptyPage.id);
    await expect.poll(async () => (await editorState(page)).filter(block => block.name === dashboard).length).toBe(1);
    expect((await editorState(page))[0].innerBlocks).toEqual([]);
    await selectBlock(page, dashboard);
    await page.getByLabel('Density', { exact: true }).selectOption('compact');
    await saveEditor(page);
    const saved = await inspect('post', fixture.emptyPage.id);
    expect(postBlocks(saved)[0].innerBlocks).toHaveLength(0);
    await page.reload();
    await expect.poll(async () => (await editorState(page))[0]?.name).toBe(dashboard);
    expect((await editorState(page))[0].innerBlocks).toEqual([]);
    expect((await inspect()).editorCustomerCount).toBe(0);
});

test('native Gutenberg insertion seeds four fictional server previews and saves the actual children', async ({ live }) => {
    const { page } = live;
    await openEditor(live, fixture.blankPage.id);
    const before = await inspect();
    expect(before.editorCustomerCount).toBe(0);
    const root = await canvas(page);
    await insertWithStaticLoading(page, root);
    await expect(root.locator('[data-type^="fchub-customer-portal/"]')).toHaveCount(5);
    const inserted = (await editorState(page)).find(block => block.name === dashboard);
    expect(inserted.innerBlocks.map(block => block.name)).toEqual(widgetNames);
    await expect(root.locator('.fcp-widget h3').filter({ hasText: /^Welcome back, Alex Sample$/ })).toBeVisible();
    await expect(root.getByText('INV-SAMPLE-001', { exact: true })).toBeVisible();
    await expect(root.getByText('Sample membership', { exact: true })).toBeVisible();
    await expect(root.getByText('Getting started.pdf', { exact: true })).toBeVisible();
    await expect(root.locator(`[data-type="${dashboard}"]`)).not.toContainText(record.productTitle);
    const samples = live.ledger.filter(row => decodeURIComponent(row.url).includes('/block-renderer/fchub-customer-portal/'));
    expect(new Set(samples.filter(row => row.status === 200).map(row => decodeURIComponent(new URL(row.url).pathname).split('/').at(-1))).size).toBe(4);
    for (const link of await root.locator('.fcp-widget a').all()) {
        expect(await link.evaluate(element => Boolean(element.closest('[inert], [aria-disabled="true"]')))).toBe(true);
    }
    await inertSamples(page, root, live.ledger);
    expect(live.ledger.some(row => row.url.includes('/customer-profile/'))).toBe(false);
    await saveEditor(page);
    const saved = postBlocks(await inspect('post', fixture.blankPage.id)).find(block => block.blockName === dashboard);
    expect(saved.innerBlocks.map(block => block.blockName)).toEqual(widgetNames);
    for (const [index, name] of widgetNames.entries()) {
        const block = await selectBlock(page, name);
        await block.focus();
        await page.keyboard.press('Backspace');
        await expect.poll(async () => (await editorState(page)).find(block => block.name === dashboard)?.innerBlocks.length)
            .toBe(widgetNames.length - index - 1);
    }
    await saveEditor(page);
    const emptied = postBlocks(await inspect('post', fixture.blankPage.id)).find(block => block.blockName === dashboard);
    expect(emptied.innerBlocks).toEqual([]);
    await page.reload();
    await expect.poll(async () => (await editorState(page)).find(block => block.name === dashboard)?.innerBlocks.length).toBe(0);
    expect((await inspect()).editorCustomerCount).toBe(0);
});

test('native editor controls retain unknown sections and saved children across layout, labels, visibility and both move methods', async ({ live }) => {
    const { page } = live;
    const before = postBlocks(await inspect('post', fixture.page.id)).find(block => block.blockName === dashboard);
    await openEditor(live, fixture.page.id);
    await selectBlock(page, dashboard);
    await expect(page.locator('[data-fcp-section-key="future-extension"]')).toContainText('Currently unavailable. Its saved settings are retained.');
    await page.getByLabel('Navigation', { exact: true }).selectOption('tabs');
    await page.getByLabel('Density', { exact: true }).selectOption('compact');
    await page.locator('[data-fcp-section-key="purchase-history"] input[type="text"]').fill('Purchases');
    const reviews = page.locator('[data-fcp-section-key="reviews"]');
    const toggle = reviews.getByRole('checkbox');
    if (await toggle.isChecked()) await toggle.uncheck();
    const profile = page.locator('[data-fcp-section-key="profile"]');
    const keys = () => page.locator('[data-fcp-section-key]').evaluateAll(rows => rows.map(row => row.dataset.fcpSectionKey));
    const keyboardBefore = await keys();
    const profileIndex = keyboardBefore.indexOf('profile');
    expect(profileIndex).toBeGreaterThan(0);
    const up = profile.getByRole('button', { name: /Move .* up/ });
    await up.focus();
    await page.keyboard.press('Enter');
    const keyboardExpected = keyboardBefore.slice();
    keyboardExpected.splice(profileIndex, 1);
    keyboardExpected.splice(profileIndex - 1, 0, 'profile');
    await expect.poll(keys).toEqual(keyboardExpected);
    await expect(profile.locator('button:focus')).toHaveCount(1);
    const dragBefore = await keys();
    const from = dragBefore.indexOf('downloads');
    const to = dragBefore.indexOf('subscriptions');
    const dragExpected = dragBefore.slice();
    dragExpected.splice(from, 1);
    dragExpected.splice(to, 0, 'downloads');
    await page.locator('[data-fcp-section-key="downloads"]').dragTo(page.locator('[data-fcp-section-key="subscriptions"]'));
    await expect.poll(keys).toEqual(dragExpected);
    const root = await canvas(page);
    for (const [name, label, count] of [['recent-orders', 'Orders to show', '2'], ['downloads', 'Downloads to show', '1']]) {
        await selectBlock(page, `fchub-customer-portal/${name}`);
        const input = page.getByRole('spinbutton', { name: label });
        await input.fill(count);
        await input.press('Tab');
    }
    await expect(root.locator('.fcp-widget')).toHaveCount(4);
    await saveEditor(page);
    const saved = postBlocks(await inspect('post', fixture.page.id)).find(block => block.blockName === dashboard);
    expect(saved.attrs.navigation).toBe('tabs');
    expect(saved.attrs.density).toBe('compact');
    expect(saved.attrs.sections.map(section => section.key)).toEqual(dragExpected);
    expect(saved.attrs.sections.find(section => section.key === 'future-extension')).toEqual(fixture.savedUnknownSection);
    expect(saved.attrs.sections.find(section => section.key === 'purchase-history').label).toBe('Purchases');
    expect(saved.attrs.sections.find(section => section.key === 'reviews').visible).toBe(false);
    expect(saved.innerBlocks.map(block => block.blockName)).toEqual(before.innerBlocks.map(block => block.blockName));
    expect(saved.innerBlocks.find(block => block.blockName.endsWith('/recent-orders')).attrs.count).toBe(2);
    expect(saved.innerBlocks.find(block => block.blockName.endsWith('/downloads')).attrs.count).toBe(1);
    await page.reload();
    await selectBlock(page, dashboard);
    await expect(page.getByLabel('Navigation', { exact: true })).toHaveValue('tabs');
    await expect(page.getByLabel('Density', { exact: true })).toHaveValue('compact');
    expect((await editorState(page))[0].attributes.sections).toEqual(saved.attrs.sections);
    expect((await inspect()).editorCustomerCount).toBe(0);
    await buyerView(live, account, async buyer => {
        await expect(buyer.locator('.fcp-layout')).toHaveAttribute('data-navigation', 'tabs');
        await expect(buyer.locator('.fcp-layout')).toHaveAttribute('data-density', 'compact');
        await expect(buyer.locator('.fcp-navigation').getByRole('link', { name: 'Purchases', exact: true })).toHaveAttribute('href', account + 'purchase-history');
        await expect(buyer.locator(`.fcp-navigation a[href$="/reviews"]`)).toHaveCount(0);
        await expect(buyer.locator('.fcp-widget').filter({ has: buyer.getByRole('heading', { name: 'Recent orders', exact: true }) }).locator('li')).toHaveCount(2);
        await expect(buyer.locator('.fcp-widget')).toHaveCount(4);
    });
});
