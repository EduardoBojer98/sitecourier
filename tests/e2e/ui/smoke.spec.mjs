import { test, expect } from '@playwright/test';

const APP = '/wp-admin/admin.php?page=sitecourier';

// Collect console errors and uncaught page errors; call take() to read and reset them.
function watch(page) {
	let errs = [];
	page.on('console', (m) => { if (m.type() === 'error') { errs.push('console: ' + m.text()); } });
	page.on('pageerror', (e) => errs.push('pageerror: ' + e.message));
	return () => { const e = errs; errs = []; return e; };
}

async function check(page, take, name) {
	await expect(page.locator('#sitecourier-app')).not.toContainText('Loading…', { timeout: 20000 });
	await expect.soft(page.locator('#sitecourier-app h1').first(), name + ': h1').toBeVisible();
	await expect.soft(page.locator('.sf-notice--danger'), name + ': danger notice').toHaveCount(0);
	expect.soft(take(), name + ': console/page errors').toEqual([]);
}

test('every nav page loads cleanly', async ({ page }) => {
	const take = watch(page);
	await page.goto(APP);
	await check(page, take, 'dashboard');
	const names = await page.locator('nav.sf-nav a').allTextContents();
	expect(names.length).toBeGreaterThan(5);
	for (const name of names) {
		const menu = page.locator('.sf-nav__toggle'); // one Menu button on small screens
		if (await menu.isVisible()) { await menu.click(); }
		await page.locator('nav.sf-nav a', { hasText: new RegExp('^' + name.trim() + '$') }).click();
		await expect(page.locator('nav.sf-nav a[aria-current="page"]')).toHaveText(name.trim());
		await check(page, take, name);
	}
});

test('first job detail opens', async ({ page }) => {
	const take = watch(page);
	await page.goto(APP + '#/jobs');
	await expect(page.locator('#sitecourier-app')).not.toContainText('Loading…', { timeout: 20000 });
	const first = page.locator('#sitecourier-app table a[href^="#/jobs/"]').first();
	test.skip(!(await first.count()), 'no jobs on this site');
	await first.click();
	await expect(page).toHaveURL(/#\/jobs\/\d+/);
	await check(page, take, 'job detail');
});

test('migrate wizard steps (nothing is started)', async ({ page }) => {
	const take = watch(page);
	await page.goto(APP + '#/migrate?fresh=1');
	const app = page.locator('#sitecourier-app');
	await expect(app).not.toContainText('Loading…', { timeout: 20000 });
	await expect(app.getByRole('heading', { name: 'Which way do you want to copy?' })).toBeVisible();
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	await expect(app.getByRole('heading', { name: 'What do you want to copy?' })).toBeVisible();

	for (const p of ['Everything', 'Database only', 'Media only', 'Themes & plugins', 'Live store']) {
		await app.locator('label.sf-radio', { hasText: p }).locator('input').check();
		await expect(app.locator('input[name="preset"]:checked')).toBeVisible();
	}
	await app.locator('label.sf-radio', { hasText: 'Custom selection' }).locator('input').check();
	await expect(app.locator('legend', { hasText: /^Database$/ })).toBeVisible();
	await expect(app.locator('legend', { hasText: /^Files$/ })).toBeVisible();

	// Themes off hides its sub-options, on shows them again.
	const themes = app.locator('label.sf-check', { hasText: /^Themes/ }).locator('input');
	const themeSub = app.locator('.sf-sub:has(input[name="sub-themes"])');
	await expect(themeSub).toBeVisible();
	await themes.uncheck();
	await expect(themeSub).toBeHidden();
	await themes.check();
	await expect(themeSub).toBeVisible();

	// Choose plugins -> checklist with a "selected" count.
	await app.locator('label.sf-radio', { hasText: 'Choose plugins' }).locator('input').check();
	await expect(app.locator('.sf-sub .sf-checklist input').first()).toBeVisible();
	await expect(app.getByText(/\d+ of \d+ plugins selected/)).toBeVisible();

	// Back to step 1 works (Back button, then step 2 reachable again via the stepper).
	await app.getByRole('button', { name: 'Back', exact: true }).click();
	await expect(app.getByRole('heading', { name: 'Which way do you want to copy?' })).toBeVisible();
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	await app.getByRole('button', { name: 'Next', exact: true }).click();
	await expect(app.getByRole('heading', { name: 'What will happen' })).toBeVisible();
	await page.locator('.sf-step__btn', { hasText: 'What to copy' }).click();
	await expect(app.getByRole('heading', { name: 'What do you want to copy?' })).toBeVisible();

	expect(take(), 'console/page errors').toEqual([]);
});
