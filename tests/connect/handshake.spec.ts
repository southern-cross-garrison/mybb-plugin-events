import { test, expect } from './fixtures';
import {
	adminPmSubjects,
	connectBoards,
	connectionWith,
	connectPhp,
	openConnectAdmin,
	runConnectTask,
	setPluginActive,
} from '../helpers/connect';
import { BOARDS, onBoard } from '../helpers/boards';
import { setSettings } from '../helpers/settings';
import { getSetting } from '../helpers/db';
import { readErrorLogs, clearErrorLogs } from '../helpers/error-log';
import { runPhp } from '../helpers/container';
import { PNG } from '../helpers/units';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Asking to connect, answering, and ending a connection - between board A (Southern Cross
 * Garrison) and board B (Redback Garrison) over HTTPS, as two real boards do it.
 */

/** Ask one board to connect from another without the clicking, leaving it waiting. */
async function requestQuietly(from: 'a' | 'b' | 'c', to: 'a' | 'b' | 'c'): Promise<void> {
	const answer = await connectPhp(
		from,
		`$lookup = events_connect_lookup('${BOARDS[to].address}');
$result = $lookup['ok'] ? events_connect_request($lookup['base_url'], $lookup['info']) : $lookup;
echo $result['ok'] ? 'ok' : $result['error'];`
	);
	expect(answer).toBe('ok');
}

/** Ask B to connect from A's Admin CP, through to the confirmation. */
async function requestFromA(page: import('@playwright/test').Page, address = 'garrison-b.test') {
	await openConnectAdmin(page, 'a');
	await page.locator('#connect_new').click();
	await page.locator('#connect_url').fill(address);
	await page.getByRole('button', { name: 'Look Up' }).click();
}

