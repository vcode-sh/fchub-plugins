import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';

const generated = new URL('./generated/', import.meta.url);
const data = JSON.parse(readFileSync(new URL('manifest.json', generated), 'utf8'));
const widget = (page, title) => page.locator('.fcp-widget').filter({ has: page.getByRole('heading', { level: 3, name: title, exact: true }) });

async function load(page) {
    await page.route('**/*', route => route.abort());
    await page.setContent(readFileSync(new URL('home.html', generated), 'utf8'));
}

test('real nested Home preserves fixture identity, metadata, count and native links', async ({ page }) => {
    await load(page);
    await expect(page.locator('.fcp-widget')).toHaveCount(4);
    await expect(page.getByRole('heading', { level: 3, name: `Welcome back, ${data.customerName} Customer`, exact: true })).toBeVisible();
    await expect(page.locator('.fcp-widget img, .fcp-widget svg[onload]')).toHaveCount(0);
    await expect(page.locator('[data-home-freeform="before"]')).toHaveText('Saved before widgets');
    await expect(page.locator('[data-home-freeform="after"]')).toHaveText('Saved after widgets');
    const orders = widget(page, 'Recent orders');
    const subscriptions = widget(page, 'Active subscriptions');
    const downloads = widget(page, 'Downloads');
    await expect(orders.locator('li')).toHaveCount(1);
    await expect(orders).toContainText(data.productTitle);
    await expect(orders).toContainText('CONTRACT-1');
    await expect(orders).toContainText('12.00');
    await expect(orders).toContainText('Completed');
    await expect(orders.getByRole('link', { name: 'CONTRACT-1', exact: true })).toHaveAttribute('href', new RegExp(`/order/${data.orderUuid}$`));
    await expect(subscriptions.locator('li')).toHaveCount(1);
    await expect(subscriptions).toContainText('Next billing');
    await expect(subscriptions.locator('a[href*="/subscription/"]')).toHaveAttribute('href', new RegExp(`/subscription/${data.subscriptionUuid}$`));
    await expect(downloads.locator('li')).toHaveCount(1);
    await expect(downloads).toContainText('Contract file');
    const download = downloads.getByRole('link', { name: 'Download', exact: true });
    expect(await download.getAttribute('href')).toMatch(/^https?:\/\//);
    expect(await download.getAttribute('href')).not.toBe('#');
    await expect(download).not.toHaveAttribute('data-wp-on--click');
    for (const [region, label, path] of [[orders, 'View all orders', 'purchase-history'],
        [subscriptions, 'View all subscriptions', 'subscriptions'], [downloads, 'View all downloads', 'downloads']]) {
        const link = region.getByRole('link', { name: label, exact: true });
        await expect(link).toHaveAttribute('href', new RegExp(`/${path}$`));
        await expect(link).toHaveAttribute('data-wp-on--click', 'actions.navigate');
    }
});

test('widgets fit a narrow container at a wide viewport and a phone viewport', async ({ page }) => {
    await load(page);
    await page.locator('.acceptance-container').evaluate(element => { element.style.width = '360px'; });
    expect(await page.evaluate(() => innerWidth)).toBe(1440);
    for (const width of [360, 320]) {
        if (width === 320) {
            await page.setViewportSize({ width: 368, height: 900 });
            await page.locator('.acceptance-container').evaluate(element => { element.style.width = 'auto'; });
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        const overflows = await page.locator('.fcp-widget').evaluateAll(elements => elements.map(element => {
            const rect = element.getBoundingClientRect();
            const container = element.closest('.acceptance-container').getBoundingClientRect();
            return {width: rect.width, overflow: element.scrollWidth > element.clientWidth + 1,
                contained: rect.left >= container.left - 1 && rect.right <= container.right + 1};
        }));
        expect(overflows).toHaveLength(4);
        expect(overflows.every(item => item.width > 0 && !item.overflow && item.contained)).toBe(true);
    }
});

test('widget links keep visible keyboard focus without perpetual animation', async ({ page }) => {
    await load(page);
    const link = widget(page, 'Recent orders').getByRole('link', { name: 'CONTRACT-1', exact: true });
    await link.focus();
    await page.keyboard.press('Tab');
    const focused = page.locator(':focus');
    await expect(focused).toHaveText('View all orders');
    const focus = await focused.evaluate(element => ({ visible: element.matches(':focus-visible'),
        style: getComputedStyle(element).outlineStyle, width: parseFloat(getComputedStyle(element).outlineWidth) }));
    expect(focus.visible).toBe(true);
    expect(focus.style).not.toBe('none');
    expect(focus.width).toBeGreaterThan(0);
    expect(await page.locator('.fcp-widget').evaluateAll(elements => elements.some(element =>
        [element, ...element.querySelectorAll('*')].some(node => {
            const css = getComputedStyle(node);
            return css.animationName !== 'none' && css.animationIterationCount.split(',').some(value => value.trim() === 'infinite');
        })))).toBe(false);
});
