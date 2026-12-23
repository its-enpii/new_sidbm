import { expect, test } from '@playwright/test';
import fs from 'node:fs';

for (const device of [
    { name: 'desktop', viewport: { width: 1440, height: 900 }, isMobile: false, hasTouch: false },
    { name: 'mobile', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
]) {
    test.describe(device.name, () => {
        test.use({ viewport: device.viewport, isMobile: device.isMobile, hasTouch: device.hasTouch });

        test('real checkout exposes the verified legacy copy', async ({ page }) => {
            await page.goto('/login');
            await page.locator('input[autocomplete="username"]').fill('dev');
            await page.locator('input[autocomplete="current-password"]').fill('password');
            await page.getByRole('button', { name: /Masuk ke Dashboard/i }).click();
            await expect(page).toHaveURL(/\/dashboard$/);

            for (const copy of ['Pemanfaat', 'Proposal Pinjaman', 'Jatuh Tempo', 'Pinjaman Tidak Layak', 'Pendapatan dan Beban', 'Jurnal Terbaru']) {
                await expect(page.locator('body')).toContainText(copy);
            }

            const checks = [
                ['/accounting/journals', ['Jurnal Umum']],
                ['/master-data/members', ['Daftar Penduduk']],
                ['/lending/loans', ['Tahapan Perguliran']],
            ] as const;
            for (const [url, copy] of checks) {
                await page.goto(url);
                for (const value of copy) await expect(page.locator('body')).toContainText(value);
            }

            fs.mkdirSync('/artifacts', { recursive: true });
            await page.goto('/dashboard');
            await expect(page.locator('body')).toContainText('Jurnal Terbaru');
            await page.screenshot({ path: `/artifacts/${device.name}.png`, fullPage: true });
        });
    });
}
