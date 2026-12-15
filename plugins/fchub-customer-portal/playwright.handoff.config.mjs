import {defineConfig} from '@playwright/test';

export default defineConfig({
    testDir: './tests/handoff',
    testMatch: '**/*.spec.mjs',
    workers: 1,
    retries: 0,
    outputDir: './test-results/handoff',
    reporter: 'list',
    use: {
        browserName: 'chromium', headless: true, viewport: {width: 1440, height: 1000},
        serviceWorkers: 'block', screenshot: 'only-on-failure', trace: 'retain-on-failure',
    },
});
