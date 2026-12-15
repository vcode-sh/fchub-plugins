import { test as base, expect } from '@playwright/test';
import { readFileSync, mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { spawn } from 'node:child_process';

const manifestPath = process.env.FCHUB_CP_LIVE_MANIFEST;
if (!manifestPath) throw new Error('The isolated live launcher must provide its private manifest.');
export const fixture = JSON.parse(readFileSync(manifestPath, 'utf8'));
export const origin = new URL(fixture.origin).origin;
export const account = new URL(fixture.page.path.replace(/\/?$/, '/'), origin).href;
export const record = fixture.records;
const knownStaticUrls = new Set([
    'https://fonts.googleapis.com/css2?family=Inter:wght@200;300;400;500;600;700;800;900&display=swap',
    'https://s.w.org/images/block-editor/welcome-canvas.gif',
]);

function safeUrl(value) {
    const url = new URL(value);
    for (const key of [...url.searchParams.keys()]) {
        if (/nonce|password|token|secret|signature|^_data$|^(?:order_)?key$/i.test(key)) url.searchParams.set(key, '[redacted]');
    }
    return url.href;
}

/** Separate PHP process and database connection; never an HTTP diagnostic route. */
export async function inspect(op = 'state', id) {
    return new Promise((resolve, reject) => {
        const child = spawn('docker', ['exec', '-i', '--user', 'www-data', fixture.wordpressContainer, 'php', '/portal-harness/inspect.php'], {
            stdio: ['pipe', 'pipe', 'pipe'],
        });
        let output = '';
        let diagnostic = '';
        child.stdout.on('data', chunk => { output += chunk; });
        child.stderr.on('data', chunk => { diagnostic += chunk; });
        child.on('error', reject);
        child.on('close', code => {
            if (code !== 0) return reject(new Error(`Private inspector failed (${code}): ${diagnostic.slice(0, 300)}`));
            try { resolve(JSON.parse(output)); } catch { reject(new Error('Private inspector did not return JSON.')); }
        });
        child.stdin.end(JSON.stringify({ op, ...(id === undefined ? {} : { id }) }));
    });
}

/** Every context owns a real request ledger and closes even when an assertion fails. */
export const test = base.extend({
    live: async ({ browser }, use, info) => {
        const contexts = [];
        const ledger = [];
        const external = [];
        const knownBlockedStatic = [];
        const errors = [];
        async function newSession() {
            const context = await browser.newContext({ serviceWorkers: 'block' });
            contexts.push(context);
            context.on('response', response => ledger.push({
                case: info.title, method: response.request().method(), url: safeUrl(response.url()), status: response.status(),
            }));
            context.on('requestfailed', request => ledger.push({
                case: info.title, method: request.method(), url: safeUrl(request.url()), status: null,
            }));
            context.on('page', page => page.on('pageerror', error => errors.push(error.message)));
            await context.route('**/*', async route => {
                const request = route.request();
                if (new URL(request.url()).origin !== origin) {
                    const entry = { case: info.title, method: request.method(), url: safeUrl(request.url()), status: null };
                    if (request.method() === 'GET' && knownStaticUrls.has(request.url())) knownBlockedStatic.push(entry);
                    else external.push(entry);
                    return route.abort('blockedbyclient');
                }
                return route.continue();
            });
            return { page: await context.newPage(), context };
        }
        try {
            await use({ ...await newSession(), ledger, newSession });
            expect(external, 'No browser request may leave the private runtime.').toEqual([]);
            expect(errors, 'Real browser execution must have no uncaught errors.').toEqual([]);
        } finally {
            if (info.status !== info.expectedStatus) {
                const controls = [];
                for (const context of contexts) for (const page of context.pages()) for (const frame of page.frames()) {
                    controls.push({ frame: frame.name(), buttons: await frame.locator('button').evaluateAll(buttons => buttons.map(button => ({
                        label: button.getAttribute('aria-label'), text: button.textContent.slice(0, 120),
                    }))).catch(() => []) });
                }
                const controlsPath = info.outputPath('control-labels.json');
                mkdirSync(dirname(controlsPath), { recursive: true });
                writeFileSync(controlsPath, JSON.stringify(controls, null, 2));
                await info.attach('control-labels', { path: controlsPath, contentType: 'application/json' });
            }
            await Promise.all(contexts.map(context => context.close()));
            const ledgerPath = info.outputPath('request-ledger.json');
            mkdirSync(dirname(ledgerPath), { recursive: true });
            writeFileSync(ledgerPath, JSON.stringify([...ledger, ...external], null, 2));
            const boundaryPath = info.outputPath('browser-boundary.json');
            writeFileSync(boundaryPath, JSON.stringify({ knownBlockedStatic, unexpectedExternal: external, uncaughtErrors: errors }, null, 2));
            await info.attach('request-ledger', {
                path: ledgerPath, contentType: 'application/json',
            });
            await info.attach('browser-boundary', { path: boundaryPath, contentType: 'application/json' });
        }
    },
});
export { expect };

export async function login(live, identity = 'buyer', destination = account) {
    const { page, context } = live;
    const credentials = fixture.users[identity];
    await page.goto(`${origin}/wp-login.php?redirect_to=${encodeURIComponent(destination)}`);
    await page.locator('#user_login').fill(credentials.login);
    await page.locator('#user_pass').fill(credentials.password);
    await Promise.all([
        page.waitForURL(destination),
        page.locator('#wp-submit').click(),
    ]);
    expect((await context.cookies()).some(cookie => cookie.name.startsWith('wordpress_logged_in_'))).toBe(true);
}

export async function openAccount(page, path = '') {
    await page.goto(account + path);
    await hydrated(page);
}

export async function hydrated(page) {
    await expect(page.locator('[data-wp-router-region="fchub-customer-portal"]')).toBeVisible();
    const pending = page.locator('[data-wp-bind--hidden="!context.ready"]');
    if (await pending.count()) await expect(pending.first()).not.toHaveAttribute('hidden');
}

export async function submit(page, suffix, action) {
    const [response] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'POST'
            && new URL(response.url()).pathname.endsWith(suffix)),
        action(),
    ]);
    expect(response.status(), `The native ${suffix} response must succeed.`).toBe(200);
    return response;
}

