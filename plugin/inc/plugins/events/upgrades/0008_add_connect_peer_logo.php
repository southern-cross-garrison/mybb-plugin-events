<?php
/**
 * Garrison Connect: a connected board's logo.
 *
 * connect_peers.logo        this board's copy of the other garrison's logo, a path from the
 *                           board root in events_unit_logo_dir(), '' for none. A copy rather
 *                           than their address, so showing one of their events here never
 *                           has a member's browser fetch anything from their server.
 * connect_peers.logo_hash   the SHA-256 they gave for it, so it is fetched again only when
 *                           it changes.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    if(!$db->field_exists("logo", "event_plugin_connect_peers"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_connect_peers`
            ADD `logo` varchar(255) NOT NULL DEFAULT ''");
    }

    if(!$db->field_exists("logo_hash", "event_plugin_connect_peers"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_connect_peers`
            ADD `logo_hash` varchar(64) NOT NULL DEFAULT ''");
    }
};
