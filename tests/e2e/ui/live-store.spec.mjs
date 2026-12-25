// 0.5.0: "Live store" preset, its suggestion, and the dry-run report. Fixture orders on site A only (order_fixture.php).
import { execFileSync } from 'node:child_process';
import { test, expect } from '@playwright/test';

const APP = '/wp-admin/admin.php?page=sitecourier';
const fx = (site, ...args) => execFileSync('../../../dev/wp', [site, 'eval-file', '/var/www/html/wp-content/plugins/sitecourier/tests/e2e/order_fixture.php', ...args], { encoding: 'utf8' });

test.beforeAll(() => {
	['a', 'b'].forEach((s) => fx(s, 'mode', 'posts'));
	fx('a', 'orders', '2026-02-01,2026-02-02,2026-02-03');
	fx('b', 'orders', '2026-02-01');
	fx('b', 'broken');
});
test.afterAll(() => { ['a', 'b'].forEach((s) => fx(s, 'off')); });

function watch(page) {
	const errs = [];
	page.on('console', (m) => { if (m.type() === 'error') { errs.push('console: ' + m.text()); } });
	page.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
	return errs;
}
const fits = (page) => page.evaluate(() => document.getElementById('sitecourier-app').scrollWidth <= document.getElementById('sitecourier-app').clientWidth);

async function step2(page, dir) {
	await page.goto(APP + '#/migrate?dir=' + dir);
	const app = page.locator('#sitecourier-app');
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	return { app, live: app.locator('label.sf-radio', { hasText: 'Live store' }) };
}

test('suggested with orders on the destination, never selected, sends themes and plugins only', async ({ page }, info) => {
	const errs = watch(page);
	const { app, live } = await step2(page, 'push');
	await expect(live).toContainText('Suggested The destination has 3 orders.');
	await expect(live.locator('input')).not.toBeChecked();
	await expect(app.locator('input[name="preset"]:checked')).toHaveCount(1);
	expect(await fits(page)).toBe(true);
	await page.screenshot({ path: `test-results/live-store-${info.project.name}.png`, fullPage: true });
	await live.locator('input').check();
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	await expect(app.locator('.sf-plan')).not.toContainText('database');
	const req = page.waitForRequest((r) => r.method() === 'POST' && /jobs/.test(decodeURIComponent(r.url())) && !!r.postData() && r.postData().includes('components'));
	await app.getByRole('button', { name: 'Check first (dry run)' }).click();
	expect((await req).postDataJSON().components).toEqual({ db: false, tables: null, files: { themes: true, plugins: true } });
	await expect(app.getByText('Dry run — nothing was changed')).toBeVisible();
	await expect(app.getByRole('heading', { name: 'Report' })).toBeVisible({ timeout: 60000 });
	expect(errs).toEqual([]);
});

test('pull counts the orders of this site', async ({ page }) => {
	const errs = watch(page);
	const { live } = await step2(page, 'pull');
	await expect(live).toContainText('The destination has 1 order.');
	await expect(live.locator('input')).not.toBeChecked();
	expect(errs).toEqual([]);
});

test('dry-run report: order warning, serialized label and counts, still a sample', async ({ page }, info) => {
	test.setTimeout(90000);
	const errs = watch(page);
	const { app } = await step2(page, 'push');
	await app.locator('label.sf-radio', { hasText: 'Database only' }).locator('input').check();
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	await app.getByRole('button', { name: 'Check first (dry run)' }).click();
	await app.locator('summary', { hasText: 'Replacement preview' }).click({ timeout: 60000 });
	await expect(app).toContainText('2 destination orders are newer than the latest order on the source');
	await expect(app).toContainText('use a files-only push');
	await expect(app).toContainText('Sample only: taken from the first rows of a few tables.');
	await expect(app).toContainText(/Serialized values in the sample: \d+\. Cannot be parsed, so left unchanged: 1\./);
	await expect(app.locator('.sf-diff .sf-tag', { hasText: /^Serialized$/ }).first()).toBeVisible();
	await expect(app.getByRole('progressbar')).toHaveCount(0); // hidden once finished
	expect(await fits(page)).toBe(true);
	await page.screenshot({ path: `test-results/dry-run-report-${info.project.name}.png`, fullPage: true });
	// From the finished check straight to the confirm step, with the same selection.
	await app.getByRole('button', { name: 'Continue to confirm' }).click();
	await expect(app.getByRole('heading', { name: 'Confirm and start' })).toBeVisible();
	await expect(app.locator('.sf-plan')).toContainText('Replace the whole database on sitea.localtest.me.');
	await expect(app.getByRole('button', { name: 'Start migration' })).toBeDisabled();
	expect(errs).toEqual([]);
});