test.describe('connecting two boards', () => {
	test.beforeEach(async () => {
		for (const board of ['a', 'b'] as const) {
			await onBoard(board, clearErrorLogs);
		}
	});

	test.afterEach(async () => {
		for (const board of ['a', 'b'] as const) {
			expect(await onBoard(board, readErrorLogs), `board ${board.toUpperCase()}'s error log`).toBe('');
		}
	});

	test('a request is confirmed, approved on the other board, and connects both', async ({ page, pageB }) => {
		await requestFromA(page);

		// The other board's own account of itself, for the administrator to check. Not its
		// certificate: curl has already checked that, and nobody can act on a fingerprint.
		await expect(page.locator('.form_container')).toContainText('Redback Garrison');
		await expect(page.locator('.form_container')).toContainText('garrison-b.test');
		await expect(page.locator('.form_container')).not.toContainText('Certificate');
		await expect(page.locator('.form_container code')).toHaveCount(0);

		await page.getByRole('button', { name: 'Send Request' }).click();
		await expect(page.locator('#flash_message')).toContainText('Request sent to Redback Garrison.');
		// Listed with the connections: it is waiting on them, not on anybody here.
		await expect(page.locator('#connect_connections')).toContainText('Waiting for them');
		await expect(page.locator('#connect_requests')).toHaveCount(0);

		// B checked it really came from A before telling anyone about it.
		const waiting = await connectionWith('b', 'a');
		expect(waiting?.status).toBe('awaiting');
		expect(waiting?.unit_name).toBe('Southern Cross Garrison');
		expect(waiting?.peer_fingerprint).toMatch(/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/);
		expect(await adminPmSubjects('b')).toEqual(['Garrison Connect request from Southern Cross Garrison']);

		// Answered from B's overview, without opening the request.
		await openConnectAdmin(pageB, 'b');
		const requests = pageB.locator('#connect_requests');
		await expect(requests.locator('.title')).toHaveText(/Requests waiting for you\s*1/);
		await expect(requests).toContainText('Southern Cross Garrison');
		await requests.getByRole('button', { name: 'Approve', exact: true }).click();
		await expect(pageB.locator('#flash_message')).toContainText('Connected to Southern Cross Garrison.');
		await expect(pageB.locator('body')).not.toContainText('Certificate');

		expect((await connectionWith('a', 'b'))?.status).toBe('active');
		expect((await connectionWith('b', 'a'))?.status).toBe('active');
		// The shared secret is the same on both sides, and is never shown.
		expect((await connectionWith('a', 'b'))?.secret).toBe((await connectionWith('b', 'a'))?.secret);
		await expect(pageB.locator('body')).not.toContainText(String((await connectionWith('b', 'a'))?.secret));

		expect(await adminPmSubjects('a')).toEqual(['Garrison Connect: connected to Redback Garrison']);

		await openConnectAdmin(page, 'a');
		await expect(page.locator('#connect_connections')).toContainText('Connected');
		await expect(page.locator('#connect_connections')).toContainText('Redback Garrison');
	});

	test('a rejection carries its note back, and the board can ask again', async ({ page, pageB }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		await openConnectAdmin(pageB, 'b');
		await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
		const dialog = pageB.getByRole('dialog');
		await expect(dialog.locator('#events_connect_reject_title')).toHaveText("Reject Southern Cross Garrison's request");
		await expect(dialog.locator('#events_connect_reject_once')).toBeChecked();
		await dialog.getByLabel('Reason').fill("We're not taking connections until after the AGM.");
		await dialog.getByRole('button', { name: 'Reject Request', exact: true }).click();
		await expect(pageB.locator('#flash_message')).toContainText("Rejected Southern Cross Garrison's request.");
		await expect(pageB.locator('#connect_requests')).toHaveCount(0);
		await expect(pageB.locator('#connect_blocked')).toHaveCount(0);

		const rejected = await connectionWith('a', 'b');
		expect(rejected?.status).toBe('rejected');
		expect(rejected?.reject_note).toBe("We're not taking connections until after the AGM.");
		expect(await adminPmSubjects('a')).toEqual(['Garrison Connect: Redback Garrison rejected your request']);

		await openConnectAdmin(page, 'a', `&connect_action=view&id=${rejected?.id}`);
		await expect(page.locator('body')).toContainText('Rejected by them');
		await expect(page.locator('body')).toContainText("We're not taking connections until after the AGM.");

		// Once only: asking again is allowed.
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();
		await expect(page.locator('#flash_message')).toContainText('Request sent to Redback Garrison.');
	});

	test('a permanent rejection blocks the board until it is unblocked', async ({ page, pageB }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		await openConnectAdmin(pageB, 'b');
		await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
		const dialog = pageB.getByRole('dialog');
		await dialog.getByLabel('Reason').fill('Not after last time.');
		await dialog.getByLabel('Permanently: block further requests from garrison-a.test').check();
		await dialog.getByRole('button', { name: 'Reject Request', exact: true }).click();
		await expect(pageB.locator('#flash_message')).toContainText("Rejected Southern Cross Garrison's request.");

		const blocked = pageB.locator('#connect_blocked');
		await expect(blocked).toContainText('garrison-a.test');
		expect((await connectionWith('a', 'b'))?.reject_note).toBe('Not after last time.');

		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();
		await expect(page.locator('.error')).toContainText('does not accept connection requests from this board');
		// No new request on B, and nobody there was bothered with one.
		expect(await adminPmSubjects('b')).toEqual(['Garrison Connect request from Southern Cross Garrison']);

		await blocked.getByRole('button', { name: 'Unblock' }).click();
		await expect(pageB.locator('#flash_message')).toContainText('garrison-a.test unblocked.');

		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();
		await expect(page.locator('#flash_message')).toContainText('Request sent to Redback Garrison.');
	});

	test("a request shows the asking garrison's logo, and the copy goes once it is turned down", async ({ pageB }) => {
		// A has a logo, put where its Edit page would have stored it.
		const logo = 'uploads/events/unit_a1a1a1a1a1a1a1a1.png';
		await onBoard('a', async () => {
			await runPhp(
				`if(!is_dir(MYBB_ROOT.'uploads/events')) { mkdir(MYBB_ROOT.'uploads/events', 0755, true); }
file_put_contents(MYBB_ROOT.'${logo}', base64_decode('${PNG.toString('base64')}')); echo 'ok';`,
				{ user: 'www-data' }
			);
			await setSettings({ events_unit_logo: logo });
		});
		await requestQuietly('a', 'b');

		// B kept a copy of its own once A had proved its address, and shows it with the request.
		const waiting = await connectionWith('b', 'a');
		expect(waiting?.logo).toMatch(/^uploads\/events\/unit_[0-9a-f]{16}\.png$/);

		await openConnectAdmin(pageB, 'b');
		const shown = pageB.locator(`#connect_requests #connect_peer_logo_${waiting?.id}`);
		const src = String(await shown.getAttribute('src'));
		expect(src.endsWith(`/${waiting?.logo}`)).toBe(true);
		expect((await (await pageB.request.get(src)).body()).equals(PNG)).toBe(true);

		await pageB.locator('#connect_requests').getByRole('button', { name: 'Details' }).click();
		await expect(pageB.locator(`#connect_peer_logo_${waiting?.id}`)).toHaveAttribute('src', src);

		// Turned down, nothing of theirs will ever be shown here, so the next run of the task
		// deletes the copy.
		await openConnectAdmin(pageB, 'b');
		await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
		await pageB.getByRole('dialog').getByRole('button', { name: 'Reject Request', exact: true }).click();
		await expect(pageB.locator('#flash_message')).toContainText("Rejected Southern Cross Garrison's request.");
		await runConnectTask('b');
		expect((await connectionWith('b', 'a'))?.logo).toBe('');
		expect(fs.existsSync(path.join(BOARDS.b.forumDir, String(waiting?.logo)))).toBe(false);
	});

	test('a request is rejected from its own page with the script off', async ({ browser, page }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		const context = await browser.newContext({ baseURL: BOARDS.b.baseURL, javaScriptEnabled: false });
		try {
			const pageB = await context.newPage();
			await openConnectAdmin(pageB, 'b');

			// No dialog to open, so Reject… is the way to the request's page.
			await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
			await expect(pageB).toHaveURL(/connect_action=review/);
			await expect(pageB.locator('body')).not.toContainText('Certificate');
			await pageB.locator('#reject_note').fill('Come back after the AGM.');
			await pageB.getByLabel('Permanently: block further requests from garrison-a.test').check();
			await pageB.getByRole('button', { name: 'Reject Request', exact: true }).click();
			await expect(pageB.locator('#flash_message')).toContainText("Rejected Southern Cross Garrison's request.");
			await expect(pageB.locator('#connect_blocked')).toContainText('garrison-a.test');
		} finally {
			await context.close();
		}

		const rejected = await connectionWith('a', 'b');
		expect(rejected?.status).toBe('rejected');
		expect(rejected?.reject_note).toBe('Come back after the AGM.');
	});

	test('the reject dialog can be put away without rejecting', async ({ page, pageB }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		await openConnectAdmin(pageB, 'b');
		await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
		await pageB.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();
		await expect(pageB.getByRole('dialog')).toBeHidden();
		await pageB.locator('#connect_requests').getByRole('button', { name: 'Reject…', exact: true }).click();
		await pageB.keyboard.press('Escape');
		await expect(pageB.getByRole('dialog')).toBeHidden();

		expect((await connectionWith('b', 'a'))?.status).toBe('awaiting');
	});

	test('a request can be withdrawn before it is answered', async ({ page }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		await page.locator('#connect_connections').getByRole('button', { name: 'Withdraw' }).click();
		await expect(page.locator('#flash_message')).toContainText('Request to Redback Garrison withdrawn.');

		expect((await connectionWith('a', 'b'))?.status).toBe('cancelled');
		expect((await connectionWith('b', 'a'))?.status).toBe('cancelled');
	});

	test('an approval the requester was not there for is collected later', async ({ page }) => {
		await requestFromA(page);
		await page.getByRole('button', { name: 'Send Request' }).click();

		// A cannot be reached when B approves, so B is left waiting for A to collect it.
		await setPluginActive('a', false);
		try {
			await connectPhp(
				'b',
				`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'awaiting'"));
events_connect_approve($peer); echo "ok";`
			);
		} finally {
			await setPluginActive('a', true);
		}

		expect((await connectionWith('b', 'a'))?.status).toBe('approved');
		expect((await connectionWith('a', 'b'))?.status).toBe('requested');

		await runConnectTask('a');

		expect((await connectionWith('a', 'b'))?.status).toBe('active');
		expect((await connectionWith('b', 'a'))?.status).toBe('active');
	});
});

