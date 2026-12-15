<?php
/**
 * Garrison Connect: which of this board's members have signed up to another board's event.
 *
 * connect_mirror_members  one row per mirror and member of this board who has appeared on
 *                         that event's roster, kept after they leave it. A notice from the
 *                         board that runs the event is PM'd only to a member listed here
 *                         for one of that board's mirrors (events_connect_api_notice()):
 *                         without it, any connected board could PM any member of this board
 *                         as the board itself. Kept after they leave because the notice
 *                         that says they were removed arrives after the roster that dropped
 *                         them.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    if(!$db->table_exists("event_plugin_connect_mirror_members"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_mirror_members` (
            `mirror_id` int(11) NOT NULL,
            `user_id` int(11) NOT NULL,
            PRIMARY KEY (`mirror_id`, `user_id`),
            KEY `user_id` (`user_id`)
        ) ENGINE=MyISAM {$charset};");
    }

    // Whoever is signed up to a copy with full signups already, so the notices about them
    // keep arriving before the next roster lists them again.
    $db->write_query("INSERT IGNORE INTO `" . TABLE_PREFIX . "event_plugin_connect_mirror_members` (mirror_id, user_id)
        SELECT e.connect_mirror_id, r.user_id
        FROM `" . TABLE_PREFIX . "event_plugin_rsvps` r
        JOIN `" . TABLE_PREFIX . "event_plugin_events` e ON e.id = r.event_id
        JOIN `" . TABLE_PREFIX . "event_plugin_connect_mirrors` m ON m.id = e.connect_mirror_id
        WHERE r.source_host = '' AND e.connect_mirror_id > 0 AND m.mode = 'full'");
};
