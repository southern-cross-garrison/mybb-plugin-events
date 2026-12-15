import { Page } from '@playwright/test';
import { test, expect } from '../helpers/fixtures';
import { gotoEventsAdmin, loginAs, loginToAdminCp } from '../helpers/auth';
import { createEvent, getEvent, getEventDays, getThreadFirstPost, query, T, uid } from '../helpers/db';
import { runPhp } from '../helpers/container';

/**
 * An arrival time is when members should turn up - for a troop, usually a while before the
 * start, to kit up. It is a time on the start date, and on each day of a multi-day event:
 * blank (which is the start), the start itself, or earlier, never later. Calendar entries
 * run from it to the end.
 */

async function fillDateTime(page: Page, id: string, value: string) {
	const [date, time] = value.split(' ');
	await page.locator(`#${id}`).fill(date);
	await page.locator(`#${id}_time`).fill(time);
}

async function eventIdByTitle(title: string): Promise<number> {
	const rows = await query(`SELECT id FROM ${T('event_plugin_events')} WHERE title = ?`, [title]);
	expect(rows).toHaveLength(1);
	return Number((rows[0] as any).id);
}

/** The DTSTART and DTEND of each VEVENT, in order. */
async function calendarSpans(page: Page, eventId: number): Promise<string[]> {
	const body = (await (await page.request.get(`/ical.php?id=${eventId}`)).text()).replace(
		/\r\n[ \t]/g,
		''
	);
	return body
		.split('BEGIN:VEVENT')
		.slice(1)
		.map(
			(block) =>
				`${block.match(/^DTSTART:(.*)$/m)?.[1].trim()} - ${block.match(/^DTEND:(.*)$/m)?.[1].trim()}`
		);
}