test.describe('the overview', () => {
	test('reads this board, then what waits on it, then its connections', async ({ page }) => {
		// B has asked A, and A has asked C: one request for A to answer, one waiting on C.
		await requestQuietly('b', 'a');
		await requestQuietly('a', 'c');

		await openConnectAdmin(page, 'a');
		const order = await page
			.locator('#connect_garrison, #connect_requests, #connect_connections, #connect_history, #connect_blocked')
			.evaluateAll((sections) => sections.map((section) => section.id));
		expect(order).toEqual(['connect_garrison', 'connect_requests', 'connect_connections']);

		const garrison = page.locator('#connect_garrison');
		await expect(garrison).toContainText('Southern Cross Garrison');
		await expect(garrison).toContainText('garrison-a.test');
		await expect(garrison.locator('.events_connect_fact').filter({ hasText: 'Accept Requests' })).toContainText('Yes');
		await expect(garrison.locator('#connect_logo_none')).toHaveText('No logo');
		await expect(garrison.locator('input[type="text"], input[type="radio"]')).toHaveCount(0);

		// Requests are only the ones waiting on this board...
		const requests = page.locator('#connect_requests');
		await expect(requests.locator('tbody tr')).toHaveCount(1);
		await expect(requests).toContainText('Redback Garrison');
		await expect(requests).not.toContainText('Bayside Squad');

		// ...and the one this board made is a connection still waiting on them.
		const mine = page.locator('#connect_connections tr').filter({ hasText: 'Bayside Squad' });
		await expect(mine).toContainText('Waiting for them');
		await expect(mine.getByRole('button', { name: 'Check now' })).toBeVisible();
		await expect(mine.getByRole('button', { name: 'Withdraw' })).toBeVisible();

		// Details opens the request.
		await requests.getByRole('button', { name: 'Details' }).click();
		await expect(page).toHaveURL(/connect_action=review/);
		await expect(page.getByRole('button', { name: 'Approve', exact: true })).toBeVisible();
	});

	test('with nothing connected says how to start', async ({ page }) => {
		await openConnectAdmin(page, 'a');
		await expect(page.locator('#connect_requests')).toHaveCount(0);
		await expect(page.locator('#connect_connections')).toContainText(
			'Not connected to any boards yet. Connect to a board or approve a request above.'
		);
		await expect(page.locator('#connect_connections .title #connect_new')).toBeVisible();
	});

	test("this board's address is tested from the summary", async ({ page }) => {
		await openConnectAdmin(page, 'a');
		await page.locator('#connect_self_check').click();
		await expect(page.locator('#flash_message')).toContainText('Other boards can reach this one at garrison-a.test.');
	});

	test('Edit changes the name and whether requests are taken', async ({ page }) => {
		try {
			await openConnectAdmin(page, 'a');
			await page.locator('#connect_edit_identity').click();
			await expect(page).toHaveURL(/connect_action=identity/);
			await expect(page.locator('#unit_name')).toHaveValue('Southern Cross Garrison');

			await page.locator('#unit_name').fill('Southern Cross Garrison NSW');
			await page.locator('input[name="connect_accept"][value="0"]').check();
			await page.getByRole('button', { name: 'Save' }).click();

			await expect(page.locator('#flash_message')).toContainText('Saved.');
			await expect(page).not.toHaveURL(/connect_action=/);
			const garrison = page.locator('#connect_garrison');
			await expect(garrison).toContainText('Southern Cross Garrison NSW');
			await expect(garrison.locator('.events_connect_fact').filter({ hasText: 'Accept Requests' })).toContainText('No');
			expect(await getSetting('events_unit_name')).toBe('Southern Cross Garrison NSW');
			expect(await getSetting('events_connect_accept')).toBe('0');

			// And Cancel leaves it as it is.
			await page.locator('#connect_edit_identity').click();
			await page.locator('#unit_name').fill('Something else');
			await page.getByRole('link', { name: 'Cancel' }).click();
			await expect(page.locator('#connect_garrison')).toContainText('Southern Cross Garrison NSW');
			expect(await getSetting('events_unit_name')).toBe('Southern Cross Garrison NSW');
		} finally {
			await setSettings({ events_unit_name: 'Southern Cross Garrison', events_connect_accept: '1' });
		}
	});

	test('Edit refuses a logo that is not an image, and keeps nothing of it', async ({ page }) => {
		await openConnectAdmin(page, 'a', '&connect_action=identity');
		await page.locator('#unit_logo').setInputFiles({ name: 'logo.png', mimeType: 'image/png', buffer: Buffer.from('not a png') });
		await page.getByRole('button', { name: 'Save' }).click();
		await expect(page.locator('.error')).toContainText('The logo is not a PNG image.');
		expect(await getSetting('events_unit_logo')).toBe('');
	});
});

