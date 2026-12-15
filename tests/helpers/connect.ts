import fs from 'node:fs';
import path from 'node:path';
import { Page } from '@playwright/test';
import { runPhp, runScheduledTask } from './container';
import { execute, getSetting, query, queryOne, T } from './db';
import { BOARDS, BoardId, boardUser, currentBoard, onBoard } from './boards';
import { setSettings } from './settings';
import { loginAs, loginToAdminCp, BoardUser, FixtureUser } from './auth';
import { RowDataPacket } from 'mysql2/promise';

/**
 * Garrison Connect helpers, for the suite in tests/connect.
 */

/** MyBB booted the way the endpoint boots it, as the board's administrator. */
const PREAMBLE = `
$lang->set_language($mybb->settings['bblanguage']);
$lang->load('messages');
$mybb->user = get_user(1);
require_once MYBB_ROOT.'inc/plugins/events/inc/events_connect_api.php';
events_connect_boot_context();
`;

/** Run PHP on a board with the Garrison Connect code loaded. */
export function connectPhp(board: BoardId, snippet: string): Promise<string> {
	return onBoard(board, () => runPhp(PREAMBLE + snippet));
}

/**
 * Connect two boards the quick way: the same calls the Admin CP makes, without the
 * clicking. For tests about what a connection does rather than how one is made.
 *
 * @returns each side's connection id
 */
export async function connectBoards(from: BoardId, to: BoardId): Promise<{ from: number; to: number }> {
	const requested = await connectPhp(
		from,
		`
$lookup = events_connect_lookup('${BOARDS[to].address}');
if(!$lookup['ok']) { echo "LOOKUP_FAILED:".$lookup['error']; exit; }
$result = events_connect_request($lookup['base_url'], $lookup['info']);
echo $result['ok'] ? "ID:".$result['peer']['id'] : "REQUEST_FAILED:".$result['error'];
`
	);
	const fromId = Number(requested.match(/ID:(\d+)/)?.[1]);
	if (!fromId) {
		throw new Error(`Could not ask ${to.toUpperCase()} to connect: ${requested}`);
	}

	const approved = await connectPhp(
		to,
		`
$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "address = '${BOARDS[from].address}' AND status = 'awaiting'"));
$result = events_connect_approve($peer);
echo "ID:".$peer['id']." STATUS:".$result['peer']['status'];
`
	);
	const toId = Number(approved.match(/ID:(\d+)/)?.[1]);
	if (!approved.includes('STATUS:active')) {
		throw new Error(`Could not approve ${from.toUpperCase()}'s request: ${approved}`);
	}

	return { from: fromId, to: toId };
}

/** A board's connection rows, newest first. */
export function connections(board: BoardId): Promise<RowDataPacket[]> {
	return onBoard(board, () =>
		query<RowDataPacket>(`SELECT * FROM ${T('event_plugin_connect_peers')} ORDER BY id DESC`)
	);
}

/** A board's connection with another, the newest if there are several. */
export function connectionWith(board: BoardId, other: BoardId): Promise<RowDataPacket | null> {
	return onBoard(board, () =>
		queryOne<RowDataPacket>(
			`SELECT * FROM ${T('event_plugin_connect_peers')} WHERE address = ? ORDER BY id DESC LIMIT 1`,
			[BOARDS[other].address]
		)
	);
}

/**
 * Put the Garrison Connect settings back to what scripts/provision-connect.php set, and
 * forget when the task last checked in with the other boards. Run on every board before
 * each test; the tables are emptied with the rest of the plugin's.
 *
 * That includes the logos: this board's own, and its copies of other boards' - which the
 * emptied connection rows no longer name. Deleted from inside the container as the web
 * server's user, for the reason tests/helpers/units.ts gives.
 */
export async function resetConnectState(): Promise<void> {
	await execute(`DELETE FROM ${T('datacache')} WHERE title = 'events_connect'`);

	if ((await getSetting('events_unit_logo')) !== '') {
		await setSettings({ events_unit_logo: '' });
	}

	if (boardLogos().length > 0) {
		await runPhp(
			`require_once MYBB_ROOT.'inc/plugins/events/inc/events_units.php'; events_delete_all_unit_logos();`,
			{ user: 'www-data' }
		);
	}
}

/** The logo files the current board holds, by name. */
export function boardLogos(): string[] {
	const dir = path.join(currentBoard().forumDir, 'uploads/events');
	return fs.existsSync(dir) ? fs.readdirSync(dir).filter((name) => name.startsWith('unit_')) : [];
}

/** Turn a board's plugin off or on, as if an administrator had deactivated it. */
export async function setPluginActive(board: BoardId, active: boolean): Promise<void> {
	await onBoard(board, () =>
		runPhp(`
$plugins_cache = $cache->read('plugins');
if(${active ? 'true' : 'false'}) { $plugins_cache['active']['events'] = 'events'; }
else { unset($plugins_cache['active']['events']); }
$cache->update('plugins', $plugins_cache);
echo "ok";
`)
	);
}

/** Log a fixture user into a board in this browser. */
export function loginOn(page: Page, board: BoardId, user: FixtureUser): Promise<void> {
	return onBoard(board, () => loginAs(page, boardUser(board, user) as BoardUser));
}

/** Open a board's Admin CP as its administrator, on its Garrison Connect tab. */
export async function openConnectAdmin(page: Page, board: BoardId, query = ''): Promise<void> {
	await onBoard(board, () => loginToAdminCp(page, boardUser(board, 'admin') as BoardUser));
	await page.goto(`/admin/index.php?module=events&action=connect${query}`);
}

