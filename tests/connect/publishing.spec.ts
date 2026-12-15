import { test, expect } from './fixtures';
import {
	adminPmSubjects,
	connectBoards,
	connectionWith,
	connectPhp,
	deliver,
	eventChanged,
	linkState,
	loginOn,
	mapRegions,
	mirroredEvent,
	pmSubjects,
	openConnectAdmin,
	sendRegions,
	setMode,
} from '../helpers/connect';
import { BOARDS, onBoard } from '../helpers/boards';
import { createEvent, createRsvp, getSetting, getThread, getThreadFirstPost, query, T } from '../helpers/db';
import { setSettings } from '../helpers/settings';
import { setClock } from '../helpers/clock';
import { readErrorLogs, clearErrorLogs } from '../helpers/error-log';
import { PNG, SVG } from '../helpers/units';
import { runPhp } from '../helpers/container';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Board A (Southern Cross Garrison) publishing its events to board B (Redback Garrison).
 */

test.beforeEach(async () => {
	await connectBoards('a', 'b');
	for (const board of ['a', 'b'] as const) {
		await onBoard(board, clearErrorLogs);
	}
});

test.afterEach(async () => {
	for (const board of ['a', 'b'] as const) {
		expect(await onBoard(board, readErrorLogs), `board ${board.toUpperCase()}'s error log`).toBe('');
	}
});

test('a connection sends nothing until it is told to', async () => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
	await eventChanged('a', eventId);
	await deliver('a');

	expect(await mirroredEvent('b', 'a', eventId)).toBeNull();
	expect(await linkState('a', 'b', eventId)).toBe('none');
});

test('one Save keeps what was changed on both halves of the connection page', async ({ page }) => {
	const connection = await connectionWith('a', 'b');

	// The two halves were two forms, and the Save under one dropped what had been changed
	// in the other.
	await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
	await page.locator('#connect_mode_full').check();
	await page.locator('#connect_publishing input[name="regions_out[]"][value="Sydney"]').check();
	await page.locator('#regions_in_default').selectOption({ label: 'Hunter' });
	await page.locator('#connect_save').click();
	await expect(page.locator('#flash_message')).toContainText('Saved.');

	await expect(page.locator('#connect_mode_full')).toBeChecked();
	await expect(page.locator('#connect_publishing input[name="regions_out[]"][value="Sydney"]')).toBeChecked();
	await expect(page.locator('#regions_in_default')).toHaveValue('region:Hunter');

	const saved = await connectionWith('a', 'b');
	expect(saved?.mode).toBe('full');
	expect(Number(saved?.regions_in_show)).toBe(1);
	expect(saved?.regions_in_default).toBe('Hunter');
});

test('a region sent automatically arrives, and lands where the region map says', async ({ page, pageB }) => {
	const eventId = await createEvent({ title: 'Supanova', region: 'Sydney', address: 'Sydney Showground' });
	const connection = await connectionWith('a', 'b');

	// A sends Sydney automatically, from the connection page.
	await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
	await page.locator('#connect_publishing input[name="regions_out[]"][value="Sydney"]').check();
	await page.locator('#connect_save').click();
	await expect(page.locator('#flash_message')).toContainText('Saved.');
	await expect(page.locator(`#connect_event_state_${eventId}`)).toHaveText('Sending');

	await page.locator('#connect_outbox').getByRole('button', { name: 'Send now' }).click();
	await expect(page.locator('#flash_message')).toContainText('Sent.');
	await expect(page.locator(`#connect_event_state_${eventId}`)).toHaveText('Sent');

	// B has it, but shows nothing from A until it says where A's events go.
	const kept = await mirroredEvent('b', 'a', eventId);
	expect(kept?.mirror_state).toBe('active');
	expect(kept?.id).toBeNull();

	const theirs = await connectionWith('b', 'a');
	await openConnectAdmin(pageB, 'b', `&connect_action=view&id=${theirs?.id}`);
	await expect(pageB.locator('#connect_mirrors')).toContainText('Supanova');
	await expect(pageB.locator('#connect_mirrors .connect_mirror_here')).toHaveText('Not shown');

	await pageB.locator('#regions_in_default').selectOption({ label: 'Hunter' });
	await pageB.locator('#connect_save').click();
	await expect(pageB.locator('#flash_message')).toContainText('Saved.');
	await expect(pageB.locator('#connect_mirrors .connect_mirror_here')).toHaveText('Hunter');

	const shown = await mirroredEvent('b', 'a', eventId);
	expect(shown?.title).toBe('Supanova');
	expect(shown?.region).toBe('Hunter');
	expect(shown?.status).toBe('live');

	// Announced in B's forum for Hunter, under A's name.
	const thread = await onBoard('b', () => getThread(Number(shown?.thread_id)));
	const fixturesB = await onBoard('b', async () => (await import('../helpers/db')).fixtures());
	expect(Number(thread.fid)).toBe(fixturesB.forums.events_hunter);
	expect(thread.username).toBe('Southern Cross Garrison');
	const post = await onBoard('b', () => getThreadFirstPost(Number(shown?.thread_id)));
	expect(post.message).toContain("This event is run by Southern Cross Garrison. Signing up here doesn't sign you up with them");
	// Linked at A's board URL, where a browser reaches it - not the address boards use.
	expect(post.message).toContain(`[url=${BOARDS.a.baseURL}/event.php?id=${eventId}]sign up on their signup sheet[/url]`);

	// A member of B sees whose it is, and where the real signup sheet is.
	await loginOn(pageB, 'b', 'trooper1');
	await pageB.goto(`/event.php?id=${shown?.id}`);
	await expect(pageB.locator('#event_unit_notice')).toContainText('This event is run by Southern Cross Garrison.');
	await expect(pageB.locator('#event_unit_notice a')).toHaveAttribute('href', /event\.php\?id=\d+$/);
});

