import { test, expect } from '@playwright/test';

// Only the disposable SQLite panel created by export-password-fixture.php is
// permitted here. Query responses are mocked; settings and real panel data are
// never changed by these notification regressions.
test.describe('Filament error notifications across dashboard requests', () => {
    test.skip(!process.env.ANALYTICS_EXPORT_BROWSER_URL, 'Run against the isolated export browser fixture.');

    const result = {
        columns: [{ key: 'category', label: 'Category', type: 'text' }, { key: 'sales', label: 'Sales', type: 'number' }],
        rows: [{ category: 'Books', sales: 478 }], meta: {},
    };
    const pendingMessage = '\u0646\u062a\u06cc\u062c\u0647 \u0647\u0646\u0648\u0632 \u0622\u0645\u0627\u062f\u0647 \u0646\u06cc\u0633\u062a.';
    const queryMessage = 'The reporting connection is unavailable.';
    const exportMessage = 'Export password must be saved again. <img src=x onerror="window.__notificationXss = true"> & retry';

    for (const mode of ['light', 'dark']) {
        test(`client and server errors use safe, dismissible Filament notifications in ${mode} mode`, async ({ page }, testInfo) => {
            test.setTimeout(300000);
            const pageErrors = [], downloads = [], pendingQueries = [];
            let holdQueries = true;
            page.on('pageerror', error => pageErrors.push(error.message));
            page.on('download', download => downloads.push(download));
            await page.route('**/analytics/api/dashboards/1/widgets/*/query', route => {
                if (holdQueries) { pendingQueries.push(route); return; }
                return route.fulfill({ json: result });
            });
            await page.route('**/analytics/api/dashboards/1/export/zip', route => route.fulfill({
                status: 422,
                json: { message: 'The given data was invalid.', errors: { export: [exportMessage] } },
            }));
            await page.addInitScript(mode => localStorage.setItem('theme', mode), mode);
            await page.goto(process.env.ANALYTICS_EXPORT_BROWSER_URL + '/admin/login');
            await page.locator('input[type=email]').fill('admin@example.com');
            await page.locator('input[type=password]').fill('Browser-test-login!');
            await page.locator('button[type=submit]').click();
            await expect(page).not.toHaveURL(/login/);
            await page.goto(process.env.ANALYTICS_EXPORT_BROWSER_URL + '/admin/analytics/dashboards/1/view');
            await expect.poll(() => pendingQueries.length).toBe(2);
            if (mode === 'dark') await expect(page.locator('html')).toHaveClass(/dark/);
            else await expect(page.locator('html')).not.toHaveClass(/dark/);

            const bar = page.locator('[data-widget="test-bar"]');
            const table = page.locator('[data-widget="test-table"]');
            const notifications = page.locator('.fi-no-notification');
            const dangerNotifications = page.locator('.fi-no-notification.fi-status-danger');
            const downloadFrom = async card => {
                await card.hover();
                await card.locator('[data-action="exportCard"]').click();
            };
            const closeNotification = async () => {
                await notifications.locator('.fi-no-notification-close-btn').click();
                await expect(notifications).toHaveCount(0);
            };

            // A download can be clicked before the query has returned. That
            // client-side failure must reach the same native error UI as HTTP.
            await downloadFrom(bar);
            await expect(dangerNotifications).toHaveCount(1);
            await expect(dangerNotifications).toContainText(pendingMessage);
            await expect(page.locator('.mb-toast')).toHaveCount(0);
            await downloadFrom(table);
            await expect(dangerNotifications).toHaveCount(1);
            await closeNotification();
            await downloadFrom(bar);
            await expect(dangerNotifications).toContainText(pendingMessage);
            await closeNotification();

            // Simultaneous failures from several cards should not create a
            // stack of identical persistent errors.
            holdQueries = false;
            await Promise.all(pendingQueries.map(route => route.fulfill({ status: 422, json: { message: queryMessage } })));
            await expect(dangerNotifications).toHaveCount(1);
            await expect(dangerNotifications).toContainText(queryMessage);
            await expect(page.locator('.mb-canvas .mb-loading')).toHaveCount(0);
            await closeNotification();

            // Successful retries restore the actual chart and table, allowing
            // us to exercise the separate binary-download HTTP error path.
            for (const card of [bar, table]) {
                await card.hover();
                await card.locator('[data-action="refreshCard"]').click();
            }
            await expect(bar.locator('canvas')).toBeVisible();
            await expect(table).toContainText('Books');
            await downloadFrom(bar);
            await expect(dangerNotifications).toHaveCount(1);
            await expect(dangerNotifications).toContainText(exportMessage);
            await expect(dangerNotifications).not.toContainText('The given data was invalid.');
            await expect(dangerNotifications.locator('img')).toHaveCount(0);
            expect(await page.evaluate(() => window.__notificationXss)).toBeUndefined();
            await expect(page.locator('.mb-toast')).toHaveCount(0);
            expect(downloads).toEqual([]);
            await closeNotification();
            await downloadFrom(table);
            await expect(dangerNotifications).toHaveCount(1);
            await expect(dangerNotifications).toContainText(exportMessage);
            await dangerNotifications.screenshot({ path: testInfo.outputPath(`danger-notification-${mode}.png`) });
            expect(pageErrors).toEqual([]);
        });
    }
});