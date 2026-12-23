import { defineConfig, devices } from '@playwright/test';

const port = process.env.ENSTUDIO_FIXTURE_PORT ?? '47391';
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig({
    testDir: './tests/e2e-enstudio',
    fullyParallel: false,
    workers: 1,
    timeout: 120000,
    reporter: [['list']],
    use: {
        ...devices['Desktop Chrome'],
        baseURL,
        headless: true,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        serviceWorkers: 'block',
    },
});
