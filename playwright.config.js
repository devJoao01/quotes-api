import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/playwright/api',
    fullyParallel: false,
    forbidOnly: Boolean(process.env.CI),
    retries: 0,
    workers: 1,
    timeout: 30_000,
    outputDir: './test-results',
    reporter: [
        ['list'],
        ['html', { outputFolder: 'playwright-report', open: 'never' }],
    ],
    use: {
        baseURL: process.env.PLAYWRIGHT_BASE_URL || 'http://localhost:8082',
        extraHTTPHeaders: {
            Accept: 'application/json',
        },
        trace: 'retain-on-failure',
    },
});
