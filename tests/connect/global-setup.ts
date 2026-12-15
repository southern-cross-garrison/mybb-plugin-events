import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import path from 'node:path';
import { ALL_USERS, captureLoginState } from '../helpers/auth';
import { DEVENV_DIR, REPO_ROOT } from '../helpers/config';
import { resetClock, readContainerClock } from '../helpers/clock';
import { snapshotUserFields, snapshotBoardContent, closeDb } from '../helpers/db';
import { acquireSuiteLock } from '../helpers/suite-lock';
import { installLegionApiStub } from '../helpers/legion-api';
import { BOARDS, BoardId, boardUser, onBoard } from '../helpers/boards';

const run = promisify(execFile);

export const CONNECT_BOARDS: BoardId[] = ['a', 'b', 'c'];

export default async function globalSetup(): Promise<void> {
	acquireSuiteLock();

	await assertBoardsAreUp();

	// Board A from the snapshot, as for the main suite; then B and C rebuilt from the
	// same snapshot, and each given its Garrison Connect identity.
	await run('./scripts/db-restore.sh', [], { cwd: REPO_ROOT, maxBuffer: 64 * 1024 * 1024 });
	await run('./scripts/connect-restore.sh', [], { cwd: REPO_ROOT, maxBuffer: 64 * 1024 * 1024 });

	await resetClock();

	for (const id of CONNECT_BOARDS) {
		await onBoard(id, async () => {
			installLegionApiStub();
			await snapshotUserFields();
			await snapshotBoardContent();
		});
	}
	await closeDb();

	for (const id of CONNECT_BOARDS) {
		fs.rmSync(BOARDS[id].authDir, { recursive: true, force: true });
		await onBoard(id, async () => {
			for (const user of ALL_USERS) {
				await captureLoginState(boardUser(id, user));
			}
		});
	}
}

async function assertBoardsAreUp(): Promise<void> {
	const hint = 'Run ./scripts/bootstrap.sh and then ./scripts/connect-env.sh first.';

	if (!fs.existsSync(path.join(DEVENV_DIR, 'snapshot.sql'))) {
		throw new Error(`Database snapshot missing from ${DEVENV_DIR}. ${hint}`);
	}

	for (const id of CONNECT_BOARDS) {
		const board = BOARDS[id];
		if (!fs.existsSync(path.join(board.forumDir, 'events-fixtures.json'))) {
			throw new Error(`Board ${id.toUpperCase()} is missing from ${board.forumDir}. ${hint}`);
		}
		try {
			const response = await fetch(`${board.baseURL}/garrison_connect.php?action=hello`);
			if (!response.ok) {
				throw new Error(`HTTP ${response.status}`);
			}
		} catch (error) {
			throw new Error(`Could not reach board ${id.toUpperCase()} at ${board.baseURL} (${(error as Error).message}). ${hint}`);
		}
	}

	await readContainerClock();
}
