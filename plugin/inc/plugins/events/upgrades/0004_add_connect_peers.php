<?php
/**
 * Garrison Connect: the boards this one is connected to, or asked or was asked to be.
 *
 * One row per request. A connection that ends stays as history, and asking again makes a
 * new row - so a board can have many rows, of which at most one is live (requested,
 * awaiting, approved or active; see events_connect_live_statuses()). That rule is held
 * under a named lock per address rather than by a key, because a key cannot say "unique
 * among the live ones".
 *
 * A board is identified by its address (host, port when it is not 443, and folder), in a
 * binary collation so it compares exactly, which is what a signature check against it
 * needs. utf8mb4 like every other column, though an address is ASCII by the time it is
 * stored (events_connect_normalise_url()): varchar(191) at four bytes a character is
 * what keeps every key here inside MyISAM's 1000 bytes.
 * Instants are unix times, like the feed tokens', because they are moments rather than
 * anybody's wall clock.
 *
 * The block list is by address too. Nonces are the signed messages already received from
 * each board, kept long enough that none can be replayed inside its time window.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    $charset = events_table_charset();

    if(!$db->table_exists("event_plugin_connect_peers"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_peers` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `address` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `base_url` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `unit_name` varchar(120) NOT NULL DEFAULT '',
            `direction` enum('outgoing','incoming') NOT NULL,
            `status` enum('requested','awaiting','approved','active','rejected','cancelled','expired','severed') NOT NULL,
            `request_id` char(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `request_nonce` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
            `secret` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
            `peer_protocol` smallint(5) unsigned NOT NULL DEFAULT 0,
            `peer_version` varchar(20) NOT NULL DEFAULT '',
            `peer_capabilities` varchar(255) NOT NULL DEFAULT '',
            `peer_fingerprint` varchar(100) NOT NULL DEFAULT '',
            `reject_note` text,
            `reject_permanent` tinyint(1) NOT NULL DEFAULT 0,
            `ended_by` enum('','us','them') NOT NULL DEFAULT '',
            `requested_by` int(11) NOT NULL DEFAULT 0,
            `decided_by` int(11) NOT NULL DEFAULT 0,
            `requested_at` int(10) unsigned NOT NULL DEFAULT 0,
            `decided_at` int(10) unsigned NOT NULL DEFAULT 0,
            `activated_at` int(10) unsigned NOT NULL DEFAULT 0,
            `ended_at` int(10) unsigned NOT NULL DEFAULT 0,
            `last_contact_at` int(10) unsigned NOT NULL DEFAULT 0,
            `last_error` varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY (`id`),
            UNIQUE KEY `request_id` (`request_id`),
            KEY `address` (`address`),
            KEY `status` (`status`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_blocks"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_blocks` (
            `address` varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `unit_name` varchar(120) NOT NULL DEFAULT '',
            `note` text,
            `blocked_by` int(11) NOT NULL DEFAULT 0,
            `blocked_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`address`)
        ) ENGINE=MyISAM {$charset};");
    }

    if(!$db->table_exists("event_plugin_connect_nonces"))
    {
        $db->write_query("CREATE TABLE `" . TABLE_PREFIX . "event_plugin_connect_nonces` (
            `peer_id` int(11) NOT NULL,
            `nonce` char(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            `seen_at` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`peer_id`, `nonce`),
            KEY `seen_at` (`seen_at`)
        ) ENGINE=MyISAM {$charset};");
    }
};
