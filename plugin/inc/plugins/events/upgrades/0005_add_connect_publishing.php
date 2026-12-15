<?php
/**
 * Garrison Connect: what this board sends the boards it is connected to.
 *
 * connect_regions_out   which of this board's regions each connection is sent
 *                       automatically. A board with no regions files every event under
 *                       '', so a row for '' sends all of them.
 * connect_links         one row per event per connection, once either side has had a say
 *                       about it: an administrator turning it on or off for that
 *                       connection, or it having been sent. `mode` is stamped the first
 *                       time it is sent, so changing the connection's mode later never
 *                       changes an event members have already signed up to under the
 *                       old one. `state` is what the other board has: sent, withdrawn,
 *                       or declined - taken off their board by their administrator, which
 *                       stops it being sent again.
 * connect_outbox        what is waiting to go to each board. A row names something to
 *                       send rather than carrying it - "event 12", "this board's regions" -
 *                       and the message is written when it is delivered, so a row queued
 *                       twice is sent once, and always as things are by then. `version`
 *                       goes up every time it is queued again, so a delivery that started
 *                       before the change only clears the row if nothing has changed
 *                       since. Notices that cannot be rewritten later carry `payload`.
 * connect_received      messages that must not be acted on twice, by the id their sender
 *                       gave them.
 *
 * events.connect_revision goes up with every change to an event, so a board that gets
 * two versions of it out of order keeps the newer.
 *
 * The connection itself gains the mode its events are sent in, the region its incoming
 * events land in when there is no rule for theirs, and the regions the other board has.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    if(!$db->table_exists("event_plugin_connect_regions_out"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_regions_out` (
            `peer_id` int(11) NOT NULL,
            `region` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            PRIMARY KEY (`peer_id`, `region`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_regions_in"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_regions_in` (
            `peer_id` int(11) NOT NULL,
            `remote_region` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `shown` tinyint(1) NOT NULL DEFAULT 0,
            `local_region` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
            PRIMARY KEY (`peer_id`, `remote_region`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_links"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_links` (
            `event_id` int(11) NOT NULL,
            `peer_id` int(11) NOT NULL,
            `override` enum('auto','on','off') NOT NULL DEFAULT 'auto',
            `mode` enum('','oot','full') NOT NULL DEFAULT '',
            `state` enum('none','sent','withdrawn','declined') NOT NULL DEFAULT 'none',
            PRIMARY KEY (`event_id`, `peer_id`),
            KEY `peer_id` (`peer_id`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_outbox"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_outbox` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `peer_id` int(11) NOT NULL,
            `kind` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `item` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `payload` mediumtext,
            `version` int(10) unsigned NOT NULL DEFAULT 1,
            `attempts` int(10) unsigned NOT NULL DEFAULT 0,
            `next_attempt_at` int(10) unsigned NOT NULL DEFAULT 0,
            `failed` tinyint(1) NOT NULL DEFAULT 0,
            `last_error` varchar(255) NOT NULL DEFAULT '',
            `created_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `peer_item` (`peer_id`, `kind`, `item`),
            KEY `next_attempt_at` (`next_attempt_at`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_received"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_received` (
            `peer_id` int(11) NOT NULL,
            `message_id` char(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `received_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`peer_id`, `message_id`),
            KEY `received_at` (`received_at`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->field_exists("connect_revision", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `connect_revision` int(10) unsigned NOT NULL DEFAULT 0");
    }

    $peer_columns = array(
        'mode'               => "enum('oot','full') NOT NULL DEFAULT 'oot'",
        'announce_uid'       => "int(11) NOT NULL DEFAULT 0",
        'regions_in_show'    => "tinyint(1) NOT NULL DEFAULT 0",
        'regions_in_default' => "varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''",
        'remote_regions'     => "text",
    );
    foreach($peer_columns as $column => $definition)
    {
        if(!$db->field_exists($column, "event_plugin_connect_peers"))
        {
            $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_connect_peers` ADD `{$column}` {$definition}");
        }
    }
};
