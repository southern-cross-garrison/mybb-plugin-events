import { test, expect } from './fixtures';
import {
	connectBoards,
	connectPhp,
	deliver,
	eventChanged,
	mapRegions,
	mirroredEvent,
	sendRegions,
	setMode,
} from '../helpers/connect';
import { BOARDS, onBoard } from '../helpers/boards';
import { createEvent, createRsvp, execute, query, T, uid } from '../helpers/db';
import { setClock } from '../helpers/clock';
import { readErrorLogs, clearErrorLogs } from '../helpers/error-log';

/**
 * Troop credit for an event of board A's that members of board B trooped through Garrison
 * Connect: A counts them from its report, and B is told which of its members to credit.
 */

const B = BOARDS.b.address;

/** Sign a member of B up to A's event the way B's board does, and return their uid. */
async function signUpFromB(eventId: number, user: string, role: 'trooper' | 'wrangler' = 'trooper'): Promise<number> {
	const member = await onBoard('b', async () => uid(user));
	const fields = await onBoard('b', () =>
		connectPhp('b', `foreach(array('username','preferred_name','legion_id','mobile','emergency_contact','wwcc') as $f) {
    echo $f, '=', $f === 'username' ? get_user(${member})['username'] : events_get_user_field(${member}, $f), "\\n"; }`)
	);
	const values: Record<string, string> = {};
	for (const line of fields.split('\n')) {
		const [key, ...rest] = line.split('=');
		values[key] = rest.join('=');
	}
	const answer = await connectPhp(
		'a',
		`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
$r = events_connect_api_signup($peer, array('event_id' => ${eventId}, 'member' => json_decode('${JSON.stringify({ uid: member, ...values }).replace(/'/g, "\\'")}', true),
    'role_days' => array('${role}' => array()), 'costumes' => ${role === 'trooper' ? "array('TK - Stormtrooper')" : 'array()'}));
echo isset($r['error']) ? 'ERROR:'.$r['error'] : 'OK';`
	);
	expect(answer).toBe('OK');
	return member;
}

/** Post A's report: the draft as it comes, or with something done to it. */
async function postReport(eventId: number, edit = '$text'): Promise<void> {
	const output = await connectPhp(
		'a',
		`require_once MYBB_ROOT.'inc/plugins/events/inc/events_troop_report.php';
$event = events_get_event(${eventId});
$text = events_troop_report_draft($event);
$tid = events_post_troop_report($event, get_user(${uid('trooper2')}), ${edit}, $error);
echo $tid ? 'POSTED' : 'FAILED: '.$error;`
	);
	expect(output).toContain('POSTED');
}

async function attendance(board: 'a' | 'b', eventId: number): Promise<Array<{ host: string; uid: number; role: string }>> {
	const rows = await onBoard(board, () =>
		query(`SELECT source_host, user_id, role FROM ${T('event_plugin_attendance')} WHERE event_id = ? ORDER BY source_host, user_id`, [eventId])
	);
	return rows.map((row: any) => ({ host: String(row.source_host), uid: Number(row.user_id), role: String(row.role) }));
}

test.beforeEach(async () => {
	await connectBoards('a', 'b');
	await setMode('a', 'b', 'full');
	await sendRegions('a', 'b', ['Sydney']);
	await mapRegions('b', 'a', { default: 'Sydney' });
	for (const board of ['a', 'b'] as const) {
		await onBoard(board, clearErrorLogs);
	}
});

test.afterEach(async () => {
	for (const board of ['a', 'b'] as const) {
		expect(await onBoard(board, readErrorLogs), `board ${board.toUpperCase()}'s error log`).toBe('');
	}
});

test('the drafted report names the other garrison\'s members under their garrison, and credits them on both boards', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', start: { days: 1 }, end: { days: 1, hours: 6 } });
	await createRsvp(eventId, 'trooper2');
	await eventChanged('a', eventId);
	await deliver('a');
	const member = await signUpFromB(eventId, 'trooper1');
	await deliver('a');

	await setClock('2026-10-03 09:00:00');

	const draft = await connectPhp('a', `require_once MYBB_ROOT.'inc/plugins/events/inc/events_troop_report.php'; echo events_troop_report_draft(events_get_event(${eventId}));`);
	expect(draft).toContain('[b]Redback Garrison Troopers:[/b]');
	expect(draft).toContain('Ash - Redback Garrison: b_trooper1 - TK-62815');

	await postReport(eventId);

	expect(await attendance('a', eventId)).toEqual([
		{ host: '', uid: uid('trooper2'), role: 'trooper' },
		{ host: B, uid: member, role: 'trooper' },
	]);

	await deliver('a');
	const mirror = await mirroredEvent('b', 'a', eventId);
	expect(mirror?.status).toBe('archived');
	expect(await attendance('b', Number(mirror?.id))).toEqual([{ host: '', uid: member, role: 'trooper' }]);

	// And it is a troop of theirs on B, as one of B's own would be.
	const troops = await onBoard('b', () =>
		connectPhp('b', `require_once MYBB_ROOT.'inc/plugins/events/inc/events_attendance.php'; $m = events_attendance_member(${member}); echo count($m['history']);`)
	);
	expect(troops).toBe('1');
});

