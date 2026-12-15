import {test, expect} from '@playwright/test';
import {base, fixture, setup} from './harness.mjs';

test('duplicate meaningful section filters cannot receive a replayed response', async () => {
    let handler;
    const page = {on() {}, async route(pattern, callback) { handler = callback; }};
    const state = await setup(page);
    const url = new URL('/wp-json/fluent-cart/v2/customer-profile/sections', base);
    url.search = 'filter=profile_sections&filter=unexpected&query_timestamp=123';
    let outcome;
    await handler({
        request: () => ({url: () => url.href, method: () => 'GET', resourceType: () => 'xhr',
            headers: () => ({'x-wp-nonce': fixture.nonce})}),
        abort: async () => { outcome = 'aborted'; },
        fulfill: async () => { outcome = 'fulfilled'; },
    });
    expect(outcome).toBe('aborted');
    expect(state.gets).toEqual([]);
    expect(state.unexpected).toEqual([`GET ${url.href} (unexpected native GET shape)`]);
});