test.describe('arrival time', () => {
	test('an earlier arrival is saved and shown on the event and in its announcement', async ({
		page,
	}) => {
		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');

		await page.locator('#event_form_title').fill('Early Arrival Troop');
		await page.locator('#event_form_status').selectOption('live');
		await page.locator('#event_form_region').selectOption('Hunter');
		await fillDateTime(page, 'event_form_start_date', '2026-10-24 10:00');
		await page.locator('#event_form_arrival_time').fill('09:15');
		await fillDateTime(page, 'event_form_end_date', '2026-10-24 16:00');
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#event_arrival')).toHaveText('Saturday, Oct 24 at 09:15');
		await expect(page.locator('#event_start')).toHaveText('Saturday, Oct 24 at 10:00');

		const eventId = await eventIdByTitle('Early Arrival Troop');
		const event = await getEvent(eventId);
		expect(String(event.arrival_time)).toBe('09:15:00');

		const post = await getThreadFirstPost(Number(event.thread_id));
		expect(post.message).toMatch(/\[b\]Arrive:\[\/b\] [^\n]*09:15/);

		// Edited again, the box shows what was saved.
		await page.goto(`/manage_event.php?id=${eventId}`);
		await expect(page.locator('#event_form_arrival_time')).toHaveValue('09:15');
	});

	test('an arrival later than the start is refused, and one at the start adds nothing', async ({
		page,
	}) => {
		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');

		await page.locator('#event_form_title').fill('Late Arrival Troop');
		await fillDateTime(page, 'event_form_start_date', '2026-10-24 10:00');
		await page.locator('#event_form_arrival_time').fill('10:30');
		await fillDateTime(page, 'event_form_end_date', '2026-10-24 16:00');
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#manage_event_errors')).toContainText(
			'The arrival time cannot be later than the start.'
		);
		await expect(page.locator('#event_form_arrival_time')).toHaveValue('10:30');
		expect(
			await query(`SELECT id FROM ${T('event_plugin_events')} WHERE title = 'Late Arrival Troop'`)
		).toHaveLength(0);

		await page.locator('#event_form_arrival_time').fill('10:00');
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#event_start')).toBeVisible();
		await expect(page.locator('#event_arrival')).toHaveCount(0);
		const event = await getEvent(await eventIdByTitle('Late Arrival Troop'));
		expect(String(event.arrival_time)).toBe('10:00:00');
	});

	test('each day of a multi-day event has its own arrival, no later than its start', async ({
		page,
	}) => {
		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');

		await page.locator('#event_form_title').fill('Weekend Arrival Troop');
		await fillDateTime(page, 'event_form_start_date', '2026-10-24 09:00');
		await fillDateTime(page, 'event_form_end_date', '2026-10-25 17:00');
		await page.locator('#event_form_arrival_time').fill('08:30');

		// Each day starts out arriving when the event does, as it starts out on its hours.
		const arrival = (date: string) =>
			page.locator(`[data-events-day-date="${date}"] [data-events-day-time="arrival"]`);
		await expect(arrival('2026-10-24')).toHaveValue('08:30');
		await expect(arrival('2026-10-25')).toHaveValue('08:30');

		await page
			.locator('[data-events-day-date="2026-10-25"] [data-events-day-time="start"]')
			.fill('10:00');
		await arrival('2026-10-25').fill('10:30');
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#manage_event_errors')).toContainText(
			'The arrival time for 2026-10-25 cannot be later than its start time.'
		);

		await arrival('2026-10-25').fill('09:30');
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#event_days li.event_day')).toHaveText([
			'Sat 24 Oct 2026 (09:00 - 17:00), arrive 08:30',
			'Sun 25 Oct 2026 (10:00 - 17:00), arrive 09:30',
		]);
		const days = await getEventDays(await eventIdByTitle('Weekend Arrival Troop'));
		expect(days.map((day: any) => String(day.arrival_time))).toEqual(['08:30:00', '09:30:00']);
	});

	test('calendar entries run from the arrival to the end', async ({ page }) => {
		const single = await createEvent({
			title: 'Arrival Calendar Troop',
			start: '2026-10-20 10:00:00',
			arrival: '09:15:00',
			end: '2026-10-20 16:00:00',
		});
		const weekend = await createEvent({
			title: 'Arrival Calendar Weekend',
			start: '2026-10-17 09:00:00',
			end: '2026-10-18 16:00:00',
			days: [
				{ date: '2026-10-17', arrival: '08:30:00', start: '09:00:00', end: '17:00:00' },
				{ date: '2026-10-18', start: '10:00:00', end: '16:00:00' },
			],
		});

		await loginAs(page, 'trooper1');
		expect(await calendarSpans(page, single)).toEqual(['20261020T091500Z - 20261020T160000Z']);
		expect(await calendarSpans(page, weekend)).toEqual([
			'20261017T083000Z - 20261017T170000Z',
			'20261018T100000Z - 20261018T160000Z',
		]);
	});

	test('the Admin CP form sets it too', async ({ page }) => {
		const eventId = await createEvent({
			title: 'Admin Arrival Troop',
			start: '2026-10-20 10:00:00',
			arrival: '09:15:00',
			end: '2026-10-20 16:00:00',
		});

		await loginToAdminCp(page);
		await gotoEventsAdmin(page, `&action=edit&id=${eventId}`);
		await expect(page.locator('#arrival_time')).toHaveValue('09:15');

		await page.locator('#arrival_time').fill('08:45');
		await page.locator('input[type="submit"][value="Update Event"]').click();
		await expect(page.locator('#flash_message')).toBeVisible();

		expect(String((await getEvent(eventId)).arrival_time)).toBe('08:45:00');
	});

	test('a save that never went through the form cannot store an arrival after the start', async () => {
		// A Garrison Connect copy, the demo seed and the tests all hand events_save_event()
		// input the form never validated.
		const eventId = await createEvent({
			title: 'Unvalidated Arrival Troop',
			start: '2026-10-20 10:00:00',
			end: '2026-10-20 16:00:00',
		});

		await runPhp(`
require_once MYBB_ROOT.'inc/plugins/events/inc/events_form.php';
$input = events_event_form_values(events_get_event(${eventId}));
$input['arrival_time'] = '11:00';
events_save_event(${eventId}, $input, ${uid('gec')});
`);

		expect((await getEvent(eventId)).arrival_time).toBeNull();
	});
});
