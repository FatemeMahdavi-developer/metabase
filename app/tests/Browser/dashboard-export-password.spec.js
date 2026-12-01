import { test, expect } from '@playwright/test';
import fs from 'node:fs/promises';
import { resultCsv } from '../../resources/js/analytics/export-csv.js';

test('standalone CSV preserves Persian, BOM, CRLF, quotes and formula protection', () => {
    expect(resultCsv({
        columns: [{ key: 'text', label: 'متن' }, { key: 'number', label: 'عدد' }],
        rows: [{ text: '=SUM(1,2)', number: -3 }, { text: 'a"b,\n', number: null }],
    })).toBe('\uFEFF"متن","عدد"\r\n"\'=SUM(1,2)","-3"\r\n"a""b,\n",""');
});

test.describe('encrypted dashboard CSV download', () => {
    // Settings writes must target the disposable fixture, never a user's panel.
    test.skip(!process.env.ANALYTICS_EXPORT_BROWSER_URL, 'Run against an isolated export-password-fixture.php server.');
    const password = 'Browser-test-export!';
    const result = {
        columns: [{ key: 'category', label: 'دسته‌بندی', type: 'text' }, { key: 'sales', label: 'فروش', type: 'number' }],
        rows: [{ category: 'پوشاک', sales: 312 }, { category: 'کتاب', sales: 478 }], meta: {},
    };

    for (const mode of ['light', 'dark']) {
        test(`chart and table download encrypted CSV immediately in ${mode} mode`, async ({ page }, testInfo) => {
            test.setTimeout(300000);
            const errors = [], downloads = [], formCalls = [], exportRequests = [];
            page.on('pageerror', error => errors.push(error.message));
            page.on('download', download => downloads.push(download));
            page.on('request', request => {
                if (request.method() !== 'POST') return;
                if (request.url().includes('/livewire/update')) {
                    for (const component of request.postDataJSON()?.components || []) {
                        formCalls.push(...(component.calls || []).filter(call => call.method === 'openWorkbenchForm'));
                    }
                }
                if (request.url().endsWith('/dashboards/1/export/zip')) exportRequests.push(request.postDataJSON());
            });
            await page.route('**/analytics/api/dashboards/1/widgets/*/query', route => route.fulfill({ json: result }));
            await page.addInitScript(mode => localStorage.setItem('theme', mode), mode);
            await page.goto(process.env.ANALYTICS_EXPORT_BROWSER_URL + '/admin/login');
            await page.locator('input[type=email]').fill('admin@example.com');
            await page.locator('input[type=password]').fill('Browser-test-login!');
            await page.locator('button[type=submit]').click();
            await expect(page).not.toHaveURL(/login/);
            await page.goto(process.env.ANALYTICS_EXPORT_BROWSER_URL + '/admin/analytics/settings');
            await page.locator('[id="data.export_password"]').fill(password);
            await page.locator('[id="data.export_password_confirmation"]').fill(password);
            await page.locator('form').getByRole('button', { name: 'ذخیره', exact: true }).click();
            await expect(page.getByText('رمز خروجی ذخیره شد.', { exact: true })).toBeVisible();
            await page.goto(process.env.ANALYTICS_EXPORT_BROWSER_URL + '/admin/analytics/dashboards/1/view');
            await expect(page.locator('.mb-canvas')).toContainText('متن فارسی برای بررسی خروجی CSV');
            await expect(page.locator('[data-action="exportDashboardSvg"]')).toHaveCount(0);
            await expect(page.locator('.mb-canvas .mb-loading')).toHaveCount(0);

            for (const display of ['bar', 'table']) {
                const card = page.locator(`[data-widget="test-${display}"]`);
                await card.hover();
                const downloaded = page.waitForEvent('download', { timeout: 120000 });
                await card.locator('[data-action="exportCard"]').click();
                const download = await downloaded;
                const file = testInfo.outputPath(`${display}-download-${mode}.zip`);
                await download.saveAs(file);
                const contents = await fs.readFile(file);
                expect(download.suggestedFilename().endsWith('.zip')).toBe(true);
                // The download is a ZIP with an encrypted entry. Backend tests
                // independently verify AES encryption and correct/wrong passwords.
                expect(contents.subarray(0, 4).toString('hex')).toBe('504b0304');
                expect(contents.readUInt16LE(6) & 1).toBe(1);
                expect(contents.includes(Buffer.from('پوشاک', 'utf8'))).toBe(false);
                expect(contents.includes(Buffer.from(password, 'utf8'))).toBe(false);
                await expect(page.locator('#analytics-native-form-body:visible')).toHaveCount(0);
                expect(exportRequests.at(-1)).toEqual({ widget_key: `test-${display}`, csv: resultCsv(result) });
                expect(formCalls).toEqual([]);
            }
            expect(downloads).toHaveLength(2);
            expect(exportRequests).toHaveLength(2);
            expect(errors).toEqual([]);
        });
    }
});
