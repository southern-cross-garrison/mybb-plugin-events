<?php
/**
 * Garrison Connect: events other boards publish here.
 *
 * connect_mirrors       one row per event another board has sent, whether or not it is on
 *                       this board: `snapshot` is the event as last sent, and `local_event_id`
 *                       the event it is shown as here, 0 while its region is not shown
 *                       (events_connect_local_region()). `state` is removed when this
 *                       board's administrator took it off - a later update must not put it
 *                       back - and withdrawn or severed when it went from the other side.
 *
 * events.connect_mirror_id   the mirror an event shows, 0 for this board's own events. On
 *                            the event row so anything holding one can tell without a join.
 * events.timezone            the zone a mirror's wall clocks are in - the board it came
 *                            from's - and '' for this board's own events, whose zone is the
 *                            board's (events_event_timezone_name()).
 * event_days.connect_remote_day_id   which of the other board's days a mirror's day is, so a
 *                                    signup sent there names their day rather than ours.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    if(!$db->table_exists("event_plugin_connect_mirrors"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_mirrors` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `peer_id` int(11) NOT NULL,
            `remote_event_id` int(11) NOT NULL,
            `local_event_id` int(11) NOT NULL DEFAULT 0,
            `mode` enum('oot','full') NOT NULL DEFAULT 'oot',
            `revision` int(10) unsigned NOT NULL DEFAULT 0,
            `roster_revision` int(10) unsigned NOT NULL DEFAULT 0,
            `credits_revision` int(10) unsigned NOT NULL DEFAULT 0,
            `remote_region` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
            `remote_url` varchar(255) NOT NULL DEFAULT '',
            `snapshot` mediumtext,
            `state` enum('active','removed','withdrawn','severed') NOT NULL DEFAULT 'active',
            `removed_by` int(11) NOT NULL DEFAULT 0,
            `removed_at` int(10) unsigned NOT NULL DEFAULT 0,
            `updated_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `peer_event` (`peer_id`, `remote_event_id`),
            KEY `local_event_id` (`local_event_id`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->field_exists("connect_mirror_id", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `connect_mirror_id` int(11) NOT NULL DEFAULT 0,
            ADD KEY `connect_mirror_id` (`connect_mirror_id`)");
    }

    if(!$db->field_exists("timezone", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `timezone` varchar(64) NOT NULL DEFAULT ''");
    }

    if(!$db->field_exists("connect_remote_day_id", "event_plugin_event_days"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_event_days`
            ADD `connect_remote_day_id` int(11) NOT NULL DEFAULT 0");
    }
};