test.describe('refusing to connect', () => {
	test('a board whose certificate is not trusted', async ({ page }) => {
		await requestFromA(page, 'https://untrusted-b.test');
		await expect(page.locator('.error')).toContainText('is not one this server trusts for that name');
	});

	test('a board whose certificate is for another name', async ({ page }) => {
		await requestFromA(page, 'https://mismatch-b.test');
		await expect(page.locator('.error')).toContainText('is not one this server trusts for that name');
	});

	test('anything that is not https', async ({ page }) => {
		await requestFromA(page, 'http://garrison-b.test');
		await expect(page.locator('.error')).toContainText('Enter the web address of the other board');
	});

	test('a board that is not accepting requests', async ({ page }) => {
		await onBoard('b', () => setSettings({ events_connect_accept: '0' }));
		try {
			await requestFromA(page);
			await expect(page.locator('.error')).toContainText('Redback Garrison is not accepting connection requests.');
		} finally {
			await onBoard('b', () => setSettings({ events_connect_accept: '1' }));
		}
	});

	test('a board with no garrison name cannot connect at all', async ({ page }) => {
		await onBoard('a', () => setSettings({ events_unit_name: '' }));
		try {
			await openConnectAdmin(page, 'a');
			await expect(page.locator('.alert')).toContainText('Name your garrison.');
			await expect(page.locator('#connect_new')).toHaveCount(0);

			await page.locator('#connect_edit_identity').click();
			await page.locator('#unit_name').fill('Southern Cross Garrison');
			await page.getByRole('button', { name: 'Save' }).click();
			await expect(page.locator('#flash_message')).toContainText('Saved.');
			await expect(page.locator('.alert')).toHaveCount(0);
			await expect(page.locator('#connect_new')).toBeVisible();
		} finally {
			await onBoard('a', () => setSettings({ events_unit_name: 'Southern Cross Garrison' }));
		}
	});

	test('a request that does not come from the board it names', async () => {
		// Anybody can send a request claiming to be board A. B calls A to check, and A
		// has no such request, so B turns it away and nobody on B hears of it.
		const answer = await connectPhp(
			'c',
			`$r = events_connect_send_unsigned('https://garrison-b.test', 'request', array(
    'base_url' => 'https://garrison-a.test', 'unit_name' => 'Southern Cross Garrison',
    'request_id' => str_repeat('a', 32), 'nonce' => str_repeat('b', 64),
    'protocol_min' => 1, 'protocol_max' => 1));
echo $r['status'], ' ', $r['json']['error'];`
		);
		expect(answer).toBe('403 unverified');
		expect(await connectionWith('b', 'a')).toBeNull();
		expect(await adminPmSubjects('b')).toEqual([]);
	});

	test('a second request from a domain that already has one waiting', async () => {
		// Somebody with a wildcard certificate could otherwise take every waiting place with
		// subdomains. Two waiting from one domain, one of them already there.
		await connectPhp(
			'b',
			`foreach(array('scg.501st.co', 'scg.com.au') as $address) {
    $db->insert_query('event_plugin_connect_peers', array('address' => $address, 'base_url' => 'https://'.$address,
        'unit_name' => 'Waiting', 'direction' => 'incoming', 'status' => 'awaiting',
        'request_id' => md5($address), 'requested_at' => TIME_NOW));
}
echo 'ok';`
		);
		const ask = (address: string) =>
			connectPhp(
				'c',
				`$r = events_connect_send_unsigned('https://garrison-b.test', 'request', array(
    'base_url' => 'https://${address}', 'unit_name' => 'Skull Squad',
    'request_id' => md5('${address}'), 'nonce' => str_repeat('b', 64),
    'protocol_min' => 1, 'protocol_max' => 1));
echo $r['status'], ' ', $r['json']['error'];`
			);

		// Refused before B calls anybody back, and nobody on B hears of it.
		expect(await ask('skull.501st.co')).toBe('409 domain_waiting');
		expect(await adminPmSubjects('b')).toEqual([]);

		// com.au is the country's, not one garrison's: a request from another name under it
		// gets as far as being checked (and, there being no such board, no further).
		expect(await ask('redback.com.au')).toBe('403 unverified');
	});
});

