// Captures the wordpress.org listing screenshots (screenshot-N.png, matching readme.txt "== Screenshots ==").
// Usage: node screenshots.mjs <job-id-with-roll-back>   (run from tests/e2e/ui after `npx playwright test` created .auth/)
import { chromium } from '@playwright/test';

const out = new URL('../../../.wordpress-org/', import.meta.url).pathname;
const job = process.argv[2];
const b = await chromium.launch();
const ctx = await b.newContext({ baseURL: 'http://localhost:8082', storageState: '.auth/admin.json', viewport: { width: 1440, height: 900 }, deviceScaleFactor: 1 });
const p = await ctx.newPage();
const app = '/wp-admin/admin.php?page=sitecourier';
const ready = async () => { await p.waitForFunction(() => !/Loading…/.test(document.getElementById('sitecourier-app').textContent)); await p.addStyleTag({ content: '.update-nag,.notice,#wpfooter{display:none!important}' }); await p.waitForTimeout(300); };
const shot = async (n) => p.screenshot({ path: `${out}screenshot-${n}.png` });

await p.goto(`${app}#/`); await ready(); await shot(1);

await p.goto(`${app}#/migrate?fresh=1`); await ready();
await p.getByRole('button', { name: 'Next' }).click();
await p.locator('input[name=preset]').nth(4).check(); await ready();
await p.getByText('Leave out spam comments').click();
await p.getByText('Leave out post revisions').click();
await p.getByText('Leave out spam comments').scrollIntoViewIfNeeded();
await p.evaluate(() => window.scrollBy(0, -260)); await shot(2);

await p.goto(`${app}#/jobs/${job}`); await ready(); await shot(3);
await p.goto(`${app}#/backups`); await ready(); await p.getByText('Your backups', { exact: true }).evaluate((e) => { e.scrollIntoView({ block: 'start' }); window.scrollBy(0, -50); }); await p.waitForTimeout(200); await shot(4);

await p.goto(`${app}#/replace`); await ready();
await p.locator('input[placeholder="Find"]').fill('http://old-agency-domain.test');
await p.locator('input[placeholder="Replace with"]').fill('https://www.example.com');
await shot(5);
await b.close();
console.log('saved to', out);