test.describe('with Sydney sent and shown', () => {
	test.beforeEach(async () => {
		await sendRegions('a', 'b', ['Sydney']);
		await mapRegions('b', 'a', { default: 'Sydney' });
	});

	test("the garrison's logo goes with its events, and follows a new one", async ({ page, pageB }) => {
		/** Upload a logo from A's Edit page. */
		async function uploadLogo(name: string, mimeType: string, buffer: Buffer): Promise<string> {
			await openConnectAdmin(page, 'a');
			await page.locator('#connect_edit_identity').click();
			await page.locator('#unit_logo').setInputFiles({ name, mimeType, buffer });
			await page.getByRole('button', { name: 'Save' }).click();
			await expect(page.locator('#flash_message')).toContainText('Saved.');
			await expect(page.locator('#connect_garrison #connect_logo')).toBeVisible();
			return getSetting('events_unit_logo');
		}

		/** B's copy of A's logo: where B keeps it, and what B serves on A's event. */
		async function logoOnB(mirrorId: number): Promise<{ path: string; served: Buffer }> {
			const connection = await connectionWith('b', 'a');
			await pageB.goto(`/event.php?id=${mirrorId}`);
			const logo = pageB.locator('#event_unit_logo');
			await expect(logo).toHaveAttribute('alt', 'Southern Cross Garrison');
			const src = String(await logo.getAttribute('src'));
			expect(src.endsWith(`/${connection?.logo}`)).toBe(true);
			const response = await pageB.request.get(src);
			expect(response.ok()).toBe(true);
			return { path: String(connection?.logo), served: await response.body() };
		}

		const first = await uploadLogo('garrison.png', 'image/png', PNG);
		expect(first).toMatch(/^uploads\/events\/unit_[0-9a-f]{16}\.png$/);

		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		const mirror = await mirroredEvent('b', 'a', eventId);

		// B keeps a copy of its own rather than linking to A's.
		await loginOn(pageB, 'b', 'trooper1');
		const before = await logoOnB(Number(mirror?.id));
		expect(before.path).toMatch(/^uploads\/events\/unit_[0-9a-f]{16}\.png$/);
		expect(before.path).not.toBe(first);
		expect(before.served.equals(PNG)).toBe(true);

		// A replaces it: A's old file goes, and B is told with the next delivery.
		const second = await uploadLogo('garrison.svg', 'image/svg+xml', SVG);
		expect(second).toMatch(/\.svg$/);
		expect(fs.existsSync(path.join(BOARDS.a.forumDir, first))).toBe(false);
		await deliver('a');

		// An SVG comes through the sanitiser as the drawing it was.
		const after = await logoOnB(Number(mirror?.id));
		expect(after.path).toMatch(/\.svg$/);
		expect(after.served.toString()).toBe(SVG.toString());
		expect(fs.existsSync(path.join(BOARDS.b.forumDir, before.path))).toBe(false);

		// Told again about the logo it already has, B leaves its copy alone.
		await connectPhp('a', `foreach(events_connect_active_peers() as $peer) { events_connect_queue_config($peer['id']); } echo 'ok';`);
		await deliver('a');
		expect((await connectionWith('b', 'a'))?.logo).toBe(after.path);

		// And when A takes its logo away, so does B.
		await openConnectAdmin(page, 'a', '&connect_action=identity');
		await page.locator('#remove_logo').check();
		await page.getByRole('button', { name: 'Save' }).click();
		await expect(page.locator('#connect_logo_none')).toBeVisible();
		expect(fs.existsSync(path.join(BOARDS.a.forumDir, second))).toBe(false);
		await deliver('a');
		expect((await connectionWith('b', 'a'))?.logo).toBe('');
		expect(fs.existsSync(path.join(BOARDS.b.forumDir, after.path))).toBe(false);
		await pageB.goto(`/event.php?id=${mirror?.id}`);
		await expect(pageB.locator('#event_unit_notice')).toContainText('This event is run by Southern Cross Garrison.');
		await expect(pageB.locator('#event_unit_logo')).toHaveCount(0);
	});

	test("a logo is only fetched from the board's own address, and an SVG is cleaned on the way in", async () => {
		/** Put a file in a board's logo folder, as its web server would have. */
		const plant = (board: 'a' | 'c', name: string, contents: Buffer) =>
			onBoard(board, () =>
				runPhp(
					`if(!is_dir(MYBB_ROOT.'uploads/events')) { mkdir(MYBB_ROOT.'uploads/events', 0755, true); }
file_put_contents(MYBB_ROOT.'uploads/events/${name}', base64_decode('${contents.toString('base64')}')); echo 'ok';`,
					{ user: 'www-data' }
				)
			);
		const sha256 = (contents: Buffer) => createHash('sha256').update(contents).digest('hex');

		// A real image with the right hash, but on board C: whatever A's messages say, B
		// fetches nothing that is not at A's own address.
		await plant('c', 'unit_c0c0c0c0c0c0c0c0.png', PNG);
		const answer = await connectPhp(
			'b',
			`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
foreach(array('https://garrison-c.test/uploads/events/unit_c0c0c0c0c0c0c0c0.png',
        'https://garrison-a.test/../garrison-c.test/uploads/events/unit_c0c0c0c0c0c0c0c0.png',
        'http://garrison-a.test/uploads/events/unit_c0c0c0c0c0c0c0c0.png') as $url) {
    events_connect_receive_logo($peer, array('logo_url' => $url, 'logo_hash' => '${sha256(PNG)}'));
}
$peer = events_connect_peer($peer['id']);
echo $peer['logo'] === '' && $peer['logo_hash'] === '' ? 'nothing kept' : 'kept '.$peer['logo'];`
		);
		expect(answer).toBe('nothing kept');

		// An SVG carrying a script and a link, put in place behind the Edit page's back, is
		// kept as a vector with both taken out.
		const scripted = Buffer.from(
			'<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script>' +
				'<a href="https://example.com/"><path d="M0 0h8v8z" fill="#1d3557"/></a></svg>'
		);
		await plant('a', 'unit_a0a0a0a0a0a0a0a0.svg', scripted);
		await onBoard('a', () => setSettings({ events_unit_logo: 'uploads/events/unit_a0a0a0a0a0a0a0a0.svg' }));
		await connectPhp('a', `foreach(events_connect_active_peers() as $peer) { events_connect_queue_config($peer['id']); } echo 'ok';`);
		expect(await deliver('a')).toBe('');
		const kept = String((await connectionWith('b', 'a'))?.logo);
		expect(kept).toMatch(/^uploads\/events\/unit_[0-9a-f]{16}\.svg$/);
		expect(fs.readFileSync(path.join(BOARDS.b.forumDir, kept), 'utf8')).toBe(
			'<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h8v8z" fill="#1d3557"/></svg>'
		);

		// One with nothing safe to keep is ignored - and the message it went out with is
		// delivered all the same.
		await plant('a', 'unit_a1a1a1a1a1a1a1a1.svg', Buffer.from('<html><script>alert(1)</script></html>'));
		await onBoard('a', () => setSettings({ events_unit_logo: 'uploads/events/unit_a1a1a1a1a1a1a1a1.svg' }));
		await connectPhp('a', `foreach(events_connect_active_peers() as $peer) { events_connect_queue_config($peer['id']); } echo 'ok';`);
		expect(await deliver('a')).toBe('');
		expect((await connectionWith('b', 'a'))?.logo).toBe(kept);
		expect(await onBoard('a', () => query(`SELECT id FROM ${T('event_plugin_connect_outbox')}`))).toEqual([]);
	});

	test('Send now sends everything waiting, and what sending it queues', async ({ page }) => {
		await setMode('a', 'b', 'full');
		const connection = await connectionWith('a', 'b');

		// Sent with full signups, an event queues its roster once it has gone.
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		// And one that did not go last time, waiting out its retry.
		const retrying = await createEvent({ title: 'Oz Comic-Con', region: 'Sydney' });
		await eventChanged('a', retrying);
		await onBoard('a', () =>
			query(`UPDATE ${T('event_plugin_connect_outbox')} SET attempts = 1, next_attempt_at = next_attempt_at + 3600 WHERE kind = 'event' AND item = ?`, [
				String(retrying),
			])
		);

		await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
		await expect(page.locator('#connect_outbox')).toContainText('waiting to send.');
		await page.locator('#connect_outbox').getByRole('button', { name: 'Send now' }).click();
		await expect(page.locator('#flash_message')).toContainText('Sent.');
		await expect(page.locator('#connect_outbox')).toHaveCount(0);

		expect(await onBoard('a', () => query(`SELECT id FROM ${T('event_plugin_connect_outbox')}`))).toEqual([]);
		expect(await linkState('a', 'b', eventId)).toBe('sent');
		expect(await linkState('a', 'b', retrying)).toBe('sent');
	});

	test("the board that runs it is the only one that can change it", async ({ page, pageB }) => {
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		const mirror = await mirroredEvent('b', 'a', eventId);

		// Not from B's Admin CP...
		await openConnectAdmin(pageB, 'b');
		await pageB.goto(`/admin/index.php?module=events&action=edit&id=${mirror?.id}`);
		await expect(pageB.locator('#flash_message')).toContainText('This event is run by Southern Cross Garrison. It can only be changed on their board.');

		// ...nor from B's front end, where its coordinators do not even get the button.
		await loginOn(pageB, 'b', 'gec');
		await pageB.goto(`/event.php?id=${mirror?.id}`);
		await expect(pageB.locator('#event_unit_notice')).toBeVisible();
		await expect(pageB.locator('#gec_edit')).toHaveCount(0);
		await pageB.goto(`/manage_event.php?id=${mirror?.id}`);
		await expect(pageB.locator('body')).toContainText('It can only be changed on their board.');

		// A change on A reaches B.
		await onBoard('a', () =>
			connectPhp(
				'a',
				`$event = events_get_event(${eventId});
$input = array('title' => 'Supanova 2026', 'event_type' => 'troop', 'description' => $event['description'], 'status' => 'live',
    'region' => 'Sydney', 'address' => '', 'external_signup_url' => '', 'start_date' => $event['start_date'], 'end_date' => $event['end_date'],
    'signup_cutoff' => '', 'requires_wwcc' => 0, 'gec_user_id' => $event['gec_user_id'], 'poc_user_id' => 0,
    'max_troopers' => '0', 'max_wranglers' => '0', 'max_attendees' => '0', 'days' => array(), 'exclusions' => '');
events_save_event(${eventId}, $input, 1); echo 'ok';`
			)
		);
		await deliver('a');

		const updated = await mirroredEvent('b', 'a', eventId);
		expect(updated?.title).toBe('Supanova 2026');
		expect(updated?.id).toBe(mirror?.id);
		expect((await onBoard('b', () => getThread(Number(updated?.thread_id)))).subject).toBe('Supanova 2026');
	});

	test('arrival times go with the event, on the event and on each of its days', async () => {
		const eventId = await createEvent({
			title: 'Supanova',
			region: 'Sydney',
			start: '2026-10-17 09:00:00',
			arrival: '08:15:00',
			end: '2026-10-18 16:00:00',
			days: [
				{ date: '2026-10-17', arrival: '08:15:00', start: '09:00:00', end: '17:00:00' },
				{ date: '2026-10-18', start: '10:00:00', end: '16:00:00' },
			],
		});
		await eventChanged('a', eventId);
		await deliver('a');

		const mirror = await mirroredEvent('b', 'a', eventId);
		expect(String(mirror?.arrival_time)).toBe('08:15:00');
		const days = await onBoard('b', () =>
			query(`SELECT arrival_time FROM ${T('event_plugin_event_days')} WHERE event_id = ? ORDER BY date`, [mirror?.id])
		);
		expect(days.map((day: any) => day.arrival_time)).toEqual(['08:15:00', null]);
	});

	test('a troop that turns props away does so on the boards it goes to', async () => {
		const banned = await createEvent({ title: 'Hospital Visit', region: 'Sydney', propsAllowed: false });
		const allowed = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', banned);
		await eventChanged('a', allowed);
		await deliver('a');

		expect(Number((await mirroredEvent('b', 'a', banned))?.props_allowed)).toBe(0);
		expect(Number((await mirroredEvent('b', 'a', allowed))?.props_allowed)).toBe(1);
	});

	test('an event can be sent or held back by hand, whatever its region', async ({ page }) => {
		const sydney = await createEvent({ title: 'Supanova', region: 'Sydney' });
		const canberra = await createEvent({ title: 'Floriade', region: 'Canberra' });
		const connection = await connectionWith('a', 'b');

		await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
		await page.locator(`#override_${sydney}`).selectOption('off');
		await page.locator(`#override_${canberra}`).selectOption('on');
		await page.locator('#connect_save').click();
		await deliver('a');

		expect((await mirroredEvent('b', 'a', sydney))?.id ?? null).toBeNull();
		expect((await mirroredEvent('b', 'a', canberra))?.title).toBe('Floriade');

		// Turned off after it was sent: B takes it down.
		await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
		await page.locator(`#override_${canberra}`).selectOption('off');
		await page.locator('#connect_save').click();
		await deliver('a');

		const withdrawn = await mirroredEvent('b', 'a', canberra);
		expect(withdrawn?.mirror_state).toBe('withdrawn');
		expect(withdrawn?.id ?? null).toBeNull();
		expect(await linkState('a', 'b', canberra)).toBe('withdrawn');
	});

	test("the event form sends it or holds it back, from either side of the board", async ({ page }) => {
		const eventId = await createEvent({ title: 'Floriade', region: 'Canberra', coordinator: 'gec' });
		const connection = await connectionWith('a', 'b');
		const override = () =>
			onBoard('a', async () =>
				(await query(`SELECT override FROM ${T('event_plugin_connect_links')} WHERE event_id = ? AND peer_id = ?`, [eventId, connection?.id]))[0]
					?.override ?? 'auto'
			);
		const lastLogEntry = () =>
			onBoard('a', async () => String((await query(`SELECT data FROM ${T('adminlog')} WHERE module = 'events' ORDER BY dateline DESC LIMIT 1`))[0]?.data ?? ''));

		// The coordinator, on the front end. Canberra is not sent automatically, and the
		// choice says which regions are.
		await loginOn(page, 'a', 'gec');
		await page.goto(`/manage_event.php?id=${eventId}`);
		const frontEnd = page.locator(`#event_form_connect_send_${connection?.id}`);
		await expect(page.locator(`label[for="event_form_connect_send_${connection?.id}"]`)).toHaveText(connection?.unit_name);
		await expect(frontEnd).toHaveValue('auto');
		await expect(frontEnd.locator('option[value="auto"]')).toHaveText('Automatic (Sydney)');
		await frontEnd.selectOption('on');
		await page.locator('#manage_event_submit').click();
		await expect.poll(override).toBe('on');
		expect(await lastLogEntry()).toContain(`Send to ${connection?.unit_name}`);

		await deliver('a');
		expect((await mirroredEvent('b', 'a', eventId))?.title).toBe('Floriade');

		// The same setting as the connection page's Send column.
		await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
		await expect(page.locator(`#override_${eventId}`)).toHaveValue('on');

		// And the Admin CP's own event form takes it back.
		await page.goto(`/admin/index.php?module=events&action=edit&id=${eventId}`);
		const admin = page.locator(`#connect_send_${connection?.id}`);
		await expect(admin).toHaveValue('on');
		await admin.selectOption('off');
		await page.getByRole('button', { name: 'Update Event' }).click();
		await expect(page.locator('#flash_message')).toContainText('Event updated successfully.');
		expect(await override()).toBe('off');

		await deliver('a');
		expect((await mirroredEvent('b', 'a', eventId))?.mirror_state).toBe('withdrawn');
		expect(await linkState('a', 'b', eventId)).toBe('withdrawn');
	});

	test('the event form has no Garrison Connect section on a board with no connections', async ({ page }) => {
		await connectPhp('a', `$db->delete_query('event_plugin_connect_peers'); echo 'ok';`);
		const eventId = await createEvent({ title: 'Floriade', region: 'Canberra', coordinator: 'gec' });

		await loginOn(page, 'a', 'gec');
		await page.goto(`/manage_event.php?id=${eventId}`);
		await expect(page.locator('#event_form_title')).toBeVisible();
		await expect(page.locator('#manage_event_form')).not.toContainText('Garrison Connect');
	});

	test('drafts, and events another unit runs, are never sent', async () => {
		const draft = await createEvent({ title: 'Not yet', region: 'Sydney', status: 'pending' });
		const theirs = await createEvent({ title: 'Cross-posted', region: 'Sydney', externalSignupUrl: 'https://example.org/signup' });
		await eventChanged('a', draft);
		await eventChanged('a', theirs);
		await deliver('a');

		expect(await mirroredEvent('b', 'a', draft)).toBeNull();
		expect(await mirroredEvent('b', 'a', theirs)).toBeNull();
	});

	test('a deleted event goes from every board it was sent to', async ({ page }) => {
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		expect((await mirroredEvent('b', 'a', eventId))?.title).toBe('Supanova');

		await connectPhp('a', `events_delete_event(${eventId}); events_connect_event_changed(${eventId}); echo 'ok';`);
		await deliver('a');

		const gone = await mirroredEvent('b', 'a', eventId);
		expect(gone?.mirror_state).toBe('withdrawn');
		expect(gone?.id ?? null).toBeNull();
	});

	test("taking it off the other board tells the board that runs it, and it stays off until it is put back", async ({ pageB }) => {
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		const mirror = await mirroredEvent('b', 'a', eventId);

		await openConnectAdmin(pageB, 'b');
		await pageB.goto(`/admin/index.php?module=events&action=connect&connect_action=remove_mirror&mirror=${mirror?.mirror_row_id}`);
		await pageB.getByRole('button', { name: 'Remove' }).click();
		await expect(pageB.locator('#flash_message')).toContainText('"Supanova" removed from this board.');

		expect((await mirroredEvent('b', 'a', eventId))?.id ?? null).toBeNull();
		await deliver('b');

		expect(await linkState('a', 'b', eventId)).toBe('declined');
		expect(await adminPmSubjects('a')).toContain('Garrison Connect: Redback Garrison removed Supanova');

		// A changes it again; B does not get it back.
		await eventChanged('a', eventId);
		await deliver('a');
		expect((await mirroredEvent('b', 'a', eventId))?.mirror_state).toBe('removed');

		// B's administrator puts it back, from the connection page.
		const theirs = await connectionWith('b', 'a');
		await openConnectAdmin(pageB, 'b', `&connect_action=view&id=${theirs?.id}`);
		await pageB.locator('#connect_mirrors').getByRole('button', { name: 'Restore' }).click();
		await expect(pageB.locator('#flash_message')).toContainText('"Supanova" restored.');
		await deliver('a');

		const back = await mirroredEvent('b', 'a', eventId);
		expect(back?.mirror_state).toBe('active');
		expect(back?.title).toBe('Supanova');
	});

	test('an event shown here is never passed on to a third board', async () => {
		await connectBoards('b', 'c');
		await sendRegions('b', 'c', ['Sydney']);
		await mapRegions('c', 'b', { default: 'Sydney' });

		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		const mirror = await mirroredEvent('b', 'a', eventId);
		expect(mirror?.title).toBe('Supanova');

		await eventChanged('b', Number(mirror?.id));
		await deliver('b');

		const onC = await onBoard('c', () => query(`SELECT COUNT(*) AS n FROM ${T('event_plugin_connect_mirrors')}`));
		expect(Number((onC[0] as any).n)).toBe(0);
	});

	test('disconnecting takes their upcoming events down on both sides', async () => {
		const eventId = await createEvent({ title: 'Supanova', region: 'Sydney' });
		await eventChanged('a', eventId);
		await deliver('a');
		expect((await mirroredEvent('b', 'a', eventId))?.title).toBe('Supanova');

		await connectPhp('b', `$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'")); events_connect_sever($peer); echo 'ok';`);

		const gone = await mirroredEvent('b', 'a', eventId);
		expect(gone?.mirror_state).toBe('severed');
		expect(gone?.id ?? null).toBeNull();
		expect(await linkState('a', 'b', eventId)).toBe('none');
	});
});