test.describe('signed messages', () => {
	/** Send B a signed ping from A by hand, so a test can tamper with it. */
	async function pingFromA(tamper: string): Promise<string> {
		return connectPhp(
			'a',
			`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
$from = events_connect_self_address(); $to = $peer['address'];
$timestamp = TIME_NOW; $nonce = str_repeat('c', 32); $secret = $peer['secret'];
$body = json_encode(array('action' => 'ping', 'protocol' => 1, 'data' => array()));
${tamper}
$send = function() use (&$from, &$to, &$timestamp, &$nonce, &$secret, &$body, $peer) {
    $headers = array('X-GC-From: '.$from, 'X-GC-Timestamp: '.$timestamp, 'X-GC-Nonce: '.$nonce,
        'X-GC-Signature: '.events_connect_signature($secret, 'request', 'ping', $from, $to, $timestamp, $nonce, $body));
    $r = events_connect_http(events_connect_endpoint($peer['base_url'], 'ping'), $body, $headers);
    return $r['status'].' '.(isset($r['json']['error']) ? $r['json']['error'] : 'ok');
};
echo $send(), "|", $send();`
		);
	}

	test.beforeEach(async () => {
		await connectBoards('a', 'b');
	});

	test('are accepted once, and a replay is refused', async () => {
		expect(await pingFromA('')).toBe('200 ok|409 replay');
	});

	test('are refused when signed with the wrong secret', async () => {
		expect(await pingFromA(`$secret = str_repeat('0', 64);`)).toBe('401 bad_signature|401 bad_signature');
	});

	test('are refused when the body was changed after signing', async () => {
		const answer = await connectPhp(
			'a',
			`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
$from = events_connect_self_address(); $nonce = events_connect_random_hex(); $timestamp = TIME_NOW;
$signed = json_encode(array('action' => 'ping', 'protocol' => 1, 'data' => array()));
$sent = json_encode(array('action' => 'ping', 'protocol' => 1, 'data' => array('unit_name' => 'Impostor')));
$headers = array('X-GC-From: '.$from, 'X-GC-Timestamp: '.$timestamp, 'X-GC-Nonce: '.$nonce,
    'X-GC-Signature: '.events_connect_signature($peer['secret'], 'request', 'ping', $from, $peer['address'], $timestamp, $nonce, $signed));
$r = events_connect_http(events_connect_endpoint($peer['base_url'], 'ping'), $sent, $headers);
echo $r['status'], ' ', $r['json']['error'];`
		);
		expect(answer).toBe('401 bad_signature');
		expect((await connectionWith('b', 'a'))?.unit_name).toBe('Southern Cross Garrison');
	});

	test('are refused when stamped too far from the clock', async () => {
		expect(await pingFromA(`$timestamp = TIME_NOW - 3600;`)).toBe('401 stale|401 stale');
	});

	test('in a protocol the board does not speak are refused with the range it does', async () => {
		const answer = await connectPhp(
			'a',
			`$r = events_connect_http(events_connect_endpoint('https://garrison-b.test', 'ping'),
    json_encode(array('action' => 'ping', 'protocol' => 99, 'data' => array())));
echo $r['status'], ' ', $r['json']['error'], ' ', $r['json']['protocol']['max'];`
		);
		expect(answer).toBe('426 protocol 1');
	});

	test('for an action the board does not know are refused', async () => {
		const answer = await connectPhp(
			'a',
			`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
$r = events_connect_send($peer, 'teleport', array());
echo $r['status'], ' ', $r['error'];`
		);
		expect(answer).toBe("404 their version of the plugin does not understand that yet");
	});
});

