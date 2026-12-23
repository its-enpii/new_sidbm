import { expect, test as baseTest } from '@playwright/test';
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const port = process.env.ENSTUDIO_FIXTURE_PORT ?? '47391';
const fixtureRoot = process.cwd();
const fixtureUrl = (pathname: string) => `http://127.0.0.1:${port}${pathname}`;

const test = baseTest.extend<{}, { fixture: void }>({
    fixture: [async ({}, use) => {
        const allowedEnvironment = ['PATH', 'HOME', 'TMPDIR', 'LANG'];
        const env = Object.fromEntries(allowedEnvironment
            .filter((key) => process.env[key] !== undefined)
            .map((key) => [key, process.env[key]]));
        env.ENSTUDIO_FIXTURE_PORT = port;

        const child = spawn(process.execPath, ['tests/e2e-enstudio/start-fixture.mjs'], {
            cwd: fixtureRoot,
            env,
            detached: true,
            stdio: ['ignore', 'pipe', 'pipe'],
        });
        let output = '';
        child.stdout.on('data', (chunk) => { output += chunk.toString(); });
        child.stderr.on('data', (chunk) => { output += chunk.toString(); });

        const started = Date.now();
        while (Date.now() - started < 300000) {
            if (child.exitCode !== null) break;
            try {
                const response = await fetch(fixtureUrl('/login'));
                if (response.ok) {
                    try {
                        await use();
                    } finally {
                        if (child.exitCode === null) {
                            try { process.kill(-child.pid!, 'SIGTERM'); } catch { child.kill('SIGTERM'); }
                        }
                    }
                    return;
                }
            } catch {
                // The fixture is still starting.
            }
            await new Promise((resolve) => setTimeout(resolve, 500));
        }

        if (child.exitCode === null) {
            try { process.kill(-child.pid!, 'SIGKILL'); } catch { child.kill('SIGKILL'); }
        }
        const lines = output.trim().split('\n');
        throw new Error(`Fixture failed to start (exit code ${child.exitCode ?? 'timeout'}):\n${lines.slice(-80).join('\n')}`);
    }, { scope: 'worker', auto: true, timeout: 300000 }],
});

for (const device of [
    { name: 'desktop', viewport: { width: 1440, height: 900 }, isMobile: false, hasTouch: false },
    { name: 'mobile', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
]) {
    test.describe(device.name, () => {
        test.use({ viewport: device.viewport, isMobile: device.isMobile, hasTouch: device.hasTouch });

        test('real checkout exposes the verified legacy copy', async ({ page }) => {
            await page.goto(fixtureUrl('/login'));
            await page.locator('input[autocomplete="username"]').fill('dev');
            await page.locator('input[autocomplete="current-password"]').fill('password');
            await page.getByRole('button', { name: /Masuk ke Dashboard/i }).click();
            await expect(page).toHaveURL(fixtureUrl('/dashboard'));

            for (const copy of ['Pemanfaat', 'Proposal Pinjaman', 'Jatuh Tempo', 'Pinjaman Tidak Layak', 'Pendapatan dan Beban', 'Jurnal Terbaru']) {
                await expect(page.locator('body')).toContainText(copy);
            }

            const checks = [
                ['/accounting/journals', ['Jurnal Umum']],
                ['/master-data/members', ['Daftar Penduduk']],
                ['/lending/loans', ['Tahapan Perguliran']],
            ] as const;
            for (const [url, copy] of checks) {
                await page.goto(fixtureUrl(url));
                for (const value of copy) await expect(page.locator('body')).toContainText(value);
            }

            fs.mkdirSync('/artifacts', { recursive: true });
            await page.goto(fixtureUrl('/dashboard'));
            await expect(page.locator('body')).toContainText('Jurnal Terbaru');
            await page.screenshot({ path: `/artifacts/${device.name}.png`, fullPage: true });
        });
    });
}
