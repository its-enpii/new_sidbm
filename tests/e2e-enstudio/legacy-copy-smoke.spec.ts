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

        test('real checkout preserves SI DBM terms with adapted wording', async ({ page }) => {
            const responses: string[] = [];
            const requestFailures: string[] = [];
            const consoleErrors: string[] = [];
            page.on('response', (response) => {
                const request = response.request();
                const pathname = new URL(response.url()).pathname;
                if ((request.method() === 'POST' && pathname === '/login') ||
                    (request.method() === 'GET' && pathname === '/dashboard')) {
                    void response.text().then((body) => {
                        responses.push(`${request.method()} ${pathname}: ${response.status()} ${body}`);
                    }).catch((error) => {
                        responses.push(`${request.method()} ${pathname}: ${response.status()} body unavailable — ${error}`);
                    });
                }
            });
            page.on('requestfailed', (request) => {
                requestFailures.push(`${request.method()} ${request.url()} — ${request.failure()?.errorText ?? 'failed'}`);
            });
            page.on('console', (message) => {
                if (message.type() === 'error') consoleErrors.push(message.text());
            });

            await page.goto(fixtureUrl('/login'), { waitUntil: 'domcontentloaded' });
            await page.locator('input[autocomplete="username"]').fill('dev');
            await page.locator('input[autocomplete="current-password"]').fill('password');
            await page.getByRole('button', { name: /Masuk ke Dashboard/i }).click();
            try {
                await page.waitForURL(/\/dashboard/, { timeout: 30000 });
            } catch (error) {
                await page.waitForTimeout(100);
                throw new Error([
                    `Login did not reach dashboard: ${error}`,
                    `URL: ${page.url()}`,
                    `Body: ${await page.locator('body').innerText()}`,
                    `Responses: ${responses.join('\n') || 'none'}`,
                    `Failed requests: ${requestFailures.join('\n') || 'none'}`,
                    `Console errors: ${consoleErrors.join('\n') || 'none'}`,
                ].join('\n'));
            }

            for (const copy of ['Pemanfaat', 'Proposal Pinjaman', 'Jatuh Tempo', 'Pinjaman Tidak Layak', 'Angsuran Hari Ini', 'Pendapatan dan Beban', 'Jurnal Terbaru', 'Panduan Transaksi SI DBM membantu meminimalkan', 'Klik di sini untuk melihat 17 jenis transaksi']) {
                await expect(page.locator('body')).toContainText(copy);
            }
            await expect(page.locator('body')).not.toContainText(/meminimalisir|Klik disini|! tagihan|Status T\b/);
            await expect(page.locator('[data-kpi="proposal"]')).toContainText(/1\s+waiting/);
            await expect(page.locator('[data-kpi="proposal"]')).toContainText(/1\s+tidak layak/);
            await expect(page.locator('[data-kpi="due_today"]')).toContainText(/3\s+menunggak/);
            await expect(page.locator('[data-kpi="proposal"]')).not.toContainText(/1waiting|1tidak layak/);
            await expect(page.locator('[data-kpi="due_today"]')).not.toContainText(/3menunggak/);
            await page.getByRole('button', { name: 'Buka Panduan' }).click();
            for (const label of ['Tarik & Setor Bank', 'Penerimaan Angsuran', 'Pencairan Pinjaman', 'Pembelian Secara Tempo', 'Pembayaran Utang']) {
                await expect(page.locator('body')).toContainText(label);
            }
            await page.keyboard.press('Escape');
            await page.getByRole('button', { name: 'Detail Angsuran' }).click();
            await expect(page.getByRole('heading', { name: 'Detail Angsuran Hari Ini' })).toBeVisible();
            for (const label of ['SPP Pokok', 'SPP Jasa', 'UEP Pokok', 'UEP Jasa', 'PL Pokok', 'PL Jasa', 'Total Angsuran']) {
                await expect(page.locator('body')).toContainText(label);
            }
            await page.keyboard.press('Escape');
            for (const [key, heading] of [['pemanfaat', 'Pinjaman Aktif'], ['proposal', 'Pinjaman'], ['due_today', 'Jatuh Tempo']] as const) {
                await page.locator(`[data-kpi="${key}"]`).click();
                await expect(page.getByRole('heading', { name: heading })).toBeVisible();
                if (key === 'due_today') {
                    const dialog = page.getByRole('dialog');
                    await dialog.getByRole('tab', { name: /Tagihan/ }).click();
                    await expect(dialog).toContainText('Kirim tagihan WhatsApp');
                    await expect(dialog).toContainText('Tanggal Jatuh Tempo');
                    await expect(dialog).toContainText('Nomor Pinjaman');
                }
                await expect(page.locator('[role="dialog"]:visible footer').getByRole('button', { name: 'Tutup', exact: true })).toBeVisible();
                await page.keyboard.press('Escape');
            }
            const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            expect(overflow).toBe(0);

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
