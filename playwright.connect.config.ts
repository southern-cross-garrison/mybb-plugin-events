import { defineConfig, devices } from '@playwright/test';
import { assertNoRunInFlight } from './tests/helpers/suite-lock';

// The same lock as the main suite: both restore board A's database and move the one
// clock every board reads, so a run of each at once would wreck the other.
assertNoRunInFlight();

const BASE_URL = process.env.BASE_URL ?? 'http://localhost:8080';

/**
 * The Garrison Connect suite: boards A, B and C linked to each other (see
 * scripts/connect-env.sh, which has to have been run first, and tests/helpers/boards.ts).
 *
 *   npx playwright test -c playwright.connect.config.ts
 */
export default defineConfig({
	testDir: './tests/connect',
	globalSetup: './tests/connect/global-setup.ts',
	globalTeardown: './tests/connect/global-teardown.ts',
	outputDir: './.devenv/test-results-connect',

	fullyParallel: false,
	workers: 1,

	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	// A step can wait on one board calling another and that one calling back.
	timeout: 60_000,
	expect: { timeout: 10_000 },

	reporter: process.env.CI
		? [['list'], ['html', { outputFolder: '.devenv/playwright-report-connect', open: 'never' }], ['github']]
		: [['list'], ['html', { outputFolder: '.devenv/playwright-report-connect', open: 'never' }]],

	use: {
		baseURL: BASE_URL,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'off',
		actionTimeout: 40_000,
		reducedMotion: 'reduce',
	},

	projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
