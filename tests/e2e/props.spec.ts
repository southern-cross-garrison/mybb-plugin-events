import { Page } from '@playwright/test';
import { test, expect } from '../helpers/fixtures';
import { gotoEventsAdmin, loginAs, loginToAdminCp } from '../helpers/auth';
import { createEvent, getEvent, getThreadFirstPost, query, T } from '../helpers/db';

/**
 * Whether troopers may bring blasters and other hand-held props. A troop allows them unless
 * its coordinator says otherwise, and only a troop that turns them away says anything about
 * it - an event that said nothing always meant they were welcome.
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

async function calendarText(page: Page, eventId: number): Promise<string> {
	return (await (await page.request.get(`/ical.php?id=${eventId}`)).text()).replace(
		/\r\n[ \t]/g,
		''
	);
}

test.describe('blasters and props', () => {
	test('a troop that turns props away says so on the event, its announcement and its calendar entry', async ({
		page,
	}) => {
		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');

		const box = page.locator('#event_form_props_allowed');
		await expect(box).toBeChecked();

		await page.locator('#event_form_title').fill('Hospital Visit');
		await page.locator('#event_form_status').selectOption('live');
		await page.locator('#event_form_region').selectOption('Hunter');
		await fillDateTime(page, 'event_form_start_date', '2026-10-24 10:00');
		await fillDateTime(page, 'event_form_end_date', '2026-10-24 16:00');
		await box.uncheck();
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#event_props')).toHaveText('Blasters and props: Not allowed');

		const eventId = await eventIdByTitle('Hospital Visit');
		const event = await getEvent(eventId);
		expect(Number(event.props_allowed)).toBe(0);

		const post = await getThreadFirstPost(Number(event.thread_id));
		expect(post.message).toContain('[b]Props:[/b] no blasters or other hand-held props');

		expect(await calendarText(page, eventId)).toContain('No blasters or other hand-held props.');

		// Edited again, the box is as it was saved; ticked, the event says nothing more.
		await page.goto(`/manage_event.php?id=${eventId}`);
		await expect(box).not.toBeChecked();
		await box.check();
		await page.locator('#manage_event_submit').click();

		await expect(page.locator('#event_start')).toBeVisible();
		await expect(page.locator('#event_props')).toHaveCount(0);
		expect(Number((await getEvent(eventId)).props_allowed)).toBe(1);
		const updated = await getThreadFirstPost(Number(event.thread_id));
		expect(updated.message).not.toContain('[b]Props:[/b]');
	});

	test('a troop allows props unless told otherwise, and a social event never mentions them', async ({
		page,
	}) => {
		const allowed = await createEvent({ title: 'Shopping Centre Troop' });
		const social = await createEvent({
			title: 'Garrison Dinner',
			eventType: 'social',
			propsAllowed: false,
		});

		await loginAs(page, 'trooper1');
		for (const eventId of [allowed, social]) {
			await page.goto(`/event.php?id=${eventId}`);
			await expect(page.locator('#event_start')).toBeVisible();
			await expect(page.locator('#event_props')).toHaveCount(0);
			expect(await calendarText(page, eventId)).not.toContain('blasters');
		}

		// The box is a troop's alone, on both forms.
		await loginAs(page, 'gec');
		await page.goto('/manage_event.php');
		await expect(page.locator('#event_form_props_allowed')).toBeVisible();
		await page.locator('#event_form_event_type').selectOption('social');
		await expect(page.locator('#event_form_props_allowed')).toBeHidden();
	});

	test('the Admin CP form saves the same field', async ({ page }) => {
		const eventId = await createEvent({ title: 'School Fete' });

		await loginToAdminCp(page);
		await gotoEventsAdmin(page, `&action=edit&id=${eventId}`);

		const box = page.locator('#props_allowed');
		await expect(box).toBeChecked();
		await box.uncheck();
		await page.locator('input[type="submit"][value="Update Event"]').click();
		await expect(page.locator('#flash_message')).toBeVisible();
		expect(Number((await getEvent(eventId)).props_allowed)).toBe(0);

		await gotoEventsAdmin(page, `&action=edit&id=${eventId}`);
		await expect(box).not.toBeChecked();
		await page.locator('#event_type').selectOption('social');
		await expect(box).toBeHidden();
	});
});
