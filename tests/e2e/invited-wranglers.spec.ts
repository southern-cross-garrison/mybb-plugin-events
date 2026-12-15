import type { Page } from '@playwright/test';
import { test, expect } from '../helpers/fixtures';
import { gotoEventsAdmin, loginAs, loginToAdminCp } from '../helpers/auth';
import { runPhp } from '../helpers/container';
import { relativeToTestNow } from '../helpers/clock';
import { signUpThroughWizard } from '../helpers/rsvp';
import { setSettings, withSettings } from '../helpers/settings';
import {
	countPrivateMessages,
	createEvent,
	createRsvp,
	execute,
	getEvent,
	getEventDays,
	getGuests,
	getRsvpStatus,
	T,
	uid,
} from '../helpers/db';

/**
 * Invited wranglers: a member of the Garrison Members Group can sign up wranglers who
 * have no forum account. Each takes a wrangler place of their own and is waitlisted like
 * anybody else, comes on the member's days, and goes when the member does. The board
 * turns the feature on, says how many each member may bring and whether new events
 * start with it; each event says whether it takes them.
 *
 * trooper1 and gec are Garrison members; trooper2 and wrangler are not.
 */

let restoreSettings: (() => Promise<void>) | null = null;

test.beforeEach(async () => {
	restoreSettings = await withSettings({
		events_guests_enabled: '1',
		events_guests_max: '2',
		events_guests_default: '0',
	});
});

test.afterEach(async () => {
	await restoreSettings?.();
	restoreSettings = null;
});

/** The attendance step, with a guest row added by hand: a POST the form never offered. */
async function forgeGuest(page: Page, eventId: number, role: string, names: string[]) {
	await page.goto(`/rsvp.php?id=${eventId}`);
	await page.locator(`#signup_role_${role}`).check();
	await page.evaluate((guests) => {
		const form = document.querySelector('#rsvp_submit')!.closest('form')!;
		const add = (name: string, value: string) => {
			const input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			form.appendChild(input);
		};
		document.querySelectorAll('.signup_guests_section').forEach((node) => node.remove());
		add('bring_guests', '1');
		guests.forEach((guest, index) => add(`guests[${index}][name]`, guest));
	}, names);
	await page.locator('#rsvp_submit').click();
	await page.waitForLoadState('domcontentloaded');
}

async function wranglerCount(eventId: number): Promise<number> {
	return Number(
		await runPhp(`
require_once MYBB_ROOT.'inc/plugins/events/inc/events_functions.php';
echo events_rsvp_count(${eventId}, 'wrangler');
`)
	);
}

