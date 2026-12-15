<?php
/**
 * MyBB Event Plugin - Garrison Connect scheduled task
 *
 * Runs every minute, and does nothing on most of them. It collects answers to this
 * board's connection requests and expires the ones nobody answered, and once a day checks
 * in with every connected board (events_connect_housekeeping(),
 * events_connect_ping_all()).
 *
 * MyBB's task runner requires a real file at inc/tasks/<file>.php; a task whose file is
 * missing is disabled automatically on its first run.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

function task_events_connect($task)
{
    global $mybb, $cache;

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_api.php";

    // task.php loads no session, so there is no user at all - not even a guest - and
    // MyBB's post and PM handlers expect one.
    events_connect_boot_context();

    $log = events_connect_housekeeping();
    $log = array_merge($log, events_connect_deliver());

    $state = $cache->read('events_connect');
    if(!is_array($state))
    {
        $state = array();
    }

    if(empty($state['last_ping']) || TIME_NOW - (int)$state['last_ping'] >= 86400)
    {
        $state['last_ping'] = TIME_NOW;
        $cache->update('events_connect', $state);
        $log = array_merge($log, events_connect_ping_all());
    }

    foreach($log as $line)
    {
        add_task_log($task, $line);
    }
}