test.describe('the region map', () => {
	test.beforeEach(async () => {
		await sendRegions('a', 'b', ['Sydney', 'Hunter', 'Canberra']);
	});

	test('a rule per region, the default for the rest, and nothing for regions told not to show', async () => {
		const sydney = await createEvent({ title: 'Sydney troop', region: 'Sydney' });
		const hunter = await createEvent({ title: 'Hunter troop', region: 'Hunter' });
		const canberra = await createEvent({ title: 'Canberra troop', region: 'Canberra' });
		await mapRegions('b', 'a', { default: 'Other', rules: { Hunter: 'Canberra', Canberra: null } });

		for (const id of [sydney, hunter, canberra]) {
			await eventChanged('a', id);
		}
		await deliver('a');

		expect((await mirroredEvent('b', 'a', sydney))?.region).toBe('Other');
		expect((await mirroredEvent('b', 'a', hunter))?.region).toBe('Canberra');
		expect((await mirroredEvent('b', 'a', canberra))?.id ?? null).toBeNull();

		// Changing the map files what B already has again.
		await mapRegions('b', 'a', { default: null, rules: { Canberra: 'Sydney' } });
		expect((await mirroredEvent('b', 'a', sydney))?.id ?? null).toBeNull();
		expect((await mirroredEvent('b', 'a', hunter))?.id ?? null).toBeNull();
		expect((await mirroredEvent('b', 'a', canberra))?.region).toBe('Sydney');
	});

	test("everything can go to one region, including a region they add later", async ({ page }) => {
		await mapRegions('b', 'a', { default: 'Hunter' });

		// A adds a region and an event in it, and sends it.
		await onBoard('a', () => setSettings({ events_regions: 'Sydney,Hunter,Canberra,Other,Illawarra' }));
		try {
			await sendRegions('a', 'b', ['Illawarra']);
			const eventId = await createEvent({ title: 'Wollongong troop', region: 'Illawarra' });
			await eventChanged('a', eventId);
			await connectPhp('a', `events_connect_queue_config(${Number((await connectionWith('a', 'b'))?.id)}); echo 'ok';`);
			await deliver('a');

			expect((await mirroredEvent('b', 'a', eventId))?.region).toBe('Hunter');
			const theirs = await connectionWith('b', 'a');
			expect(JSON.parse(String(theirs?.remote_regions))).toContain('Illawarra');
		} finally {
			await onBoard('a', () => setSettings({ events_regions: 'Sydney,Hunter,Canberra,Other' }));
		}
	});

	test('a region no longer shown takes down what is still to come, and keeps what has happened', async () => {
		await mapRegions('b', 'a', { default: 'Sydney' });
		const upcoming = await createEvent({ title: 'Hunter troop', region: 'Hunter' });
		const past = await createEvent({ title: 'Last month in Hunter', region: 'Hunter', start: { days: -30 }, end: { days: -30, hours: 8 } });
		for (const id of [upcoming, past]) {
			await eventChanged('a', id);
		}
		await deliver('a');
		const pastBefore = await mirroredEvent('b', 'a', past);
		expect(pastBefore?.id).toBeTruthy();

		await mapRegions('b', 'a', { default: null });

		expect((await mirroredEvent('b', 'a', upcoming))?.id ?? null).toBeNull();
		expect((await mirroredEvent('b', 'a', past))?.id).toBe(pastBefore?.id);
	});

	test('renaming a region on the board that runs the event keeps its rule on the other', async ({ page }) => {
		await mapRegions('b', 'a', { default: null, rules: { Hunter: 'Canberra' } });
		const eventId = await createEvent({ title: 'Hunter troop', region: 'Hunter' });
		const pastId = await createEvent({ title: 'Last month in Hunter', region: 'Hunter', start: { days: -30 }, end: { days: -30, hours: 8 } });
		for (const id of [eventId, pastId]) {
			await eventChanged('a', id);
		}
		await deliver('a');
		const before = await mirroredEvent('b', 'a', eventId);
		const pastBefore = await mirroredEvent('b', 'a', pastId);
		expect(before?.region).toBe('Canberra');
		expect(pastBefore?.region).toBe('Canberra');

		// Renamed on A the way the settings page does it - with a change to the event still
		// waiting to go from before the rename, so its row is older than the rename's.
		await eventChanged('a', eventId);
		try {
			await connectPhp(
				'a',
				`require_once MYBB_ROOT.'inc/plugins/events/admin/events_admin_regions.php';
events_admin_apply_region_moves(array('Hunter' => 'Newcastle'));
events_admin_save_region_settings(array('Sydney', 'Newcastle', 'Canberra', 'Other'), events_region_forums(), events_region_units());
echo 'ok';`
			);
			await deliver('a');

			// The same copies, not new ones: neither was taken down on the way.
			const moved = await mirroredEvent('b', 'a', eventId);
			expect(moved?.region).toBe('Canberra');
			expect(moved?.id).toBe(before?.id);
			const pastMoved = await mirroredEvent('b', 'a', pastId);
			expect(pastMoved?.id).toBe(pastBefore?.id);
			expect(pastMoved?.region).toBe('Canberra');
			const rules = await onBoard('b', () => query(`SELECT remote_region FROM ${T('event_plugin_connect_regions_in')}`));
			expect(rules.map((row: any) => row.remote_region)).toEqual(['Newcastle']);
		} finally {
			await connectPhp(
				'a',
				`require_once MYBB_ROOT.'inc/plugins/events/admin/events_admin_regions.php';
events_admin_apply_region_moves(array('Newcastle' => 'Hunter'));
events_admin_save_region_settings(array('Sydney', 'Hunter', 'Canberra', 'Other'), events_region_forums(), events_region_units());
echo 'ok';`
			);
		}
	});
});

