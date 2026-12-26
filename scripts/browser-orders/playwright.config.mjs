import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { defineConfig } from '@playwright/test';

// The same work folder and port as setup.sh.
const work = process.env.BROWSER_ORDERS_WORK || join(process.env.RUNNER_TEMP || tmpdir(), 'cetech-de-browser-orders');
const port = process.env.BROWSER_ORDERS_PORT || '8086';

export default defineConfig({
	testDir: '.',
	testMatch: [ 'orders.spec.mjs', 'momo.spec.mjs' ],
	outputDir: join(work, 'test-results'),
	metadata: { work },
	// One at a time: the tests switch the shop between its Blocks and its Classic checkout.
	workers: 1,
	retries: 0,
	timeout: 60_000,
	expect: { timeout: 15_000 },
	forbidOnly: !!process.env.CI,
	reporter: 'list',
	use: {
		baseURL: `http://127.0.0.1:${port}`,
		actionTimeout: 15_000,
		screenshot: { mode: 'only-on-failure', fullPage: true },
		trace: 'off',
	},
	projects: [
		{ name: 'phone', use: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } },
		{ name: 'desktop', use: { viewport: { width: 1366, height: 900 } } },
	],
	webServer: {
		command: `exec php -d memory_limit=512M -S 127.0.0.1:${port} -t "${join(work, 'site')}"`,
		env: { PHP_CLI_SERVER_WORKERS: '4' },
		url: `http://127.0.0.1:${port}/cart/`,
		timeout: 60_000,
		reuseExistingServer: false,
		stderr: 'ignore',
	},
});
