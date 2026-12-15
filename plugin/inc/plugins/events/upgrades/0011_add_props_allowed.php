<?php
/**
 * Whether troopers may bring blasters and other hand-held props (lightsabers and the
 * like) to an event. Plenty of venues - schools, hospitals, shopping centres - turn them
 * away. Events written before the column existed said nothing about it, so they default
 * to allowed, which is what saying nothing meant.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    if(!$db->field_exists("props_allowed", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `props_allowed` tinyint(1) NOT NULL DEFAULT 1 AFTER `requires_wwcc`");
    }
};
