<?php
/**
 * Arrival time: when members should turn up, which for a troop is usually some while
 * before the event starts - time to kit up. A time of day on the event's start date, and
 * on each day of a multi-day event, never later than the start it goes with. NULL is no
 * arrival time of its own, which reads as arriving at the start.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

return function($db)
{
    if(!$db->field_exists("arrival_time", "event_plugin_events"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_events`
            ADD `arrival_time` time DEFAULT NULL AFTER `start_date`");
    }

    if(!$db->field_exists("arrival_time", "event_plugin_event_days"))
    {
        $db->write_query("ALTER TABLE `" . TABLE_PREFIX . "event_plugin_event_days`
            ADD `arrival_time` time DEFAULT NULL AFTER `date`");
    }
};