/** Subjects of the PMs in a board's administrator's inbox. */
export async function adminPmSubjects(board: BoardId): Promise<string[]> {
	const rows = await onBoard(board, () =>
		query<RowDataPacket>(`SELECT subject FROM ${T('privatemessages')} WHERE uid = 1 AND folder = 1 ORDER BY pmid`)
	);
	return rows.map((row) => String(row.subject));
}

/** Run a board's Garrison Connect task. */
export function runConnectTask(board: BoardId): Promise<string> {
	return onBoard(board, () => runScheduledTask('events_connect'));
}

/** A board's connection id with another board, which must exist. */
async function peerId(board: BoardId, other: BoardId): Promise<number> {
	const row = await connectionWith(board, other);
	if (!row) {
		throw new Error(`Board ${board.toUpperCase()} has no connection with ${other.toUpperCase()}`);
	}
	return Number(row.id);
}

/**
 * Send these of a board's regions to another automatically, the way saving the connection
 * page does ('' is "All events" on a board with no regions).
 */
export async function sendRegions(board: BoardId, to: BoardId, regions: string[]): Promise<void> {
	const id = await peerId(board, to);
	await connectPhp(
		board,
		`$db->delete_query('event_plugin_connect_regions_out', 'peer_id = ${id}');
foreach(json_decode('${JSON.stringify(regions).replace(/'/g, "\\'")}', true) as $region) {
    $db->insert_query('event_plugin_connect_regions_out', array('peer_id' => ${id}, 'region' => $db->escape_string($region)));
}
events_connect_requeue_events(events_connect_peer(${id}));
echo 'ok';`
	);
}

/**
 * Say where another board's events land on this one: a default (a region, or null for
 * "Don't show") and rules for some of their regions.
 */
export async function mapRegions(
	board: BoardId,
	from: BoardId,
	map: { default: string | null; rules?: Record<string, string | null> }
): Promise<void> {
	const id = await peerId(board, from);
	const rules = JSON.stringify(map.rules ?? {}).replace(/'/g, "\\'");
	await connectPhp(
		board,
		`events_connect_update_peer(${id}, array('regions_in_show' => ${map.default === null ? 0 : 1}, 'regions_in_default' => '${(map.default ?? '').replace(/'/g, "\\'")}'));
$db->delete_query('event_plugin_connect_regions_in', 'peer_id = ${id}');
foreach(json_decode('${rules}', true) as $remote => $local) {
    $db->insert_query('event_plugin_connect_regions_in', array('peer_id' => ${id}, 'remote_region' => $db->escape_string($remote),
        'shown' => $local === null ? 0 : 1, 'local_region' => $db->escape_string((string)$local)));
}
events_connect_refile_mirrors(events_connect_peer(${id}));
echo 'ok';`
	);
}

/** Queue an event of a board's for every connection, as saving it does. */
export async function eventChanged(board: BoardId, eventId: number): Promise<void> {
	await connectPhp(board, `events_connect_event_changed(${eventId}); echo 'ok';`);
}

/** Deliver what a board has queued, now, and return what went wrong. */
export async function deliver(board: BoardId): Promise<string> {
	return connectPhp(board, `echo implode("\\n", events_connect_deliver());`);
}

/** The event a board shows for another board's event, or null when it shows none. */
export async function mirroredEvent(board: BoardId, from: BoardId, remoteEventId: number): Promise<RowDataPacket | null> {
	const id = await peerId(board, from);
	return onBoard(board, () =>
		queryOne<RowDataPacket>(
			`SELECT e.*, m.state AS mirror_state, m.id AS mirror_row_id FROM ${T('event_plugin_connect_mirrors')} m
         LEFT JOIN ${T('event_plugin_events')} e ON e.id = m.local_event_id
        WHERE m.peer_id = ? AND m.remote_event_id = ?`,
			[id, remoteEventId]
		)
	);
}

/** An event's standing with a connection, on the board that runs it. */
export async function linkState(board: BoardId, to: BoardId, eventId: number): Promise<string> {
	const id = await peerId(board, to);
	const row = await onBoard(board, () =>
		queryOne<RowDataPacket>(`SELECT state FROM ${T('event_plugin_connect_links')} WHERE peer_id = ? AND event_id = ?`, [
			id,
			eventId,
		])
	);
	return row ? String(row.state) : 'none';
}

/** Send a board's events to another with full signups, or out of territory. */
export async function setMode(board: BoardId, to: BoardId, mode: 'oot' | 'full'): Promise<void> {
	const id = await peerId(board, to);
	await connectPhp(board, `events_connect_update_peer(${id}, array('mode' => '${mode}')); echo 'ok';`);
}

/** A board's signups to an event: who (by board and uid), in what role and status. */
export async function signupsOn(board: BoardId, eventId: number): Promise<Array<{ host: string; uid: number; role: string; status: string }>> {
	const rows = await onBoard(board, () =>
		query<RowDataPacket>(
			`SELECT source_host, user_id, role, status FROM ${T('event_plugin_rsvps')} WHERE event_id = ? ORDER BY source_host, user_id, role`,
			[eventId]
		)
	);
	return rows.map((row) => ({ host: String(row.source_host), uid: Number(row.user_id), role: String(row.role), status: String(row.status) }));
}

/** Subjects of the PMs in one of a board's members' inboxes. */
export async function pmSubjects(board: BoardId, user: FixtureUser): Promise<string[]> {
	return onBoard(board, async () => {
		const { uid } = await import('./db');
		const rows = await query<RowDataPacket>(
			`SELECT subject FROM ${T('privatemessages')} WHERE uid = ? AND folder = 1 ORDER BY pmid`,
			[uid(user)]
		);
		return rows.map((row) => String(row.subject));
	});
}
