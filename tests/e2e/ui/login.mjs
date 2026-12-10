// Logs in once (local throwaway dev credentials from dev/setup.sh) and saves the session for all tests.
import { chromium } from '@playwright/test';

export default async function () {
	const b = await chromium.launch();
	const p = await b.newPage({ baseURL: 'http://localhost:8082' });
	await p.goto('/wp-login.php');
	await p.fill('#user_login', 'admin');
	await p.fill('#user_pass', 'admin');
	await Promise.all([p.waitForURL(/wp-admin/), p.click('#wp-submit')]);
	await p.context().storageState({ path: '.auth/admin.json' });
	await b.close();
}
