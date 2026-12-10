import { defineConfig } from '@playwright/test';

export default defineConfig({
	testDir: '.',
	testMatch: '*.spec.mjs',
	globalSetup: './login.mjs',
	workers: 1,
	reporter: 'list',
	use: { baseURL: 'http://localhost:8082', storageState: '.auth/admin.json', trace: 'retain-on-failure', screenshot: 'only-on-failure' },
	projects: [
		{ name: 'desktop', use: { viewport: { width: 1280, height: 800 } } },
		{ name: 'mobile-375', use: { viewport: { width: 375, height: 800 } } },
	],
});
