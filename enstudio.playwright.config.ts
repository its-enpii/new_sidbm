import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: './tests/e2e-enstudio',
    fullyParallel: false,
    workers: 1,
    timeout: 120000,
    reporter: [['list']],
    webServer: {
        command: 'node "tests/e2e-enstudio/start-fixture.mjs"',
        url: 'http://127.0.0.1:47391/login',
        reuseExistingServer: false,
        timeout: 120000,
    },
    use: {
        ...devices['Desktop Chrome'],
        baseURL: 'http://127.0.0.1:47391',
        headless: true,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        serviceWorkers: 'block',
    },
});
