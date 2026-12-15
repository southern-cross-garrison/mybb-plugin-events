<?php
/**
 * MyBB Event Plugin - Scheduled task registration
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

/**
 * The plugin's scheduled tasks, by file name.
 *
 * @return array file => the tasks row, less nextrun
 */
function events_tasks()
{
    return array(
        'events_reminders' => array(
            'title'       => 'Event Reminder PMs',
            'description' => 'Sends reminder PMs for finished events that are missing a troop report',
            'minute'      => '0',
            'hour'        => '0',
        ),
        // Every minute, because it is what delivers what one board sends another; a run
        // with nothing to do costs a query or two.
        'events_connect' => array(
            'title'       => 'Garrison Connect',
            'description' => 'Sends queued updates to connected boards and collects answers to connection requests',
            'minute'      => '*',
            'hour'        => '*',
        ),
    );
}

/**
 * Register the plugin's scheduled tasks. A task already registered is left alone, so an
 * administrator's changes to its schedule survive reactivation.
 */
function events_register_task()
{
    global $db, $cache;

    require_once MYBB_ROOT . "inc/functions_task.php";

    $added = false;
    foreach(events_tasks() as $file => $spec)
    {
        if($db->num_rows($db->simple_select("tasks", "tid", "file = '" . $db->escape_string($file) . "'")) > 0)
        {
            continue;
        }

        $task = array(
            'title'       => $db->escape_string($spec['title']),
            'description' => $db->escape_string($spec['description']),
            'file'        => $db->escape_string($file),
            'minute'      => $spec['minute'],
            'hour'        => $spec['hour'],
            'day'         => '*',
            'month'       => '*',
            'weekday'     => '*',
            'enabled'     => 1,
            'logging'     => 1,
        );
        $task['nextrun'] = fetch_next_run($task);

        $db->insert_query("tasks", $task);
        $added = true;
    }

    if($added)
    {
        $cache->update_tasks();
    }
}

/**
 * Remove the plugin's scheduled tasks.
 */
function events_unregister_task()
{
    global $db, $cache;

    foreach(array_keys(events_tasks()) as $file)
    {
        $db->delete_query("tasks", "file = '" . $db->escape_string($file) . "'");
    }
    $cache->update_tasks();
}
