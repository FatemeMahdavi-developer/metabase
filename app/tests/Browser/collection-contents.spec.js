import { test, expect } from '@playwright/test';
import { api } from './helpers/native-analytics.js';
import fs from 'node:fs';
import path from 'node:path';

const collectionIndex = '/admin/analytics/collections';
const tableRows = page => page.locator('.fi-ta tbody tr[wire\\:key]');
const rowFor = (page, type, id) => page.locator(`.fi-ta tbody tr[wire\\:key$=".table.records.${type}:${id}"]`);
const search = page => page.locator('.fi-ta-search-field input');
const typeOfRow = key => key.match(/\.table\.records\.(report|dashboard):/)?.[1];


async function loginToCollections(page) {
    const credentials = process.env.ANALYTICS_PASSWORD
        ? { email: process.env.ANALYTICS_EMAIL || 'admin@example.com', password: process.env.ANALYTICS_PASSWORD }
        : JSON.parse(fs.readFileSync(path.resolve('../.tools/admin.json'), 'utf8').replace(/^\uFEFF/, ''));
    page.on('dialog', dialog => dialog.type() === 'beforeunload' ? dialog.accept() : dialog.dismiss());
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await page.locator('input[type=email]').fill(credentials.email);
    await page.locator('input[type=password]').fill(credentials.password);
    await page.locator('button[type=submit]').click({ noWaitAfter: true });
    await expect(page).not.toHaveURL(/login/, { timeout: 90000 });
    await page.goto(collectionIndex, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.fi-ta')).toBeVisible();
    await page.waitForFunction(() => window.Alpine && window.Livewire);
}

async function updateSearch(page, value) {
    const update = page.waitForResponse(response => {
        if (!response.url().includes('/livewire/update') || response.request().method() !== 'POST') return false;
        return response.request().postDataJSON()?.components?.some(component => component.updates?.tableSearch === value);
    }, { timeout: 90000 });
    await search(page).fill(value);
    expect((await update).ok()).toBe(true);
}
async function closeSidebar(page) {
    await page.evaluate(() => window.Alpine?.store('sidebar')?.close());
    await expect(page.locator('.fi-sidebar-close-overlay')).not.toBeVisible();
}

async function setTheme(page, mode) {
    if (!await page.locator('.fi-theme-switcher').isVisible()) {
        await page.getByRole('button', { name: 'منوی کاربر', exact: true }).click();
    }
    await page.locator('.fi-theme-switcher').getByRole('button', {
        name: mode === 'dark' ? 'حالت تیره' : 'حالت روشن', exact: true,
    }).click();
    if (mode === 'dark') await expect(page.locator('html')).toHaveClass(/dark/);
    else await expect(page.locator('html')).not.toHaveClass(/dark/);
}

async function chooseType(page, value) {
    const trigger = page.locator('.fi-ta-filters-dropdown .fi-dropdown-trigger button');
    await trigger.click();
    const filters = page.locator('.fi-ta-filters:visible');
    await expect(filters).toBeVisible();
    const choices = filters.locator('.choices');
    if (value) {
        await choices.locator('.choices__inner').click();
        const option = choices.locator('.choices__item--choice[data-value="' + value + '"]');
        await expect(option).toBeVisible();
        await option.click();
    } else {
        await choices.locator('.choices__button').click();
    }
    await expect(filters.locator('select')).toHaveValue(value);
    await expect.poll(async () => {
        const keys = await tableRows(page).evaluateAll(rows => rows.map(row => row.getAttribute('wire:key')));
        return keys.length > 0 && (!value || keys.every(key => typeOfRow(key) === value));
    }).toBe(true);
    await page.locator('h1').click();
    await expect(filters).not.toBeVisible();
}

function membership(library, folder) {
    const inFolder = item => String(item.folder_id) === String(folder.id);
    return {
        reports: library.reports.filter(inFolder),
        dashboards: library.dashboards.filter(inFolder),
    };
}

function savedItems(library, folder) {
    const items = membership(library, folder);
    return Object.fromEntries(Object.entries(items).map(([kind, records]) => [kind,
        records.map(({ id, folder_id, name, description, updated_at, query_definition, visualization_settings, settings }) => ({
            id, folder_id, name, description, updated_at, query_definition, visualization_settings, settings,
        })).sort((a, b) => a.id - b.id),
    ]));
}

for (const mode of ['light', 'dark']) {
    test(`collection contents show existing reports and dashboards with native Filament controls in ${mode} mode`, async ({ page }, testInfo) => {
        test.setTimeout(420000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await loginToCollections(page);
        const library = await api(page, 'library');
        const mixed = library.folders.filter(folder => {
            const items = membership(library, folder);
            return items.reports.length && items.dashboards.length;
        });
        const folder = mixed.find(folder => Number(folder.id) === 1) || mixed[0];
        expect(folder, 'The read-only check requires an existing collection containing both item types.').toBeTruthy();
        const items = membership(library, folder);
        const report = items.reports[0];
        const dashboard = items.dashboards[0];
        const original = savedItems(library, folder);
        const contentsUrl = `${collectionIndex}/${folder.id}`;
        await setTheme(page, mode);

        for (const width of [1440, 390]) {
            await page.setViewportSize({ width, height: width === 390 ? 844 : 1050 });
            await page.goto(collectionIndex, { waitUntil: 'domcontentloaded' });
            await closeSidebar(page);
            await expect(page.locator('.fi-ta')).toBeVisible();
            await expect(page.locator('#analytics-studio')).toHaveCount(0);
            const folderRow = page.locator(`.fi-ta tbody tr[wire\\:key$=".table.records.${folder.id}"]`);
            await expect(folderRow).toBeVisible();
            const contents = folderRow.getByRole('link', { name: 'محتوای مجموعه', exact: true });
            await expect(contents).toHaveAttribute('href', new RegExp(`${contentsUrl}$`));
            await expect(folderRow.getByRole('link', { name: 'گزارش‌های مجموعه', exact: true })).toHaveCount(0);
            await expect(folderRow.getByRole('link', { name: 'داشبوردهای مجموعه', exact: true })).toHaveCount(0);
            await contents.click({ noWaitAfter: true });
            await expect(page).toHaveURL(new RegExp(`${contentsUrl}$`));
            await closeSidebar(page);
            await expect(page.locator('h1')).toHaveText(folder.name);
            await expect(page.locator('.fi-header-subheading')).toHaveText('گزارش‌ها و داشبوردهای این مجموعه');
            await expect(page.locator('.fi-ta')).toBeVisible();
            await expect(page.locator('#analytics-studio')).toHaveCount(0);
            await expect(page.locator('.fi-ta thead')).toContainText('نام');
            await expect(page.locator('.fi-ta thead')).toContainText('نوع');
            await expect(page.locator('.fi-ta thead')).toContainText('آخرین تغییر');
            await expect(search(page)).toBeVisible();
            await expect(rowFor(page, 'report', report.id)).toBeVisible();
            await expect(rowFor(page, 'dashboard', dashboard.id)).toBeVisible();

            await updateSearch(page, report.name);
            await expect(rowFor(page, 'report', report.id)).toBeVisible();
            await expect(rowFor(page, 'report', report.id).locator('.fi-badge')).toHaveText('گزارش');
            await expect(rowFor(page, 'report', report.id).getByRole('link', { name: 'باز کردن', exact: true }))
                .toHaveAttribute('href', new RegExp(`/admin/analytics/reports/${report.id}$`));
            await updateSearch(page, dashboard.name);
            await expect(rowFor(page, 'dashboard', dashboard.id)).toBeVisible();
            await expect(rowFor(page, 'dashboard', dashboard.id).locator('.fi-badge')).toHaveText('داشبورد');
            await expect(rowFor(page, 'dashboard', dashboard.id).getByRole('link', { name: 'باز کردن', exact: true }))
                .toHaveAttribute('href', new RegExp(`/admin/analytics/dashboards/${dashboard.id}$`));
            await updateSearch(page, '');
            await expect(search(page)).toHaveValue('');

            await chooseType(page, 'report');
            await expect(tableRows(page).first().locator('.fi-badge')).toHaveText('گزارش');
            await chooseType(page, 'dashboard');
            await expect(tableRows(page).first().locator('.fi-badge')).toHaveText('داشبورد');
            await chooseType(page, '');
            await expect(page.locator('.fi-ta-filters-indicators')).not.toBeVisible();
            await expect(rowFor(page, 'report', report.id)).toBeVisible();
            await expect(rowFor(page, 'dashboard', dashboard.id)).toBeVisible();

            const tableBounds = await page.locator('.fi-ta').boundingBox();
            expect(tableBounds.x).toBeGreaterThanOrEqual(0);
            expect(tableBounds.x + tableBounds.width).toBeLessThanOrEqual(width + 1);
            await page.screenshot({ path: testInfo.outputPath(`collection-contents-${mode}-${width}.png`), fullPage: true });
            const back = page.getByRole('link', { name: 'بازگشت به مجموعه‌ها', exact: true });
            await expect(back).toHaveAttribute('href', new RegExp(`${collectionIndex}$`));
            await back.click({ noWaitAfter: true });
            await expect(page).toHaveURL(new RegExp(`${collectionIndex}$`));
        }

        expect(savedItems(await api(page, 'library'), folder)).toEqual(original);
        expect(errors).toEqual([]);
        await testInfo.attach('existing-collection.json', { body: JSON.stringify({
            id: folder.id, name: folder.name, reports: items.reports.length, dashboards: items.dashboards.length,
        }), contentType: 'application/json' });
    });
}
