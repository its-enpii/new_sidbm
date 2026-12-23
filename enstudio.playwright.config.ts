import { defineConfig, devices } from '@playwright/test';
import { spawnSync } from 'node:child_process';

const port = process.env.ENSTUDIO_FIXTURE_PORT ?? ((spawnSync(process.execPath, ['-e', [
    "const net = require('node:net');",
    "const requested = 47391;",
    "const server = net.createServer();",
    "const print = () => { console.log(server.address().port); server.close(); };",
    "server.once('error', () => server.listen(0, '127.0.0.1', print));",
    "server.listen(requested, '127.0.0.1', print);",
].join('')], { encoding: 'utf8' }).stdout ?? '').trim() || '47391');
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig({
    testDir: './tests/e2e-enstudio',
    fullyParallel: false,
    workers: 1,
    timeout: 120000,
    reporter: [['list']],
    webServer: {
        command: 'node "tests/e2e-enstudio/start-fixture.mjs"',
        url: `${baseURL}/login`,
        reuseExistingServer: false,
        timeout: 300000,
        env: { ...process.env, ENSTUDIO_FIXTURE_PORT: port },
    },
    use: {
        ...devices['Desktop Chrome'],
        baseURL,
        headless: true,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        serviceWorkers: 'block',
    },
});
