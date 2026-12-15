import { defineConfig } from '@playwright/test';

// Native account links contain nonces; retain only the redacted request ledger.
process.env.PLAYWRIGHT_NO_COPY_PROMPT = '1';

export default defineConfig({
    testDir: './tests/live',
    projects: process.env.FCHUB_CP_LIVE_PHASE === 'incompatible'
        ? [{ name: 'incompatible', testMatch: 'fallback.spec.mjs' }]
        : [
            { name: 'frontend', testMatch: /frontend.*\.spec\.mjs/ },
            { name: 'editor', testMatch: /editor.*\.spec\.mjs/, dependencies: ['frontend'] },
        ],
    workers: 1,
    retries: 0,
    timeout: 90_000,
    expect: { timeout: 15_000 },
    outputDir: `./test-results/live/${process.env.FCHUB_CP_LIVE_PHASE || 'normal'}`,
    reporter: 'list',
    use: {
        browserName: 'chromium', headless: true, viewport: { width: 1440, height: 1000 },
        serviceWorkers: 'block', trace: 'off', video: 'off', screenshot: 'off',
        actionTimeout: 15_000, navigationTimeout: 20_000,
    },
});