export async function expand(form) {
    const details = form.locator('xpath=ancestor::details[1]');
    if (await details.count() && await details.getAttribute('open') === null) await details.locator(':scope > summary').click();
}

export async function nonce(page) {
    const value = await page.locator('script[type="application/json"]').evaluateAll(scripts => {
        for (const script of scripts) {
            try {
                const value = JSON.parse(script.textContent).config?.['fchub/customer-portal']?.nonce;
                if (value) return value;
            } catch { /* Other native JSON script nodes are irrelevant. */ }
        }
        return null;
    });
    expect(typeof value).toBe('string');
    expect(value.length).toBeGreaterThan(0);
    return value;
}

export const addressForm = (page, operation, type, id = '') => page.locator(
    `form[data-wp-key="${operation}:${id}:${type}"]`,
);
export const byId = (rows, id) => rows.find(row => Number(row.id) === Number(id));
export const widget = (page, heading) => page.locator('.fcp-widget').filter({
    has: page.getByRole('heading', { level: 3, name: heading, exact: true }),
});

export async function editorState(page) {
    return page.evaluate(() => {
        const blocks = globalThis.wp?.data?.select('core/block-editor')?.getBlocks?.() || [];
        const serialise = block => ({ name: block.name, attributes: block.attributes, innerBlocks: block.innerBlocks.map(serialise) });
        return blocks.map(serialise);
    });
}

export async function openEditor(live, id) {
    await login(live, 'editor', `${origin}/wp-admin/post.php?post=${id}&action=edit`);
    const { page } = live;
    await expect(page.locator('#editor')).toBeVisible();
    await expect.poll(() => page.evaluate(() => Boolean(globalThis.wp?.data?.select('core/block-editor')))).toBe(true);
    const welcomeActive = await page.evaluate(() => wp.data.select('core/edit-post').isFeatureActive('welcomeGuide'));
    if (welcomeActive) {
        await page.getByRole('dialog', { name: 'Welcome to the editor', exact: true })
            .getByRole('button', { name: 'Close', exact: true }).click();
    }
    if (id === fixture.blankPage.id) {
        await page.getByRole('dialog', { name: 'Choose a pattern', exact: true })
            .getByRole('button', { name: 'Close', exact: true }).click();
    }
}

export async function saveEditor(page) {
    const button = page.getByRole('button', { name: /^(Save|Update|Publish)$/ }).first();
    await button.click();
    const publish = page.locator('.editor-post-publish-panel').getByRole('button', { name: 'Publish', exact: true });
    if (await publish.isVisible()) await publish.click();
    await expect.poll(() => page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty())).toBe(false);
    await expect.poll(() => page.evaluate(() => wp.data.select('core/editor').isSavingPost())).toBe(false);
}

export function postBlocks(post) {
    return post.blocks ?? post.parsed;
}
