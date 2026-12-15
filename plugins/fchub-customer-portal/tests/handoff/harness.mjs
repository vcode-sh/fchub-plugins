import {expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {extension} from './extension.mjs';

export const fixture = JSON.parse(readFileSync(new URL('./generated/manifest.json', import.meta.url)));
export const base = fixture.baseUrl;
export const manage = `subscription/${fixture.subscriptionUuid}?fcp=manage`;

const states = new WeakMap();
export async function finish(page, title) {
    const state = states.get(page);
    if (!state) return;
    await clean(page, state);
    console.log('Replay evidence ' + JSON.stringify({test: title,
        nativeGets: state.gets.map(get => get.key), documentLoads: state.documents.length,
        unexpected: state.unexpected.length, pageErrors: state.errors.length, consoleErrors: state.consoleErrors.length}));
}

export async function setup(page, options = {}) {
    const state = {unexpected: [], errors: [], consoleErrors: [], gets: [], documents: []};
    page.on('console', message => { if (message.type() === 'error') state.consoleErrors.push(message.text()); });
    states.set(page, state);
    page.on('pageerror', error => state.errors.push(error.message));
    await page.route('**/*', async route => {
        const request = route.request(), url = new URL(request.url());
        const reject = reason => {
            state.unexpected.push(`${request.method()} ${url.href} (${reason})`);
            return route.abort('blockedbyclient');
        };
        if (url.origin !== new URL(base).origin || request.method() !== 'GET') return reject('network boundary');
        if (fixture.assets[url.pathname]) {
            const asset = fixture.assets[url.pathname];
            return route.fulfill({contentType: asset.contentType, body: Buffer.from(asset.base64, 'base64')});
        }
        const rest = '/wp-json/fluent-cart/v2/customer-profile/';
        const suffix = url.pathname.slice(rest.length);
        const responseKey = suffix === `subscriptions/${fixture.subscriptionUuid}` ? 'subscription'
            : suffix === 'profile' ? 'profile'
            : suffix === 'sections' ? 'sections' : null;
        if (url.pathname.startsWith(rest) && responseKey) {
            const meaningful = [...url.searchParams.keys()].filter(key => key !== 'query_timestamp'
                && !(responseKey === 'sections' && key === 'filter'));
            const filters = url.searchParams.getAll('filter');
            if (meaningful.length || request.resourceType() !== 'xhr'
                || (responseKey === 'sections' && (filters.length !== 1 || filters[0] !== 'profile_sections'))) {
                return reject('unexpected native GET shape');
            }
            state.gets.push({key: responseKey, headers: request.headers()});
            return route.fulfill({contentType: 'application/json', ...fixture.responses[responseKey],
                body: JSON.stringify(fixture.responses[responseKey].body)});
        }
        const path = url.pathname.slice(new URL(base).pathname.length).replace(/\/$/, '');
        if (request.resourceType() !== 'document' || !url.pathname.startsWith(new URL(base).pathname)) {
            return reject('not an exported document');
        }
        let key = path === 'subscriptions' ? 'ownedSubscriptions'
            : path === `order/${fixture.orderUuid}` ? 'ownedOrder'
            : path === 'handoff-extension' ? 'custom'
            : path === `subscription/${fixture.subscriptionUuid}` ? (options.explicit ? 'nativeExplicit' : 'nativeManage')
            : path === 'profile' ? (options.explicit ? 'nativeProfileExplicit' : 'nativeProfile') : null;
        if (!key) return reject('unknown document');
        state.documents.push(url.href);
        let html = fixture.documents[key];
        if (key.startsWith('native')) {
            let script = options.extension ? extension : '';
            if (options.nonArray) script += `wp.hooks.addFilter('fluent_cart/customer_portal/routes', 'handoff/non-array', () => null, ${options.nonArray});`;
            html = html.replace(/(<script\b[^>]*id="fchub-cp-fluentcart-bridge-js"[^>]*><\/script>)/, `$1<script>${script}</script>`);
        }
        return route.fulfill({contentType: 'text/html', body: html});
    });
    return state;
}

export async function mounted(page, path = manage) {
    await page.goto(base + path);
    await expect(page.locator('#subscription-details-title')).toBeVisible();
    await expect(page.locator('.fct-customer-dashboard-single-subcription-wrap')).toContainText('Contract Download');
    await expect(page.locator('[data-fluent-cart-customer-profile-app]')).toHaveCount(1);
}

export async function ownedHydrated(page) {
    const path = Object.keys(fixture.assets).find(path => path.endsWith('/blocks/dashboard/navigation.js'));
    await expect.poll(() => page.evaluate(async path => {
        const {visited} = await import(path);
        return visited.has(location.href);
    }, path)).toBe(true);
}

export async function clean(page, state) {
    expect(state.unexpected).toEqual([]);
    expect(state.errors).toEqual([]);
    expect(state.consoleErrors).toEqual([]);
    for (const get of state.gets) expect(get.headers['x-wp-nonce']).toBe(fixture.nonce);
}