test.describe('invited wranglers', () => {
	test('each guest takes a wrangler place, and waits for one like anybody else', async ({ page }) => {
		const eventId = await createEvent({
			title: 'Hospital Wing Troop',
			guestsAllowed: true,
			maxWranglers: 2,
		});

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, {
			role: 'wrangler',
			guests: [{ name: 'Jane Smith' }, { name: 'Bob Jones' }],
			beforeConfirm: async (confirm) => {
				await expect(confirm.locator('#confirm_guests')).toHaveText(
					'Invited wranglers: Jane Smith, Bob Jones (waitlist)'
				);
			},
		});
		await expect(page.locator('#rsvp_summary_guests')).toHaveText(
			'Invited wranglers: Jane Smith, Bob Jones (waitlist)'
		);

		expect((await getGuests(eventId, 'trooper1')).map((g) => `${g.name}:${g.status}`)).toEqual([
			'Jane Smith:attending',
			'Bob Jones:waitlisted',
		]);
		expect(await wranglerCount(eventId)).toBe(2);

		// A member signing up now queues behind the guest already waiting.
		await loginAs(page, 'wrangler');
		await signUpThroughWizard(page, eventId, { role: 'wrangler' });
		expect(await getRsvpStatus(eventId, 'wrangler', 'wrangler')).toBe('waitlisted');

		const guestRow = page.locator('#rsvp_list .rsvp_row[data-guest]');
		await page.goto(`/event.php?id=${eventId}`);
		await expect(guestRow).toHaveCount(1);
		await expect(guestRow.locator('.rsvp_username')).toHaveText('Jane Smith');
		await expect(guestRow.locator('.rsvp_guest_of')).toHaveText('Guest of trooper1');
		await expect(page.locator('#waitlist_rows .waitlist_row .rsvp_username')).toHaveText([
			'Bob Jones',
			'wrangler',
		]);

		// Renamed, a guest keeps their place.
		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, {
			role: 'wrangler',
			guests: [{ name: 'Janet Smith' }, { name: 'Bob Jones' }],
		});
		expect((await getGuests(eventId, 'trooper1')).map((g) => `${g.name}:${g.status}`)).toEqual([
			'Janet Smith:attending',
			'Bob Jones:waitlisted',
		]);

		// Dropping one gives the place to the next in the queue: the other guest.
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Bob Jones' }] });
		expect((await getGuests(eventId, 'trooper1')).map((g) => `${g.name}:${g.status}`)).toEqual([
			'Bob Jones:attending',
		]);
		expect(await getRsvpStatus(eventId, 'wrangler', 'wrangler')).toBe('waitlisted');

		// Withdrawing takes the guests too, and the member waiting is told they have a place.
		await page.goto(`/rsvp.php?id=${eventId}`);
		await page.locator('#signup_role_none').check();
		await page.locator('#rsvp_submit').click();
		await page.locator('#rsvp_submit').click();
		await expect(page.locator('#rsvp_success_message')).toBeVisible();

		expect(await getGuests(eventId, 'trooper1')).toEqual([]);
		expect(await getRsvpStatus(eventId, 'wrangler', 'wrangler')).toBe('attending');
		expect(await countPrivateMessages('wrangler', 'You have a place%')).toBe(1);
	});

	test('a member signing up in the same second as somebody’s guests still queues behind them', async ({
		page,
	}) => {
		const eventId = await createEvent({ title: 'Same Second Troop', guestsAllowed: true, maxWranglers: 2 });

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, {
			role: 'wrangler',
			guests: [{ name: 'Jane Smith' }, { name: 'Bob Jones' }],
		});
		await createRsvp(eventId, 'wrangler', { role: 'wrangler', status: 'waitlisted' });

		// Claims are to the second: put all four in one, as two quick signups can be.
		const second = relativeToTestNow({ days: 0 });
		await execute(`UPDATE ${T('event_plugin_rsvps')} SET rsvp_date = ? WHERE event_id = ?`, [second, eventId]);
		await execute(`UPDATE ${T('event_plugin_rsvp_guests')} SET claimed_at = ? WHERE event_id = ?`, [second, eventId]);
		await runPhp(`
require_once MYBB_ROOT.'inc/plugins/events/inc/events_functions.php';
events_rebalance_waitlist(${eventId});
`);

		expect((await getGuests(eventId, 'trooper1')).map((g) => `${g.name}:${g.status}`)).toEqual([
			'Jane Smith:attending',
			'Bob Jones:waitlisted',
		]);
		expect(await getRsvpStatus(eventId, 'wrangler', 'wrangler')).toBe('waitlisted');

		await page.goto(`/event.php?id=${eventId}`);
		await expect(page.locator('#waitlist_rows .waitlist_row .rsvp_username')).toHaveText([
			'Bob Jones',
			'wrangler',
		]);
	});

	test('a guest is on the attendance sheet with the member’s contact details, and in the Admin CP', async ({
		page,
	}) => {
		const eventId = await createEvent({ title: 'Library Open Day', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });

		await loginAs(page, 'gec');
		await page.goto(`/event.php?id=${eventId}&action=attendance`);
		const row = page.locator('tbody.attendee_group[data-guest]');
		await expect(row.locator('.attendee_preferred_name')).toHaveText('Jane Smith');
		await expect(row.locator('.attendee_username')).toHaveText('Guest of trooper1');
		await expect(row.locator('.attendee_role')).toHaveText('Wrangler');
		await expect(row.locator('.attendee_mobile')).toHaveText('0400 000 002');

		await loginToAdminCp(page);
		await gotoEventsAdmin(page, `&action=rsvps&event_id=${eventId}`);
		await expect(page.getByText('Jane Smith (guest of trooper1)')).toBeVisible();
	});

	test('the troop report draft lists guests by name with the wranglers', async ({ page }) => {
		const eventId = await createEvent({ title: 'Fun Run Troop', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });

		const draft = await runPhp(`
require_once MYBB_ROOT.'inc/plugins/events/inc/events_troop_report.php';
echo events_troop_report_draft(events_get_event(${eventId}));
`);
		const wranglers = draft.slice(draft.indexOf('[b]Wranglers:[/b]'));
		expect(wranglers).toContain('[*]Jane Smith - guest of trooper1\n');
		expect(wranglers).toContain('[*]Ash - trooper1\n');
	});

	test('only Garrison members can invite, and never more than the board allows', async ({ page }) => {
		const eventId = await createEvent({ title: 'Street Parade', guestsAllowed: true });

		await loginAs(page, 'wrangler');
		await page.goto(`/rsvp.php?id=${eventId}`);
		await expect(page.locator('#signup_role_wrangler')).toBeVisible();
		await expect(page.locator('#signup_bring_guests')).toHaveCount(0);

		// A member who could never invite anybody has guests read as nothing at all.
		await forgeGuest(page, eventId, 'wrangler', ['Jane Smith']);
		await expect(page.locator('#rsvp_page')).toHaveAttribute('data-rsvp-step', 'confirm');
		await expect(page.locator('#confirm_guests')).toHaveCount(0);
		await page.locator('#rsvp_submit').click();
		await expect(page.locator('#rsvp_success_message')).toBeVisible();
		expect(await getGuests(eventId, 'wrangler')).toEqual([]);

		await setSettings({ events_guests_max: '1' });
		await loginAs(page, 'trooper1');
		await page.goto(`/rsvp.php?id=${eventId}`);
		await expect(page.locator('[data-guest-index]')).toHaveCount(1);
		await forgeGuest(page, eventId, 'wrangler', ['Jane Smith', 'Bob Jones']);
		await expect(page.locator('#rsvp_errors')).toContainText('You can invite at most 1 wrangler.');
		expect(await getGuests(eventId, 'trooper1')).toEqual([]);
	});

	test('nothing is offered on an event that does not take guests, or a social event', async ({
		page,
	}) => {
		const off = await createEvent({ title: 'Quiet Troop' });
		const social = await createEvent({ title: 'Garrison BBQ', eventType: 'social', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		for (const eventId of [off, social]) {
			await page.goto(`/rsvp.php?id=${eventId}`);
			await expect(page.locator('#rsvp_submit')).toBeVisible();
			await expect(page.locator('#signup_bring_guests')).toHaveCount(0);
		}
	});

	test('an event that requires a working with children check asks for each guest’s own', async ({
		page,
	}) => {
		const eventId = await createEvent({ title: 'School Visit', guestsAllowed: true, requiresWwcc: true });

		await loginAs(page, 'trooper1');
		await page.goto(`/rsvp.php?id=${eventId}`);
		await page.locator('#signup_role_wrangler').check();
		await page.locator('#signup_bring_guests').check();
		await page.locator('#guest_0_name').fill('Jane Smith');
		await page.locator('#rsvp_submit').click();
		await expect(page.locator('#rsvp_errors')).toContainText('Please enter a WWCC number and expiry for each wrangler you are inviting.');

		await signUpThroughWizard(page, eventId, {
			role: 'wrangler',
			guests: [{ name: 'Jane Smith', wwcc: 'WWC9001 exp 2028-05' }],
		});
		expect((await getGuests(eventId, 'trooper1'))[0].wwcc).toBe('WWC9001 exp 2028-05');

		await loginAs(page, 'gec');
		await page.goto(`/event.php?id=${eventId}&action=attendance`);
		await expect(page.locator('tbody.attendee_group[data-guest] .attendee_wwcc')).toHaveText('WWC9001 exp 2028-05');
	});

	test('guests come on the member’s days', async ({ page }) => {
		const first = relativeToTestNow({ days: 7 }).slice(0, 10);
		const second = relativeToTestNow({ days: 8 }).slice(0, 10);
		const eventId = await createEvent({
			title: 'Comic Con Weekend',
			guestsAllowed: true,
			start: `${first} 09:00:00`,
			end: `${second} 17:00:00`,
			days: [{ date: first }, { date: second }],
		});
		const [day1, day2] = (await getEventDays(eventId)).map((day: any) => Number(day.id));

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });
		expect((await getGuests(eventId, 'trooper1'))[0].days).toEqual({ [day1]: 'attending', [day2]: 'attending' });

		await signUpThroughWizard(page, eventId, { role: 'wrangler', dayRoles: { [day2]: 'none' } });
		expect((await getGuests(eventId, 'trooper1'))[0].days).toEqual({ [day1]: 'attending' });
	});

	test('a coordinator removing the member removes their guests', async ({ page }) => {
		const eventId = await createEvent({ title: 'Charity Gala', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });
		expect(await getGuests(eventId, 'trooper1')).toHaveLength(1);

		await runPhp(`
require_once MYBB_ROOT.'inc/plugins/events/inc/events_remove_signup.php';
events_remove_signup(${eventId}, ${uid('trooper1')}, ${uid('gec')});
`);
		expect(await getGuests(eventId, 'trooper1')).toEqual([]);
	});

	test('turning the feature off keeps the guests already signed up, and adds no more', async ({
		page,
	}) => {
		const eventId = await createEvent({ title: 'Museum Night', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });

		await setSettings({ events_guests_enabled: '0' });

		await page.goto(`/event.php?id=${eventId}`);
		await expect(page.locator('#rsvp_list .rsvp_row[data-guest] .rsvp_username')).toHaveText('Jane Smith');

		await page.goto(`/rsvp.php?id=${eventId}`);
		await expect(page.locator('[data-guest-index]')).toHaveCount(1);
		await expect(page.locator('#guest_0_name')).toHaveValue('Jane Smith');

		await forgeGuest(page, eventId, 'wrangler', ['Jane Smith', 'Bob Jones']);
		await expect(page.locator('#rsvp_errors')).toContainText('You cannot invite wranglers to this event.');
		expect((await getGuests(eventId, 'trooper1')).map((g) => g.name)).toEqual(['Jane Smith']);
	});
});