test('a corrected report takes the credit back from the other board', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', start: { days: 1 }, end: { days: 1, hours: 6 } });
	await createRsvp(eventId, 'trooper2');
	await eventChanged('a', eventId);
	await deliver('a');
	const member = await signUpFromB(eventId, 'trooper1');
	await deliver('a');
	await setClock('2026-10-03 09:00:00');

	await postReport(eventId);
	await deliver('a');
	const mirror = await mirroredEvent('b', 'a', eventId);
	expect(await attendance('b', Number(mirror?.id))).toHaveLength(1);

	// The report is edited to leave them out, which recounts it.
	await connectPhp(
		'a',
		`require_once MYBB_ROOT.'inc/datahandlers/post.php';
$report = events_get_troop_report(${eventId});
$thread = get_thread($report['thread_id']);
$post = get_post($thread['firstpost']);
$handler = new PostDataHandler('update');
$handler->action = 'post';
$handler->set_data(array('pid' => (int)$post['pid'], 'message' => 'Only trooper2 - TD-23094 came.', 'edit_uid' => (int)$post['uid'], 'uid' => (int)$post['uid'], 'username' => $post['username']));
$handler->validate_post(); $handler->update_post(); echo 'ok';`
	);

	expect(await attendance('a', eventId)).toEqual([{ host: '', uid: uid('trooper2'), role: 'trooper' }]);
	await deliver('a');
	expect(await attendance('b', Number(mirror?.id))).toEqual([]);
});

test("a member named only under another garrison is not this board's member of the same name", async () => {
	// B's member is called trooper1 too - a different person from A's trooper1.
	const renamed = await onBoard('b', async () => uid('trooper2'));
	await onBoard('b', () => execute(`UPDATE ${T('users')} SET username = 'trooper1' WHERE uid = ?`, [renamed]));
	try {
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', start: { days: 1 }, end: { days: 1, hours: 6 } });
		// A's trooper1 wrangles, so a name alone is all it would take to credit them.
		await createRsvp(eventId, 'trooper1', { role: 'wrangler' });
		await createRsvp(eventId, 'trooper2');
		await eventChanged('a', eventId);
		await deliver('a');
		const member = await signUpFromB(eventId, 'trooper2');
		await setClock('2026-10-03 09:00:00');

		await postReport(eventId, `"[list][*]Redback Garrison: trooper1 - TD-23094[*]trooper2 - TD-23094[/list]"`);

		expect(await attendance('a', eventId)).toEqual([
			{ host: '', uid: uid('trooper2'), role: 'trooper' },
			{ host: B, uid: member, role: 'trooper' },
		]);
	} finally {
		await onBoard('b', () => execute(`UPDATE ${T('users')} SET username = 'b_trooper2' WHERE uid = ?`, [renamed]));
	}
});

test("every page that lists them names another garrison's members, with nothing logged", async ({ page }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', start: { days: 1 }, end: { days: 1, hours: 6 } });
	await createRsvp(eventId, 'trooper2');
	await eventChanged('a', eventId);
	await deliver('a');
	await signUpFromB(eventId, 'trooper1');
	await signUpFromB(eventId, 'wrangler', 'wrangler');
	await setClock('2026-10-03 09:00:00');
	await postReport(eventId);

	const { openConnectAdmin } = await import('../helpers/connect');
	await openConnectAdmin(page, 'a');

	await page.goto(`/admin/index.php?module=events&action=rsvps&event_id=${eventId}`);
	await expect(page.locator('body')).toContainText('Redback Garrison: b_trooper1');
	await expect(page.locator('body')).toContainText('Redback Garrison: b_wrangler');

	await page.goto('/admin/index.php?module=events&action=reports');
	await expect(page.locator('.events_report_member')).toContainText(['Redback Garrison: b_trooper1']);

	const { loginOn } = await import('../helpers/connect');
	await loginOn(page, 'a', 'gec');
	await page.goto(`/event.php?id=${eventId}&action=attendance`);
	await expect(page.locator('.attendee_username')).toContainText(['Redback Garrison: b_trooper1']);
	await page.goto(`/event.php?id=${eventId}`);
	await expect(page.locator('body')).toContainText('Redback Garrison: b_wrangler');
});
