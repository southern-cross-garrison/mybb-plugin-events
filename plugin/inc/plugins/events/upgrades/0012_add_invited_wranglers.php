<?php
/**
 * Invited wranglers: people with no forum account a Garrison member brings along to
 * wrangle a troop.
 *
 * events.guests_allowed  whether an event takes them. Off for every event written before
 *                        the column existed, since none of them offered it.
 *
 * rsvp_guests            one row per guest, owned by the member who invited them (always
 *                        this board's: user_id with no host). Not a row in rsvps, which
 *                        everything from reminders to Connect rosters reads as members:
 *                        a guest only ever joins the wrangler queues
 *                        (events_signup_queues()). status and claimed_at are the guest's
 *                        place on an event with no days, as rsvps.status and rsvp_date
 *                        are a member's.
 *
 * rsvp_guest_days        a guest's claim on one day, as rsvp_days is a member's: its own
 *                        place in that day's wrangler queue, ordered by claimed_at.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    if(!$db->field_exists("guests_allowed", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `guests_allowed` tinyint(1) NOT NULL DEFAULT 0 AFTER `props_allowed`");
    }

    if(!$db->table_exists("event_plugin_rsvp_guests"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_rsvp_guests` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `event_id` int(11) NOT NULL,
            `user_id` int(11) NOT NULL,
            `name` varchar(100) NOT NULL,
            `wwcc` varchar(64) NOT NULL DEFAULT '',
            `status` enum('attending','waitlisted') NOT NULL DEFAULT 'attending',
            `claimed_at` datetime NOT NULL,
            PRIMARY KEY (`id`),
            KEY `event_id` (`event_id`),
            KEY `user_id` (`user_id`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_rsvp_guest_days"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_rsvp_guest_days` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `guest_id` int(11) NOT NULL,
            `event_day_id` int(11) NOT NULL,
            `status` enum('attending','waitlisted') NOT NULL DEFAULT 'attending',
            `claimed_at` datetime NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `guest_day` (`guest_id`, `event_day_id`),
            KEY `event_day_id` (`event_day_id`)
        ) ENGINE=MyISAM {$charset};");
    }
};
