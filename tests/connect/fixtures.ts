import { test as base, expect, Page } from '@playwright/test';
import {
	resetPluginData,
	restoreBoardContent,
	deletePrivateMessages,
	alignUserActivityToClock,
} from '../helpers/db';
import { resetToTestNow, resetClock, readContainerClock } from '../helpers/clock';
import { resetLegionApiStub } from '../helpers/legion-api';
import { BOARDS, onBoard } from '../helpers/boards';
import { resetConnectState } from '../helpers/connect';
import { CONNECT_BOARDS } from './global-setup';

/**
 * Every test starts with every board as tests/fixtures.ts leaves board A for the main
 * suite: no plugin data (connections included), the forums as the snapshot has them, and
 * the one clock parked at TEST_NOW.
 *
 * `page` is a browser on board A; `pageB` and `pageC` are browsers of their own on B and
 * C, each with its own cookies.
 */
export const test = base.extend<{ cleanBoards: void; pageB: Page; pageC: Page }>({
	cleanBoards: [
		async ({}, use) => {
			for (const id of CONNECT_BOARDS) {
				await onBoard(id, async () => {
					await resetPluginData();
					await restoreBoardContent();
					await deletePrivateMessages();
					resetLegionApiStub();
					await resetConnectState();
				});
			}
			await moveClock(resetToTestNow);
			await use();
		},
		{ auto: true },
	],
	pageB: async ({ browser }, use) => {
		const context = await browser.newContext({ baseURL: BOARDS.b.baseURL, reducedMotion: 'reduce' });
		await use(await context.newPage());
		await context.close();
	},
	pageC: async ({ browser }, use) => {
		const context = await browser.newContext({ baseURL: BOARDS.c.baseURL, reducedMotion: 'reduce' });
		await use(await context.newPage());
		await context.close();
	},
});

test.afterAll(async () => {
	await moveClock(resetClock);
});

/** Move the clock, and every board's activity stamps with it (see tests/helpers/fixtures.ts). */
async function moveClock(move: () => Promise<void>): Promise<void> {
	await move();
	const now = await readContainerClock();
	for (const id of CONNECT_BOARDS) {
		await onBoard(id, () => alignUserActivityToClock(now));
	}
}

export { expect };
