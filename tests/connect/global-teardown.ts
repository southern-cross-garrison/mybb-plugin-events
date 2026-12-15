import { resetClock, readContainerClock } from '../helpers/clock';
import { alignUserActivityToClock, closeDb } from '../helpers/db';
import { releaseSuiteLock } from '../helpers/suite-lock';
import { onBoard } from '../helpers/boards';
import { CONNECT_BOARDS } from './global-setup';

/** Every board back on the real clock, browsable. See tests/global-teardown.ts. */
export default async function globalTeardown(): Promise<void> {
	try {
		await resetClock();
		const now = await readContainerClock();
		for (const id of CONNECT_BOARDS) {
			await onBoard(id, () => alignUserActivityToClock(now));
		}
	} finally {
		await closeDb();
		releaseSuiteLock();
	}
}
