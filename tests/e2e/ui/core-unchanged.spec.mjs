// Core admin screens look the same with SiteCourier active: no SiteCourier CSS/JS is loaded there, and the computed
// styles of core elements are identical with the plugin active and inactive. Toggles the plugin on Site B via WP-CLI.
import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const WP = fileURLToPath(new URL('../../../dev/wp', import.meta.url));
const wp = (...a) => execFileSync(WP, ['b', ...a], { stdio: 'pipe' }).toString();
const SCREENS = ['/wp-admin/index.php', '/wp-admin/edit.php', '/wp-admin/options-general.php', '/wp-admin/plugins.php'];
const PROPS = ['color', 'background-color', 'font-family', 'font-size', 'line-height', 'margin', 'padding', 'border', 'display', 'width'];
const SELECTORS = ['body', '#wpcontent', '#wpbody-content', '.wrap', '.wrap h1', '#adminmenu', '.button', '.button-primary', 'table.widefat', '.form-table th', '#wpfooter'];

async function snapshot(page, url) {
	await page.goto(url);
	await page.waitForLoadState('networkidle');
	return page.evaluate(({ props, sels }) => {
		const assets = [...document.querySelectorAll('link[rel="stylesheet"], script[src]')].map((e) => e.href || e.src).filter((u) => /sitecourier/i.test(u));
		const styles = {};
		for (const s of sels) {
			const el = document.querySelector(s);
			if (el) {
				const cs = getComputedStyle(el);
				styles[s] = props.map((p) => cs.getPropertyValue(p)).join('|');
			}
		}
		return { assets, styles };
	}, { props: PROPS, sels: SELECTORS });
}

test.describe.configure({ mode: 'serial' });
test('core admin screens are unchanged by SiteCourier', async ({ page }, info) => {
	test.skip(info.project.name !== 'desktop', 'toggles the plugin; run once');
	const on = {};
	for (const u of SCREENS) {
		on[u] = await snapshot(page, u);
		expect.soft(on[u].assets, u + ': SiteCourier assets on a core screen').toEqual([]);
	}
	wp('plugin', 'deactivate', 'sitecourier');
	try {
		for (const u of SCREENS) {
			const off = await snapshot(page, u);
			expect.soft(on[u].styles, u + ': computed styles differ').toEqual(off.styles);
		}
	} finally {
		wp('plugin', 'activate', 'sitecourier');
	}
});