test.describe('disconnecting', () => {
	test.beforeEach(async () => {
		await connectBoards('a', 'b');
	});

	test('ends the connection on both boards and tells the other one', async ({ page }) => {
		const connection = await connectionWith('a', 'b');
		await openConnectAdmin(page, 'a', `&connect_action=view&id=${connection?.id}`);
		await expect(page.locator('body')).not.toContainText('Certificate');
		await expect(page.locator('body')).not.toContainText(String(connection?.peer_fingerprint));
		await page.locator('#connect_sever').click();
		await page.getByRole('button', { name: 'Disconnect' }).click();
		await expect(page.locator('#flash_message')).toContainText('Disconnected from Redback Garrison.');

		expect((await connectionWith('a', 'b'))?.status).toBe('severed');
		const theirs = await connectionWith('b', 'a');
		expect(theirs?.status).toBe('severed');
		expect(theirs?.ended_by).toBe('them');
		expect(await adminPmSubjects('b')).toContain('Garrison Connect: Southern Cross Garrison disconnected');
	});

	test('reaches the other board later if it was not there to hear it', async () => {
		await setPluginActive('b', false);
		try {
			await connectPhp(
				'a',
				`$peer = $db->fetch_array($db->simple_select('event_plugin_connect_peers', '*', "status = 'active'"));
$r = events_connect_sever($peer); echo $r['told'] ? 'told' : 'not told';`
			);
		} finally {
			await setPluginActive('b', true);
		}

		expect((await connectionWith('a', 'b'))?.status).toBe('severed');
		expect((await connectionWith('b', 'a'))?.status).toBe('active');

		// B's daily check-in is answered, signed, with "ended".
		await runConnectTask('b');

		expect((await connectionWith('b', 'a'))?.status).toBe('severed');
		expect(await adminPmSubjects('b')).toContain('Garrison Connect: Southern Cross Garrison disconnected');
	});
});