test.describe('in another timezone', () => {
	test.beforeEach(async () => {
		await onBoard('a', () => setSettings({ events_timezone: 'Australia/Brisbane' }));
		await onBoard('b', () => setSettings({ events_timezone: 'Australia/Sydney' }));
		await sendRegions('a', 'b', ['Sydney']);
		await mapRegions('b', 'a', { default: 'Sydney' });
	});

	test.afterEach(async () => {
		for (const board of ['a', 'b'] as const) {
			await onBoard(board, () => setSettings({ events_timezone: 'UTC' }));
		}
	});

	test("an event keeps the zone it was made in, and its cutoff closes at the board that runs it's time", async ({ pageB }) => {
		// 8am in Brisbane on a day Sydney is on daylight saving, an hour ahead. The cutoff,
		// 5pm Brisbane the day before, is 07:00 UTC - when Sydney's clocks say 6pm.
		const eventId = await createEvent({
			title: 'Ekka',
			region: 'Sydney',
			start: '2026-10-10 08:00:00',
			end: '2026-10-10 14:00:00',
			signupCutoff: '2026-10-09 17:00:00',
		});
		await eventChanged('a', eventId);
		await deliver('a');

		const mirror = await mirroredEvent('b', 'a', eventId);
		expect(mirror?.start_date).toBe('2026-10-10 08:00:00');
		expect(mirror?.timezone).toBe('Australia/Brisbane');

		await loginOn(pageB, 'b', 'trooper1');
		await pageB.goto(`/event.php?id=${mirror?.id}`);
		await expect(pageB.locator('#event_cutoff')).toContainText('17:00 (Brisbane time)');
		await expect(pageB.locator('body')).toContainText('(Brisbane time)');

		// 06:30 UTC is 4:30pm in Brisbane: still open, though Sydney's own 5pm has passed.
		await setClock('2026-10-09 06:30:00');
		await pageB.goto(`/rsvp.php?id=${mirror?.id}`);
		await expect(pageB.locator('body')).not.toContainText('Signups for this event have closed');

		await setClock('2026-10-09 07:05:00');
		await pageB.goto(`/rsvp.php?id=${mirror?.id}`);
		await expect(pageB.locator('body')).toContainText("Signups for this event have closed.");
	});

	test("the troop report reminder for it waits until it has ended in its own zone", async () => {
		// Ends 2pm in Brisbane, which is 3pm in Sydney - 04:00 UTC.
		const eventId = await createEvent({ title: 'Ekka', region: 'Sydney', start: '2026-10-10 08:00:00', end: '2026-10-10 14:00:00' });
		await eventChanged('a', eventId);
		await deliver('a');
		const mirror = await mirroredEvent('b', 'a', eventId);
		await onBoard('b', () => createRsvp(Number(mirror?.id), 'trooper1'));
		const remind = () => connectPhp('b', `$failures = array(); echo events_send_reminders($failures);`);

		// 2:30pm on B's clock is past the event's 2pm, read as B's wall clock - but it is
		// 1:30pm in Brisbane, and the event is still on.
		await setClock('2026-10-10 03:30:00');
		expect(await remind()).toBe('0');

		await setClock('2026-10-10 04:05:00');
		expect(await remind()).toBe('1');
		expect(await pmSubjects('b', 'trooper1')).toHaveLength(1);
	});
});
