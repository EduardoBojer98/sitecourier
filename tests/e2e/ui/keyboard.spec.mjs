import { test, expect } from '@playwright/test';

// Keyboard paths of the admin UI. Nothing is changed on the site: every dialog is cancelled.
const APP = '/wp-admin/admin.php?page=sitecourier';
const ready = (page) => expect(page.locator('#sitecourier-app')).not.toContainText('Loading…', { timeout: 20000 });

test('skip link and focus move to the page heading', async ({ page }) => {
	await page.goto(APP);
	await ready(page);
	const skip = page.locator('.sf-skip');
	await skip.focus();
	await expect(skip).toBeVisible();
	await page.keyboard.press('Enter');
	await expect(page.locator('#sf-main h1')).toBeFocused();

	const menu = page.locator('.sf-nav__toggle');
	if (await menu.isVisible()) {
		await menu.focus();
		await page.keyboard.press('Enter');
		await expect(menu).toHaveAttribute('aria-expanded', 'true');
	}
	await page.locator('nav.sf-nav a', { hasText: /^Backups$/ }).click();
	await ready(page);
	await expect(page.locator('#sf-main h1')).toHaveText('Backups');
	await expect(page.locator('#sf-main h1')).toBeFocused();
	await expect(page).toHaveTitle(/^Backups ‹ /);
});

test('backups: menu and restore dialog work with the keyboard', async ({ page }) => {
	await page.goto(APP + '#/backups');
	await ready(page);
	const menu = page.locator('.sf-menu').first();
	test.skip(!(await menu.count()), 'no backups on this site');

	// No two solid red buttons in a row: Restore is outlined, Delete lives in the menu.
	await expect(page.locator('tbody tr').first().locator('> td .sf-actions--row > .sf-btn--danger')).toHaveCount(0);
	expect(await page.locator('tbody tr').count()).toBeLessThanOrEqual(10);

	const summary = menu.locator('summary');
	await summary.focus();
	await page.keyboard.press('Enter');
	await expect(menu.locator('.sf-menu__list')).toBeVisible();
	await page.keyboard.press('Escape');
	await expect(menu.locator('.sf-menu__list')).toBeHidden();
	await expect(summary).toBeFocused();

	// A dialog opened from the menu returns focus to the menu button (the item is hidden by then).
	await summary.click();
	await menu.getByRole('button', { name: 'Delete' }).click();
	await expect(page.getByRole('dialog')).toBeVisible();
	await page.keyboard.press('Escape');
	await expect(page.getByRole('dialog')).toBeHidden();
	await expect(summary).toBeFocused();

	const restore = page.locator('tbody tr').first().getByRole('button', { name: /^Restore backup #\d+$/ });
	test.skip(!(await restore.count()), 'first backup is not available');
	await restore.focus();
	await page.keyboard.press('Enter');
	const dlg = page.getByRole('dialog');
	await expect(dlg).toBeVisible();
	await expect(dlg.getByRole('textbox')).toBeFocused();
	await expect(dlg.getByRole('button', { name: 'Restore', exact: true })).toBeDisabled();
	// Focus stays inside the dialog.
	for (let i = 0; i < 4; i++) { await page.keyboard.press('Tab'); }
	expect(await dlg.evaluate((d) => d.contains(document.activeElement))).toBe(true);
	await page.keyboard.press('Escape');
	await expect(dlg).toBeHidden();
	await expect(restore).toBeFocused();
});

test('migrate wizard: keyboard through the steps, step announced', async ({ page }) => {
	await page.goto(APP + '#/migrate?fresh=1');
	await ready(page);
	await expect(page.locator('.sf-route')).toBeVisible();
	const next = page.getByRole('button', { name: 'Next', exact: true });
	await next.focus();
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: 'What do you want to copy?' })).toBeVisible();
	await expect(page.locator('.sf-sr[role="status"]')).toHaveText(/Step 2 of 4/);
	await page.getByRole('button', { name: 'Next', exact: true }).focus();
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: 'What will happen' })).toBeVisible();
	await expect(page.locator('.sf-plan li').first()).toBeVisible();
	await page.getByRole('button', { name: 'Skip the check' }).focus();
	await page.keyboard.press('Enter');
	await expect(page.getByRole('heading', { name: 'Confirm and start' })).toBeVisible();
	await expect(page.getByRole('button', { name: 'Start migration' })).toBeDisabled();
});
