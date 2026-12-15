import { AsyncLocalStorage } from 'node:async_hooks';
import path from 'node:path';
import { AUTH_DIR, BASE_URL, DB, DEVENV_DIR, FORUM_DIR, REPO_ROOT } from './config';

/**
 * The boards the suite can drive.
 *
 * The main suite only ever uses board A, the one bootstrap.sh builds. The Garrison
 * Connect suite links A to B and C, which scripts/connect-env.sh makes as copies of it:
 * each its own container, database, forum directory and logins, reached from the
 * browser on its own port and from the other boards over HTTPS by its network alias.
 *
 * Every helper that touches a board - the database, runPhp(), the fixture map, the
 * cached logins, the 501st API stand-in - asks currentBoard() which one, and that is A
 * unless the call is made inside onBoard(). So a helper written for the main suite works
 * on any board unchanged:
 *
 *   await onBoard('b', () => createEvent({ ... }));
 */

export type BoardId = 'a' | 'b' | 'c';

export interface Board {
	id: BoardId;
	/** Where the browser reaches it. */
	baseURL: string;
	/** Its docker compose service. */
	service: string;
	database: string;
	forumDir: string;
	authDir: string;
	/** What it calls itself (scripts/provision-connect.php). */
	unitName: string;
	/** What the other boards know it by: its HTTPS address inside the network. */
	address: string;
	/** Its fixture users are A's, renamed with this in front (b_trooper1). */
	userPrefix: string;
}

export const BOARDS: Record<BoardId, Board> = {
	a: {
		id: 'a',
		baseURL: BASE_URL,
		service: 'web',
		database: DB.database,
		forumDir: FORUM_DIR,
		authDir: AUTH_DIR,
		unitName: 'Southern Cross Garrison',
		address: 'garrison-a.test',
		userPrefix: '',
	},
	b: {
		id: 'b',
		baseURL: process.env.BASE_URL_B ?? 'http://localhost:8082',
		service: 'web-b',
		database: 'mybb_b',
		forumDir: path.join(REPO_ROOT, 'test-forum-b'),
		authDir: path.join(DEVENV_DIR, 'auth-b'),
		unitName: 'Redback Garrison',
		address: 'garrison-b.test',
		userPrefix: 'b_',
	},
	c: {
		id: 'c',
		baseURL: process.env.BASE_URL_C ?? 'http://localhost:8083',
		service: 'web-c',
		database: 'mybb_c',
		forumDir: path.join(REPO_ROOT, 'test-forum-c'),
		authDir: path.join(DEVENV_DIR, 'auth-c'),
		unitName: 'Bayside Squad',
		address: 'garrison-c.test',
		userPrefix: 'c_',
	},
};

const storage = new AsyncLocalStorage<Board>();

/** The board helpers act on: A, unless inside onBoard(). */
export function currentBoard(): Board {
	return storage.getStore() ?? BOARDS.a;
}

/** Run `work` against another board. */
export function onBoard<T>(id: BoardId, work: () => Promise<T>): Promise<T> {
	return storage.run(BOARDS[id], work);
}

/** A fixture user's name on a board: trooper1 on A is b_trooper1 on B. */
export function boardUser(id: BoardId, username: string): string {
	return `${BOARDS[id].userPrefix}${username}`;
}
