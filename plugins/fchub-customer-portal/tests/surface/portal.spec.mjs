import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';

const generated = new URL('./generated/', import.meta.url);
const manifest = JSON.parse(readFileSync(new URL('manifest.json', generated), 'utf8'));

async function load(page, view) {
    // These are exported documents, not a simulated server. No signed link or remote asset is fetched.
    await page.route('**/*', route => route.abort());
    await page.setContent(readFileSync(new URL(`${view}.html`, generated), 'utf8'));
}

async function colours(locator) {
    return locator.evaluate(element => {
        const css = getComputedStyle(element);
        return { text: css.color, background: css.backgroundColor };
    });
}

async function noPageOverflow(page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}

test('real order list and detail expose ordinary owned links and escaped product text', async ({ page }) => {
    await load(page, 'sidebar');
    await expect(page.locator('.fcp-table')).toContainText('CONTRACT-1');
    await expect(page.locator('.fcp-table')).toContainText(manifest.productTitle);
    await expect(page.locator('.fcp-table img')).toHaveCount(0);
    const order = page.locator(`.fcp-table a[href$="/order/${manifest.orderUuid}"]`);
    await expect(order).toHaveCount(1);
    expect(await order.getAttribute('href')).toMatch(/^https?:\/\//);
    await expect(page.locator('.fcp-layout')).toHaveAttribute('data-navigation', 'sidebar');
    expect(await page.locator('.fcp-navigation ul').evaluate(element => getComputedStyle(element).flexDirection)).toBe('column');
    await noPageOverflow(page);
    await load(page, 'detail');
    await expect(page.locator('.fcp-content')).toContainText(manifest.productTitle);
    await expect(page.locator('.fcp-content')).toContainText('Transactions');
    await expect(page.locator('.fcp-content')).toContainText('1 Contract Street');
    await noPageOverflow(page);
});

test('tabs and narrow container respond independently of the wide viewport', async ({ page }) => {
    await load(page, 'tabs');
    await expect(page.locator('.fcp-layout')).toHaveAttribute('data-navigation', 'tabs');
    expect(await page.locator('.fcp-navigation ul').evaluate(element => getComputedStyle(element).flexDirection)).toBe('row');
    await noPageOverflow(page);
    await load(page, 'sidebar');
    await page.locator('.acceptance-container').evaluate(element => { element.style.width = '600px'; });
    expect(await page.evaluate(() => innerWidth)).toBe(1440);
    expect(await page.locator('.fcp-navigation ul').evaluate(element => getComputedStyle(element).flexDirection)).toBe('row');
    const widths = await page.locator('.fcp-layout').evaluate(element => ({
        layout: element.getBoundingClientRect().width,
        content: element.querySelector('.fcp-content').getBoundingClientRect().width,
    }));
    expect(Math.abs(widths.layout - widths.content)).toBeLessThan(2);
    await noPageOverflow(page);
});

test('native block colour overrides reach root, active navigation and real buttons', async ({ page }) => {
    await load(page, 'colours');
    expect(await colours(page.locator('.fcp-dashboard'))).toEqual({ text: 'rgb(18, 52, 86)', background: 'rgb(241, 245, 249)' });
    const active = await colours(page.locator('.fcp-nav-link[aria-current]'));
    expect(active.text).toBe('rgb(18, 52, 86)');
    expect(active.background).not.toBe(active.text);
    expect(active.background).not.toBe('rgb(34, 68, 102)');
    expect(await colours(page.locator('button[type="submit"]'))).toEqual({ text: 'rgb(255, 255, 255)', background: 'rgb(34, 68, 102)' });
    await load(page, 'home');
    await expect(page.locator('.fcp-content')).toContainText('Saved Home child');
    expect(await colours(page.locator('.wp-block-button__link'))).toEqual({ text: 'rgb(255, 255, 255)', background: 'rgb(34, 68, 102)' });
});

test('live theme roles and classic fallback keep foreground distinct from background', async ({ page }) => {
    await load(page, 'sidebar');
    const computed = await page.locator('.fcp-dashboard').evaluate(element => {
        const css = getComputedStyle(element);
        const probe = document.createElement('span');
        probe.style.color = 'var(--fcp-text)';
        probe.style.backgroundColor = 'var(--fcp-surface)';
        element.append(probe);
        const roles = { text: getComputedStyle(probe).color, background: getComputedStyle(probe).backgroundColor };
        probe.remove();
        return { actual: { text: css.color, background: css.backgroundColor }, roles };
    });
    expect(computed.actual).toEqual(computed.roles);
    expect(computed.actual.text).not.toBe(computed.actual.background);
    await load(page, 'classic');
    for (const selector of ['.fcp-dashboard', '.fcp-nav-link[aria-current]', '.fcp-actions .wp-element-button']) {
        const values = await colours(page.locator(selector));
        expect(values.text).not.toBe(values.background);
        expect(values.background).not.toBe('rgba(0, 0, 0, 0)');
    }
});

test('keyboard focus remains visible and portal has no perpetual animation', async ({ page }) => {
    await load(page, 'sidebar');
    await page.keyboard.press('Tab');
    const focused = page.locator(':focus');
    await expect(focused).toHaveCount(1);
    expect(await focused.evaluate(element => element.matches(':focus-visible'))).toBe(true);
    const outline = await focused.evaluate(element => ({ style: getComputedStyle(element).outlineStyle, width: getComputedStyle(element).outlineWidth }));
    expect(outline.style).not.toBe('none');
    expect(parseFloat(outline.width)).toBeGreaterThan(0);
    expect(await page.locator('.fcp-dashboard').evaluate(element => [element, ...element.querySelectorAll('*')].some(node => {
        const css = getComputedStyle(node);
        return css.animationName !== 'none' && css.animationIterationCount.split(',').some(value => value.trim() === 'infinite');
    }))).toBe(false);
});