test.describe('invited wranglers on the event forms and settings', () => {
	test('the board’s default decides a new event’s box, on both forms', async ({ page }) => {
		await setSettings({ events_guests_default: '1' });

		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');
		const box = page.locator('#event_form_guests_allowed');
		await expect(box).toBeChecked();
		await page.locator('#event_form_event_type').selectOption('social');
		await expect(box).toBeHidden();

		const eventId = await createEvent({ title: 'Parade Day' });
		await loginToAdminCp(page);
		await gotoEventsAdmin(page, `&action=edit&id=${eventId}`);
		const adminBox = page.locator('#guests_allowed');
		await expect(adminBox).not.toBeChecked();
		await adminBox.check();
		await page.locator('input[type="submit"][value="Update Event"]').click();
		await expect(page.locator('#flash_message')).toBeVisible();
		expect(Number((await getEvent(eventId)).guests_allowed)).toBe(1);

		// With the feature off neither form asks, and saving leaves the event as it was.
		await setSettings({ events_guests_enabled: '0' });
		await gotoEventsAdmin(page, `&action=edit&id=${eventId}`);
		await expect(page.locator('#guests_allowed')).toHaveCount(0);
		await page.locator('input[type="submit"][value="Update Event"]').click();
		await expect(page.locator('#flash_message')).toBeVisible();
		expect(Number((await getEvent(eventId)).guests_allowed)).toBe(1);
	});

	test('the settings page turns it on, and hides the rest while it is off', async ({ page }) => {
		await setSettings({ events_guests_enabled: '0' });

		await loginToAdminCp(page);
		await gotoEventsAdmin(page, '&action=settings');
		await expect(page.locator('#row_guests_max')).toBeHidden();
		await page.locator('#guests_enabled_yes').check();
		await expect(page.locator('#row_guests_max')).toBeVisible();

		// The box refuses it in the browser; the server is asked as a forged post would.
		await page.locator('#guests_max').evaluate((box) => box.removeAttribute('min'));
		await page.locator('#guests_max').fill('0');
		await page.getByRole('button', { name: 'Save Settings' }).click();
		await expect(page.locator('.error')).toContainText('Invited Wranglers per Member must be a whole number from 1 to 20.');

		await page.locator('#guests_max').fill('3');
		await page.locator('#guests_default_yes').check();
		await page.getByRole('button', { name: 'Save Settings' }).click();
		await expect(page.locator('#flash_message')).toContainText('Settings updated successfully.');

		const values = await runPhp(
			`echo $mybb->settings['events_guests_enabled'], $mybb->settings['events_guests_max'], $mybb->settings['events_guests_default'];`
		);
		expect(values).toBe('131');
	});
});

test.describe('invited wranglers without JavaScript', () => {
	test.use({ javaScriptEnabled: false });

	test('the box opens the list, and a guest can be signed up', async ({ page }) => {
		const eventId = await createEvent({ title: 'Lantern Walk', guestsAllowed: true });

		await loginAs(page, 'trooper1');
		await page.goto(`/rsvp.php?id=${eventId}`);
		await expect(page.locator('#guest_0_name')).toBeHidden();
		await page.locator('#signup_bring_guests').check();
		await expect(page.locator('#guest_0_name')).toBeVisible();

		await signUpThroughWizard(page, eventId, { role: 'wrangler', guests: [{ name: 'Jane Smith' }] });
		expect((await getGuests(eventId, 'trooper1')).map((g) => g.name)).toEqual(['Jane Smith']);
	});
});
