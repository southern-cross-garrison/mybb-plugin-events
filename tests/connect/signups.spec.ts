import type { RowDataPacket } from 'mysql2/promise';
import { test, expect } from './fixtures';
import {
	connectBoards,
	connectionWith,
	connectPhp,
	deliver,
	eventChanged,
	loginOn,
	mapRegions,
	mirroredEvent,
	pmSubjects,
	sendRegions,
	setMode,
	setPluginActive,
	signupsOn,
} from '../helpers/connect';
import { BOARDS, onBoard } from '../helpers/boards';
import { createEvent, createRsvp, execute, queryOne, T, uid } from '../helpers/db';
import { signUpThroughWizard } from '../helpers/rsvp';
import { readErrorLogs, clearErrorLogs } from '../helpers/error-log';

/**
 * Members of board B (Redback Garrison) signing up to board A's (Southern Cross Garrison)
 * events from their own board, with full signups.
 */

const A = BOARDS.a.address;
const B = BOARDS.b.address;
const C = BOARDS.c.address;

/** Publish an event of A's to B with full signups, and return B's copy of it. */
async function publish(eventId: number): Promise<number> {
	await eventChanged('a', eventId);
	await deliver('a');
	const mirror = await mirroredEvent('b', 'a', eventId);
	if (!mirror?.id) {
		throw new Error(`Event ${eventId} did not arrive on B`);
	}
	return Number(mirror.id);
}

test.beforeEach(async () => {
	await connectBoards('a', 'b');
	await setMode('a', 'b', 'full');
	await sendRegions('a', 'b', ['Sydney']);
	await mapRegions('b', 'a', { default: 'Sydney' });
	for (const board of ['a', 'b', 'c'] as const) {
		await onBoard(board, clearErrorLogs);
	}
});

test.afterEach(async () => {
	for (const board of ['a', 'b', 'c'] as const) {
		expect(await onBoard(board, readErrorLogs), `board ${board.toUpperCase()}'s error log`).toBe('');
	}
});

test("a member signs up from their own board, and is on the board that runs the event's list under their garrison", async ({ page, pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const mirrorId = await publish(eventId);

	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, {
		costumes: ['TK - Stormtrooper'],
		beforeConfirm: async (confirm) => {
			await expect(confirm.locator('#rsvp_unit_notice')).toHaveText('This event is run by Southern Cross Garrison.');
			await expect(confirm.locator('#rsvp_connect_consent')).toContainText('Signing up shares your contact details with Southern Cross Garrison.');
		},
	});
	await expect(pageB.locator('body')).toContainText('Signup Confirmed');

	// Decided on A, by board and uid.
	const memberUid = await onBoard('b', async () => uid('trooper1'));
	expect(await signupsOn('a', eventId)).toEqual([{ host: B, uid: memberUid, role: 'trooper', status: 'attending' }]);

	// A shows them under their garrison, with what its coordinators need on the day.
	await loginOn(page, 'a', 'gec');
	await page.goto(`/event.php?id=${eventId}&action=attendance`);
	const row = page.locator(`.attendee_row[data-member="${B}|${memberUid}"]`);
	await expect(row.locator('.attendee_username')).toHaveText('Redback Garrison: b_trooper1');
	await expect(row).not.toHaveAttribute('data-uid', /./);
	await expect(page.locator('.attendee_row_contact')).toContainText('0400 000 002');

	// B shows its own member by their own name.
	await pageB.goto(`/event.php?id=${mirrorId}`);
	await expect(pageB.locator(`.rsvp_row[data-member="|${memberUid}"] .rsvp_username`)).toHaveText('b_trooper1');
});

