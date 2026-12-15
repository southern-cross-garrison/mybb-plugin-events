<?php
/**
 * Garrison Connect: signups from members of other boards.
 *
 * Every trooper is now a pair: `source_host`, the address of the board their account is
 * on, and `user_id`, their uid there. '' is this board, so every signup and attendance
 * row there already was reads as this board's member, unchanged - and stays that way if
 * the board ever moves domain, which writing its own address in would not survive. Two
 * members of two other boards who share a uid are two different pairs, which is why the
 * unique keys are rebuilt to include the host.
 *
 * connect_members holds what this board knows about a member of another board: who they
 * are and, on the board that runs an event they signed up for, how to reach them on the
 * day - what its attendance sheet shows for its own members. Keyed by the same pair.
 *
 * events.connect_roster_revision goes up every time anyone's place at an event changes,
 * so a board that is sent two versions of who is going keeps the newer.
 *
 * Each step is guarded on its own: the columns if missing, and each unique key only if it
 * does not already include the host.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    foreach(array('event_plugin_rsvps', 'event_plugin_attendance') as $table)
    {
        if(!$db->field_exists("source_host", $table))
        {
            $db->write_query("ALTER TABLE `" . TABLE_PREFIX . $table . "`
                ADD `source_host` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '' AFTER `user_id`");
        }

        $columns = array();
        $query = $db->write_query("SHOW INDEX FROM `" . TABLE_PREFIX . $table . "` WHERE Key_name = 'event_user_role'");
        while($row = $db->fetch_array($query))
        {
            $columns[] = $row['Column_name'];
        }

        if(!in_array('source_host', $columns, true))
        {
            $db->write_query("ALTER TABLE `" . TABLE_PREFIX . $table . "`
                " . ($columns ? "DROP INDEX `event_user_role`," : "") . "
                ADD UNIQUE KEY `event_user_role` (`event_id`, `source_host`, `user_id`, `role`)");
        }
    }

    if(!$db->table_exists("event_plugin_connect_members"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_members` (
            `source_host` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `source_uid` int(11) NOT NULL,
            `unit_name` varchar(120) NOT NULL DEFAULT '',
            `via_peer_id` int(11) NOT NULL DEFAULT 0,
            `username` varchar(120) NOT NULL DEFAULT '',
            `preferred_name` varchar(255) NOT NULL DEFAULT '',
            `legion_id` varchar(255) NOT NULL DEFAULT '',
            `mobile` varchar(255) NOT NULL DEFAULT '',
            `emergency_contact` varchar(255) NOT NULL DEFAULT '',
            `wwcc` varchar(255) NOT NULL DEFAULT '',
            `updated_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`source_host`, `source_uid`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->field_exists("connect_roster_revision", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `connect_roster_revision` int(10) unsigned NOT NULL DEFAULT 0");
    }
};
