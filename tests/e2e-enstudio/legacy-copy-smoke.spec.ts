import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

test('real checkout exposes the verified legacy copy', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[name="identifier"]').fill('dev');
    await page.locator('input[name="password"]').fill('password');
    await page.getByRole('button', { name: /masuk ke dashboard/i }).click();
    await expect(page).toHaveURL(/\/dashboard$/);

    const dashboard = await page.locator('body').innerText();
    for (const copy of ['Pemanfaat', 'Proposal Pinjaman', 'Jatuh Tempo', 'Pinjaman Tidak Layak', 'Pendapatan dan Beban', 'Jurnal Terbaru']) {
        expect(dashboard).toContain(copy);
    }

    const checks = [
        ['/accounting/journals', ['Jurnal Umum']],
        ['/master-data/members', ['Daftar Penduduk']],
        ['/lending/loans', ['Tahapan Perguliran']],
    ];
    for (const [url, copy] of checks) {
        await page.goto(url);
        const body = await page.locator('body').innerText();
        for (const value of copy) expect(body).toContain(value);
    }

    const artifacts = path.resolve('artifacts');
    fs.mkdirSync(artifacts, { recursive: true });
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/dashboard');
    await page.screenshot({ path: path.join(artifacts, 'desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: path.join(artifacts, 'mobile.png'), fullPage: true });
});