test('two boards\' members with the same uid are two people on both boards', async ({ page, pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	await createRsvp(eventId, 'trooper1');
	const mirrorId = await publish(eventId);

	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'] });

	// trooper1 on A and b_trooper1 on B share a uid, because B is a copy of A.
	const shared = uid('trooper1');
	expect(await onBoard('b', async () => uid('trooper1'))).toBe(shared);
	expect(await signupsOn('a', eventId)).toEqual([
		{ host: '', uid: shared, role: 'trooper', status: 'attending' },
		{ host: B, uid: shared, role: 'trooper', status: 'attending' },
	]);

	await loginOn(page, 'a', 'trooper2');
	await page.goto(`/event.php?id=${eventId}`);
	await expect(page.locator('.rsvp_row .rsvp_username')).toHaveText(['Redback Garrison: b_trooper1', 'trooper1']);

	// B has been sent who is going, and names the same two the other way round.
	await pageB.goto(`/event.php?id=${mirrorId}`);
	await expect(pageB.locator('.rsvp_row .rsvp_username')).toHaveText(['b_trooper1', 'Southern Cross Garrison: trooper1']);
});

test('the board that runs the event keeps its limit: the member is waitlisted, and promoted when a place opens', async ({ page, pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', maxTroopers: 1 });
	await createRsvp(eventId, 'trooper2');
	const mirrorId = await publish(eventId);

	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'] });
	await expect(pageB.locator('body')).toContainText("You're on the Waitlist");

	const memberUid = await onBoard('b', async () => uid('trooper1'));
	expect((await signupsOn('a', eventId)).find((row) => row.host === B)?.status).toBe('waitlisted');

	// trooper2 withdraws on A. The place goes to the member of B, whose board tells them.
	await connectPhp('a', `events_save_signup(${eventId}, ${uid('trooper2')}, array(), array()); echo 'ok';`);
	expect((await signupsOn('a', eventId)).find((row) => row.host === B)?.status).toBe('attending');
	await deliver('a');

	expect(await pmSubjects('b', 'trooper1')).toEqual(['You have a place: Supanova']);
	expect((await signupsOn('b', mirrorId)).find((row) => row.uid === memberUid && row.host === '')?.status).toBe('attending');
});

test('the board that runs the event enforces its cutoff, whatever the other board thinks', async ({ pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', signupCutoff: { days: 2 } });
	const mirrorId = await publish(eventId);

	// A brings the cutoff forward and B has not heard yet.
	await execute(`UPDATE ${T('event_plugin_events')} SET signup_cutoff = ? WHERE id = ?`, ['2026-09-30 09:00:00', eventId]);

	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'], refused: true });
	await expect(pageB.locator('body')).toContainText('Signups for this event have closed.');
	expect(await signupsOn('a', eventId)).toEqual([]);
	expect(await signupsOn('b', mirrorId)).toEqual([]);
});

test('a board that cannot be reached changes nothing, and says so', async ({ pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const mirrorId = await publish(eventId);

	await setPluginActive('a', false);
	try {
		await loginOn(pageB, 'b', 'trooper1');
		await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'], refused: true });
		await expect(pageB.locator('body')).toContainText("Couldn't reach Southern Cross Garrison, so your signup was not changed.");
	} finally {
		await setPluginActive('a', true);
	}

	expect(await signupsOn('a', eventId)).toEqual([]);
	expect(await signupsOn('b', mirrorId)).toEqual([]);
});

test("a coordinator on the board that runs the event removes a member of another board, and their board PMs them the message", async ({ page, pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const mirrorId = await publish(eventId);
	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'] });
	const memberUid = await onBoard('b', async () => uid('trooper1'));

	await loginOn(page, 'a', 'gec');
	await page.goto(`/event.php?id=${eventId}&action=remove_signup&member=${encodeURIComponent(`${B}|${memberUid}`)}`);
	await page.locator('#remove_signup_message').fill('Sorry - the venue cut numbers. [url=https://example.invalid]Details[/url]');
	await page.locator('#remove_signup_send').click();
	await expect(page.locator('body')).toContainText('Redback Garrison: b_trooper1 has been removed from the event.');

	expect(await signupsOn('a', eventId)).toEqual([]);
	await deliver('a');
	expect(await signupsOn('b', mirrorId)).toEqual([]);
	expect(await pmSubjects('b', 'trooper1')).toEqual(['Removed from: Supanova']);

	// Sent as a notice from B itself, so A's MyCode arrives as text: no link under B's name.
	const body = await onBoard('b', () =>
		queryOne<RowDataPacket>(`SELECT message FROM ${T('privatemessages')} WHERE uid = ? AND folder = 1`, [memberUid])
	);
	expect(String(body?.message)).toContain('Sorry - the venue cut numbers. &#91;url=https://example.invalid&#93;Details&#91;/url&#93;');

	// And nobody on B can remove anybody from A's list.
	await loginOn(pageB, 'b', 'gec');
	await pageB.goto(`/event.php?id=${mirrorId}`);
	await expect(pageB.locator('.rsvp_remove')).toHaveCount(0);
});

test("a board's notices reach only its event's members, and a removal respects their PM settings", async ({ pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const mirrorId = await publish(eventId);
	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, mirrorId, { costumes: ['TK - Stormtrooper'] });
	const member = await onBoard('b', async () => uid('trooper1'));
	const stranger = await onBoard('b', async () => uid('trooper2'));

	const removed = (who: number) =>
		connectPhp('a', `events_connect_queue_notice('${B}', events_get_event(${eventId}), ${who}, 'removed',
			array('subject' => 'Removed from: Supanova', 'message' => 'Sorry.')); echo 'ok';`);

	// B's member who never signed up to A's event is not A's to write to.
	await removed(stranger);
	await deliver('a');
	expect(await pmSubjects('b', 'trooper2')).toEqual([]);

	// A member who has turned PMs off is not written to on a coordinator's behalf either.
	await onBoard('b', () => execute(`UPDATE ${T('users')} SET receivepms = 0 WHERE uid = ?`, [member]));
	try {
		await removed(member);
		await deliver('a');
		expect(await pmSubjects('b', 'trooper1')).toEqual([]);
	} finally {
		await onBoard('b', () => execute(`UPDATE ${T('users')} SET receivepms = 1 WHERE uid = ?`, [member]));
	}

	await removed(member);
	await deliver('a');
	expect(await pmSubjects('b', 'trooper1')).toEqual(['Removed from: Supanova']);
});

test("a roster naming a third garrison's member never rewrites what their own board said about them", async ({ pageC }) => {
	await connectBoards('a', 'c');
	await setMode('a', 'c', 'full');
	await sendRegions('a', 'c', ['Sydney']);
	await mapRegions('c', 'a', { default: 'Sydney' });

	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	await eventChanged('a', eventId);
	await deliver('a');
	const onC = Number((await mirroredEvent('c', 'a', eventId))?.id);
	await loginOn(pageC, 'c', 'trooper1');
	await signUpThroughWizard(pageC, onC, { costumes: ['TK - Stormtrooper'] });
	const member = await onBoard('c', async () => uid('trooper1'));

	const said = () =>
		onBoard('a', () =>
			queryOne<RowDataPacket>(
				`SELECT unit_name, username, legion_id FROM ${T('event_plugin_connect_members')} WHERE source_host = ? AND source_uid = ?`,
				[C, member]
			)
		);
	const before = await said();
	expect(before?.username).toBe('c_trooper1');

	// B names C's member in a roster of its own, as if it spoke for them.
	const fromB = Number((await connectionWith('a', 'b'))?.id);
	await connectPhp('a', `events_connect_record_member(events_connect_peer(${fromB}), '${C}', ${member},
		array('unit_name' => 'Southern Cross Garrison', 'username' => 'admin', 'legion_id' => '00000')); echo 'ok';`);
	expect(await said()).toEqual(before);
});

test('a third garrison\'s member is shown under their garrison, and only their own board hears about them', async ({ pageB, pageC }) => {
	await connectBoards('a', 'c');
	await setMode('a', 'c', 'full');
	await sendRegions('a', 'c', ['Sydney']);
	await mapRegions('c', 'a', { default: 'Sydney' });

	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', maxTroopers: 1 });
	await eventChanged('a', eventId);
	await deliver('a');
	const onB = Number((await mirroredEvent('b', 'a', eventId))?.id);
	const onC = Number((await mirroredEvent('c', 'a', eventId))?.id);

	await loginOn(pageC, 'c', 'trooper1');
	await signUpThroughWizard(pageC, onC, { costumes: ['TK - Stormtrooper'] });
	await loginOn(pageB, 'b', 'trooper1');
	await signUpThroughWizard(pageB, onB, { costumes: ['TK - Stormtrooper'] });
	await deliver('a');

	const shared = uid('trooper1');
	expect(await signupsOn('b', onB)).toEqual([
		{ host: '', uid: shared, role: 'trooper', status: 'waitlisted' },
		{ host: C, uid: shared, role: 'trooper', status: 'attending' },
	]);
	await pageB.goto(`/event.php?id=${onB}`);
	await expect(pageB.locator('.rsvp_row .rsvp_username')).toHaveText(['Bayside Squad: c_trooper1']);
	await expect(pageB.locator('.waitlist_row .rsvp_username')).toHaveText(['b_trooper1']);

	await pageC.goto(`/event.php?id=${onC}`);
	await expect(pageC.locator('.rsvp_row .rsvp_username')).toHaveText(['c_trooper1']);
	await expect(pageC.locator('.waitlist_row .rsvp_username')).toHaveText(['Redback Garrison: b_trooper1']);

	// C's member withdraws: B's is promoted, and only B is asked to tell anyone.
	await connectPhp('a', `events_save_signup(${eventId}, '${C}|${shared}', array(), array()); echo 'ok';`);
	await deliver('a');
	expect(await pmSubjects('b', 'trooper1')).toEqual(['You have a place: Supanova']);
	expect(await pmSubjects('c', 'trooper1')).toEqual([]);
});

test('disconnecting takes the other garrison\'s members off upcoming events, and gives their places to whoever is next', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', maxTroopers: 1 });
	await publish(eventId);
	const member = await onBoard('b', async () => uid('trooper1'));
	await connectPhp(
		'a',
		`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
events_connect_save_member($peer, ${member}, array('username' => 'b_trooper1', 'mobile' => '0400 999 999'));
events_save_signup(${eventId}, '${B}|${member}', array('trooper' => array()), array('TK - Stormtrooper'));
events_save_signup(${eventId}, ${uid('trooper2')}, array('trooper' => array()), array('TK - Stormtrooper'));
echo 'ok';`
	);
	// This board's member first, by how the list is sorted: '' before any address.
	expect((await signupsOn('a', eventId)).map((row) => row.status)).toEqual(['waitlisted', 'attending']);

	await connectPhp('a', `$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'")); events_connect_sever($peer); echo 'ok';`);

	expect(await signupsOn('a', eventId)).toEqual([{ host: '', uid: uid('trooper2'), role: 'trooper', status: 'attending' }]);
	expect(await pmSubjects('a', 'trooper2')).toEqual(['You have a place: Supanova']);
	// And A no longer holds how to reach them.
	const kept = await onBoard('a', () => import('../helpers/db').then((db) =>
		db.queryOne(`SELECT mobile FROM ${T('event_plugin_connect_members')} WHERE source_host = ?`, [B])));
	expect(kept?.mobile).toBe('');
});

test('a member deleted on their own board comes off what is still to come on the board that runs it, and not what they trooped', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const pastId = await createEvent({ title: 'Last month', region: 'Sydney', start: { days: -30 }, end: { days: -30, hours: 8 } });
	await publish(eventId);
	await publish(pastId);

	// A throwaway member of B's: the users table is not restored between tests, so deleting
	// a fixture user would leave every later test without them.
	const name = `gone_${Date.now().toString(36)}`;
	const registered = await connectPhp(
		'b',
		`require_once MYBB_ROOT.'inc/datahandlers/user.php';
$handler = new UserDataHandler('insert');
$handler->set_data(array('username' => '${name}', 'password' => 'Passw0rd!Passw0rd', 'password2' => 'Passw0rd!Passw0rd',
    'email' => '${name}@example.invalid', 'email2' => '${name}@example.invalid', 'usergroup' => 2, 'regip' => '127.0.0.1'));
if(!$handler->validate_user()) { echo 'INVALID:'.implode(',', array_keys($handler->get_errors())); exit; }
$user = $handler->insert_user();
echo 'UID:'.$user['uid'];`
	);
	const memberUid = Number(registered.match(/UID:(\d+)/)?.[1]);
	expect(memberUid, registered).toBeGreaterThan(0);

	await connectPhp(
		'a',
		`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
events_connect_save_member($peer, ${memberUid}, array('username' => '${name}'));
foreach(array(${eventId}, ${pastId}) as $id) { events_save_signup($id, '${B}|${memberUid}', array('trooper' => array()), array('TK - Stormtrooper')); }
echo 'ok';`
	);
	await deliver('a');
	expect((await signupsOn('a', eventId)).map((row) => row.host)).toEqual([B]);

	await connectPhp(
		'b',
		`require_once MYBB_ROOT.'inc/datahandlers/user.php';
$handler = new UserDataHandler('delete');
$handler->delete_user(array(${memberUid}));
echo 'ok';`
	);
	await deliver('b');

	expect(await signupsOn('a', eventId)).toEqual([]);
	expect(await signupsOn('a', pastId)).toEqual([{ host: B, uid: memberUid, role: 'trooper', status: 'attending' }]);
});

test('who is already going reaches the other board with the event, before anybody else signs up', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	await createRsvp(eventId, 'trooper2');
	const mirrorId = await publish(eventId);
	await deliver('a');

	expect(await signupsOn('b', mirrorId)).toEqual([{ host: A, uid: uid('trooper2'), role: 'trooper', status: 'attending' }]);
});

/** Sign a member of B up to one of A's events, as B's signup API does, and trooper2 of A after them. */
async function signUpMemberOfB(eventId: number): Promise<number> {
	const member = await onBoard('b', async () => uid('trooper1'));
	await connectPhp(
		'a',
		`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
events_connect_save_member($peer, ${member}, array('username' => 'b_trooper1', 'mobile' => '0400 999 999'));
events_save_signup(${eventId}, '${B}|${member}', array('trooper' => array()), array('TK - Stormtrooper'));
events_save_signup(${eventId}, ${uid('trooper2')}, array('trooper' => array()), array('TK - Stormtrooper'));
echo 'ok';`
	);
	return member;
}

test("an event that stops going to a board takes that board's members off it", async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', maxTroopers: 1 });
	await publish(eventId);
	await signUpMemberOfB(eventId);
	expect((await signupsOn('a', eventId)).map((row) => row.status)).toEqual(['waitlisted', 'attending']);

	await connectPhp(
		'a',
		`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
events_connect_save_link(${eventId}, $peer['id'], array('override' => 'off'));
events_connect_event_changed(${eventId});
echo 'ok';`
	);
	await deliver('a');

	expect((await mirroredEvent('b', 'a', eventId))?.id ?? null).toBeNull();
	expect(await signupsOn('a', eventId)).toEqual([{ host: '', uid: uid('trooper2'), role: 'trooper', status: 'attending' }]);
	expect(await pmSubjects('a', 'trooper2')).toEqual(['You have a place: Supanova']);
});

test('a copy the region map takes off the other board takes its members off the board that runs it', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	const mirrorId = await publish(eventId);
	const member = await signUpMemberOfB(eventId);
	await deliver('a');
	expect(await signupsOn('b', mirrorId)).toContainEqual({ host: '', uid: member, role: 'trooper', status: 'attending' });

	await mapRegions('b', 'a', { default: null });
	expect((await mirroredEvent('b', 'a', eventId))?.id ?? null).toBeNull();
	await deliver('b');

	expect(await signupsOn('a', eventId)).toEqual([{ host: '', uid: uid('trooper2'), role: 'trooper', status: 'attending' }]);
});
