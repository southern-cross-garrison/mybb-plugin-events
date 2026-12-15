<?php
/**
 * Garrison Connect: publishing this board's events to the boards it is connected to.
 *
 * What a connection is sent is decided in one place, events_connect_is_target(): nothing,
 * until an administrator says otherwise - a region of this board's sent automatically,
 * or an event turned on (or off) for that connection by hand. An event another board
 * published here is never passed on, an event in a region another unit runs is theirs to
 * publish, and a draft is nobody's business yet.
 *
 * Nothing is sent from the request that changed it. A change queues a row in the outbox
 * naming what changed ("event 12"), and the Garrison Connect task delivers it, writing the
 * message as things are at that moment: a row queued five times is sent once, and a board
 * that was down gets the event as it is now, not as it was each time it changed. A board
 * that has stopped answering is tried again, less and less often, and after a fortnight
 * the row is set aside for an administrator to retry (events_connect_deliver()).
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";

/** Seconds before each retry of a delivery that failed, the last repeating. */
function events_connect_backoff()
{
    return array(60, 300, 900, 3600, 21600, 86400);
}

/** Days a delivery keeps being retried before it is set aside. */
define('EVENTS_CONNECT_OUTBOX_DAYS', 14);

/**
 * Whether a connected board says it can do something.
 *
 * @param array $peer
 * @param string $capability
 * @return bool
 */
function events_connect_peer_can(array $peer, $capability)
{
    return in_array($capability, explode(',', (string)$peer['peer_capabilities']), true);
}

/**
 * The regions of this board a connection is sent automatically.
 *
 * @param int $peer_id
 * @return array
 */
function events_connect_regions_out($peer_id)
{
    global $db;

    $regions = array();
    $query = $db->simple_select("event_plugin_connect_regions_out", "region", "peer_id = " . (int)$peer_id);
    while($row = $db->fetch_array($query))
    {
        $regions[] = $row['region'];
    }

    return $regions;
}

/**
 * An event's standing with one connection. A row is only written once there is something
 * to say, so no row reads as the default.
 *
 * @param int $event_id
 * @param int $peer_id
 * @return array 'override' (auto, on, off), 'mode' ('' until it is sent), 'state' (none,
 *               sent, withdrawn, declined)
 */
function events_connect_link($event_id, $peer_id)
{
    global $db;

    $link = $db->fetch_array($db->simple_select("event_plugin_connect_links", "*",
        "event_id = " . (int)$event_id . " AND peer_id = " . (int)$peer_id));

    return $link ? $link : array('event_id' => (int)$event_id, 'peer_id' => (int)$peer_id, 'override' => 'auto', 'mode' => '', 'state' => 'none');
}

/**
 * Change an event's standing with a connection.
 *
 * @param int $event_id
 * @param int $peer_id
 * @param array $values Some of override, mode, state
 */
function events_connect_save_link($event_id, $peer_id, array $values)
{
    global $db;

    $link = array_merge(events_connect_link($event_id, $peer_id), $values);

    $db->replace_query("event_plugin_connect_links", array(
        'event_id' => (int)$event_id,
        'peer_id'  => (int)$peer_id,
        'override' => $db->escape_string($link['override']),
        'mode'     => $db->escape_string($link['mode']),
        'state'    => $db->escape_string($link['state']),
    ));
}

/**
 * Whether an event is this board's to publish at all.
 *
 * @param array $event
 * @return bool
 */
function events_connect_publishable(array $event)
{
    return empty($event['connect_mirror_id'])
        && $event['status'] !== 'pending'
        // A region another unit runs: its events are theirs, cross-posted here by hand.
        && trim((string)(isset($event['external_signup_url']) ? $event['external_signup_url'] : '')) === '';
}

/**
 * Whether a connection should have an event.
 *
 * @param array $event
 * @param array $peer
 * @param array|null $link events_connect_link(), if the caller has it
 * @return bool
 */
function events_connect_is_target(array $event, array $peer, $link = null)
{
    if(!events_connect_publishable($event) || $peer['status'] !== 'active' || !events_connect_peer_can($peer, 'events'))
    {
        return false;
    }

    if($link === null)
    {
        $link = events_connect_link($event['id'], $peer['id']);
    }

    // Taken off their board by their administrator. It stays off until they put it back.
    if($link['state'] === 'declined' || $link['override'] === 'off')
    {
        return false;
    }

    return $link['override'] === 'on' || in_array((string)$event['region'], events_connect_regions_out($peer['id']), true);
}

/**
 * The mode an event goes to a connection in: the one it was first sent in, or the
 * connection's own for an event not sent yet.
 *
 * @param array $peer
 * @param array $link
 * @return string oot or full
 */
function events_connect_event_mode(array $peer, array $link)
{
    if($link['mode'] !== '')
    {
        return $link['mode'];
    }

    return $peer['mode'] === 'full' && events_connect_peer_can($peer, 'signups') ? 'full' : 'oot';
}

// ---------------------------------------------------------------------------
// The outbox
// ---------------------------------------------------------------------------

/**
 * Queue something to go to a connected board.
 *
 * Queued again before it has gone, the row is reset to go at the next delivery and its
 * version goes up, so a delivery already writing it does not clear it afterwards.
 *
 * @param int $peer_id
 * @param string $kind What it is: event, config, or the action of a message with a payload
 * @param string $item Which one: an event id, or a message's own id
 * @param array|null $payload The message, for one that cannot be written at delivery
 */
function events_connect_queue($peer_id, $kind, $item, $payload = null)
{
    global $db;

    $payload_sql = $payload === null ? "NULL" : "'" . $db->escape_string(json_encode($payload)) . "'";

    $db->write_query("INSERT INTO " . TABLE_PREFIX . "event_plugin_connect_outbox
            (peer_id, kind, item, payload, version, attempts, next_attempt_at, failed, last_error, created_at)
        VALUES (" . (int)$peer_id . ", '" . $db->escape_string($kind) . "', '" . $db->escape_string((string)$item) . "',
            {$payload_sql}, 1, 0, " . TIME_NOW . ", 0, '', " . TIME_NOW . ")
        ON DUPLICATE KEY UPDATE version = version + 1, attempts = 0, next_attempt_at = " . TIME_NOW . ",
            failed = 0, last_error = '', created_at = " . TIME_NOW . ", payload = VALUES(payload)");
}

/**
 * An event has changed: let every connection that has it, or should, know.
 *
 * Called by everything that changes one of this board's events - saving it, its status,
 * deleting it, its region being renamed - and by a connection's settings changing which
 * events it is sent. The change itself is not queued, only which event, so the other board
 * is sent the event as it is when the message goes.
 *
 * @param int $event_id
 */
function events_connect_event_changed($event_id)
{
    global $db;

    $event_id = (int)$event_id;

    // Every message about it carries the new revision, so a board that receives two out of
    // order keeps the newer.
    $db->write_query("UPDATE " . TABLE_PREFIX . "event_plugin_events
        SET connect_revision = connect_revision + 1 WHERE id = " . $event_id . " AND connect_mirror_id = 0");

    $event = events_get_event($event_id);

    foreach(events_connect_active_peers() as $peer)
    {
        if(!events_connect_peer_can($peer, 'events'))
        {
            continue;
        }

        $link = events_connect_link($event_id, $peer['id']);

        // An event that is going, or one they have that may have to go.
        if(($event && events_connect_is_target($event, $peer, $link)) || $link['state'] === 'sent')
        {
            events_connect_queue($peer['id'], 'event', $event_id);
        }
    }
}

/**
 * A connection's settings have changed which events it is sent: queue every event of this
 * board's that it should have and does not, or has and should not.
 *
 * @param array $peer
 */
function events_connect_requeue_events(array $peer)
{
    global $db;

    if($peer['status'] !== 'active')
    {
        return;
    }

    // Only events still to come, or still running: a connection made today is not sent the
    // garrison's history.
    $now = $db->escape_string(events_date('Y-m-d H:i:s', TIME_NOW - 86400));
    $query = $db->simple_select("event_plugin_events", "*",
        "connect_mirror_id = 0 AND (end_date >= '{$now}' OR id IN (SELECT event_id FROM " . TABLE_PREFIX . "event_plugin_connect_links
            WHERE peer_id = " . (int)$peer['id'] . " AND state = 'sent'))");

    while($event = $db->fetch_array($query))
    {
        $link = events_connect_link($event['id'], $peer['id']);
        // One they should have is sent again, which costs nothing if it has not changed;
        // one they have and should not is withdrawn.
        if(events_connect_is_target($event, $peer, $link) || $link['state'] === 'sent')
        {
            events_connect_queue($peer['id'], 'event', (int)$event['id']);
        }
    }
}

/**
 * Queue this board's list of regions to a connection, carrying any renames since the last
 * one went - the other board keys its rules for where our events land by our region names,
 * and needs telling when one changes, or the rule stops matching.
 *
 * @param int $peer_id
 * @param array $renamed old name => new name
 */
function events_connect_queue_config($peer_id, array $renamed = array())
{
    global $db;

    $existing = $db->fetch_array($db->simple_select("event_plugin_connect_outbox", "payload",
        "peer_id = " . (int)$peer_id . " AND kind = 'config' AND item = 'config'"));
    $pending = $existing && $existing['payload'] ? json_decode($existing['payload'], true) : array();
    $pending_renames = isset($pending['renamed']) && is_array($pending['renamed']) ? $pending['renamed'] : array();

    // A rename of a name that was itself just renamed is one rename, first to last.
    foreach($pending_renames as $from => $to)
    {
        if(isset($renamed[$to]))
        {
            $pending_renames[$from] = $renamed[$to];
            unset($renamed[$to]);
        }
    }

    events_connect_queue($peer_id, 'config', 'config', array('renamed' => $pending_renames + $renamed));
}

/**
 * Something about this board's regions changed: tell every connection.
 *
 * @param array $renamed old name => new name
 */
function events_connect_regions_changed(array $renamed = array())
{
    global $db;

    foreach(events_connect_active_peers() as $peer)
    {
        foreach($renamed as $from => $to)
        {
            // Sent automatically under the old name, sent automatically under the new.
            if($db->num_rows($db->simple_select("event_plugin_connect_regions_out", "peer_id",
                "peer_id = " . (int)$peer['id'] . " AND region = '" . $db->escape_string($from) . "'")))
            {
                $db->delete_query("event_plugin_connect_regions_out", "peer_id = " . (int)$peer['id'] . " AND region = '" . $db->escape_string($to) . "'");
                $db->update_query("event_plugin_connect_regions_out", array('region' => $db->escape_string($to)),
                    "peer_id = " . (int)$peer['id'] . " AND region = '" . $db->escape_string($from) . "'");
            }
        }

        events_connect_queue_config($peer['id'], $renamed);
    }
}

/**
 * Deliver what is waiting to go to connected boards.
 *
 * @param int $peer_id Only this connection's, or 0 for every connection's
 * @param int $limit Most messages to send in one go
 * @return array Lines for the task log
 */
function events_connect_deliver($peer_id = 0, $limit = 50)
{
    global $db;

    $log = array();

    // One delivery at a time, and another that finds one running leaves it to it rather
    // than waiting: two would send the same messages twice.
    if(!events_acquire_lock('connect_outbox', 0))
    {
        return $log;
    }

    $where = "failed = 0 AND next_attempt_at <= " . TIME_NOW;
    if($peer_id)
    {
        $where .= " AND peer_id = " . (int)$peer_id;
    }

    $unreachable = array();
    $tried = array();

    // Until nothing is left: sending a message can queue another - an event that goes with
    // full signups queues its roster - and it would otherwise wait for the next run.
    while(count($tried) < $limit)
    {
        $rows = array();
        // A board's regions before its events: an event filed under a region they have
        // just renamed must find the other board's rule already renamed, or it lands
        // nowhere there and comes down. An event queued before the rename keeps its older
        // id, so the order it was queued in is not enough.
        $query = $db->simple_select("event_plugin_connect_outbox", "*",
            $where . ($tried ? " AND id NOT IN (" . implode(',', $tried) . ")" : ""),
            array('order_by' => "kind = 'config' DESC, id", 'limit' => (int)$limit - count($tried)));
        while($row = $db->fetch_array($query))
        {
            $rows[] = $row;
            $tried[] = (int)$row['id'];
        }

        if(!$rows)
        {
            break;
        }

        events_connect_deliver_rows($rows, $unreachable, $log);
    }

    events_release_lock('connect_outbox');

    return $log;
}

/**
 * Send one batch of outbox rows.
 *
 * @param array $rows
 * @param array $unreachable Boards that did not answer in this run, id => error
 * @param array $log Lines for the task log
 */
function events_connect_deliver_rows(array $rows, array &$unreachable, array &$log)
{
    global $db;

    foreach($rows as $row)
    {
        $peer = events_connect_peer($row['peer_id']);
        if(!$peer || $peer['status'] !== 'active')
        {
            $db->delete_query("event_plugin_connect_outbox", "id = " . (int)$row['id']);
            continue;
        }

        // A board that did not answer is not tried again for everything else queued for it
        // in this run.
        if(isset($unreachable[$peer['id']]))
        {
            events_connect_retry_later($row, $unreachable[$peer['id']]);
            continue;
        }

        $message = events_connect_build_message($peer, $row);
        if($message === null)
        {
            $db->delete_query("event_plugin_connect_outbox", "id = " . (int)$row['id'] . " AND version = " . (int)$row['version']);
            continue;
        }

        $response = events_connect_send($peer, $message['action'], $message['data']);

        if($response['ok'])
        {
            if(isset($message['after']))
            {
                call_user_func($message['after'], $response['data']);
            }
            $db->delete_query("event_plugin_connect_outbox", "id = " . (int)$row['id'] . " AND version = " . (int)$row['version']);
            events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW, 'last_error' => ''));
            continue;
        }

        if($response['severed'])
        {
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_handshake.php";
            events_connect_severed_by_them($peer);
            $log[] = $peer['unit_name'] . " has ended the connection.";
            $unreachable[$peer['id']] = $response['error'];
            continue;
        }

        $error = $message['action'] . ": " . $response['error'];
        events_connect_update_peer($peer['id'], array('last_error' => my_substr($error, 0, 255)));
        events_connect_retry_later($row, $error);
        $log[] = "Could not send to " . $peer['unit_name'] . ": " . $error;

        // A board that answered and refused one message may well take the next; one that
        // did not answer at all will not.
        if($response['status'] === 0)
        {
            $unreachable[$peer['id']] = $response['error'];
        }
    }
}

/**
 * Put a delivery off until its next try, or set it aside once it has been trying too long.
 *
 * @param array $row
 * @param string $error
 */
function events_connect_retry_later(array $row, $error)
{
    global $db;

    $backoff = events_connect_backoff();
    $attempts = (int)$row['attempts'] + 1;
    $wait = $backoff[min($attempts, count($backoff)) - 1];

    $db->update_query("event_plugin_connect_outbox", array(
        'attempts'        => $attempts,
        'next_attempt_at' => TIME_NOW + $wait,
        'failed'          => TIME_NOW - (int)$row['created_at'] > EVENTS_CONNECT_OUTBOX_DAYS * 86400 ? 1 : 0,
        'last_error'      => $db->escape_string(my_substr((string)$error, 0, 255)),
    ), "id = " . (int)$row['id'] . " AND version = " . (int)$row['version']);
}

/**
 * Bring everything waiting for a connection forward to now, including what is waiting out
 * a retry: the outbox notice counts those as waiting, and Send now has to send them.
 *
 * @param int $peer_id
 */
function events_connect_send_now($peer_id)
{
    global $db;

    $db->update_query("event_plugin_connect_outbox", array('next_attempt_at' => TIME_NOW),
        "peer_id = " . (int)$peer_id . " AND failed = 0");
}

/**
 * Send everything set aside for a connection again.
 *
 * @param int $peer_id
 */
function events_connect_retry_failed($peer_id)
{
    global $db;

    $db->update_query("event_plugin_connect_outbox",
        array('failed' => 0, 'attempts' => 0, 'next_attempt_at' => TIME_NOW, 'created_at' => TIME_NOW),
        "peer_id = " . (int)$peer_id);
}

/**
 * What an outbox row sends, written now.
 *
 * @param array $peer
 * @param array $row
 * @return array|null 'action', 'data', and 'after' (called with the answer's data once it
 *                    has been accepted); null when there is nothing to send any more
 */
function events_connect_build_message(array $peer, array $row)
{
    switch($row['kind'])
    {
        case 'event':
            return events_connect_event_message($peer, (int)$row['item']);

        case 'roster':
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
            return events_connect_roster_message($peer, (int)$row['item']);

        case 'credits':
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
            return events_connect_credits_message($peer, (int)$row['item']);

        case 'config':
            $payload = $row['payload'] ? json_decode($row['payload'], true) : array();
            // Who this board is goes too, so a new name or logo reaches them as soon as
            // it is saved rather than at the next day's check-in.
            return array('action' => 'config', 'data' => array(
                'regions' => events_regions(),
                'renamed' => isset($payload['renamed']) && is_array($payload['renamed']) ? $payload['renamed'] : array(),
            ) + events_connect_self_info());
    }

    $data = $row['payload'] ? json_decode($row['payload'], true) : null;

    return is_array($data) ? array('action' => $row['kind'], 'data' => $data) : null;
}

/**
 * The message that brings a connection up to date with one event: the event, if they
 * should have it, or word that they should not if they do.
 *
 * @param array $peer
 * @param int $event_id
 * @return array|null
 */
function events_connect_event_message(array $peer, $event_id)
{
    $event = events_get_event($event_id);
    $link = events_connect_link($event_id, $peer['id']);

    if($event && events_connect_is_target($event, $peer, $link))
    {
        $mode = events_connect_event_mode($peer, $link);

        return array(
            'action' => 'event.upsert',
            'data'   => array('event' => events_connect_event_snapshot($event, $mode)),
            'after'  => function($answer) use ($event_id, $peer, $mode)
            {
                global $db;

                $declined = !empty($answer['declined']);
                events_connect_save_link($event_id, $peer['id'], array(
                    'mode'  => $mode,
                    'state' => $declined ? 'declined' : 'sent',
                ));

                // Who is going goes with it: a roster is otherwise only sent when somebody's
                // place changes, and a copy made fresh there - or made again - would show
                // nobody signed up until then.
                if($mode === 'full' && !$declined)
                {
                    // A new revision, so it applies over whatever that board last had - and
                    // over nothing at all, for signups made before the event first went.
                    $db->write_query("UPDATE " . TABLE_PREFIX . "event_plugin_events
                        SET connect_roster_revision = connect_roster_revision + 1 WHERE id = " . (int)$event_id);
                    events_connect_queue($peer['id'], 'roster', (int)$event_id);
                }
            },
        );
    }

    if($link['state'] === 'sent')
    {
        return array(
            'action' => 'event.withdraw',
            'data'   => array('event_id' => (int)$event_id),
            'after'  => function($answer) use ($event, $event_id, $peer, $link)
            {
                global $db;

                if($event)
                {
                    events_connect_save_link($event_id, $peer['id'], array('state' => 'withdrawn'));

                    // Their members can no longer see it to withdraw, and would otherwise
                    // keep places here - and their contact details on its sheet - for an
                    // event they have no way back to.
                    if($link['mode'] === 'full')
                    {
                        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
                        events_connect_withdraw_peer_signups($peer, array((int)$event_id));
                    }
                }
                else
                {
                    $db->delete_query("event_plugin_connect_links", "event_id = " . (int)$event_id . " AND peer_id = " . (int)$peer['id']);
                }
            },
        );
    }

    return null;
}

/**
 * An event as another board is sent it.
 *
 * Its dates go as this board stores them - wall clocks - with the zone they are in, which
 * is what the other board shows them in (events_event_timezone_name()).
 *
 * @param array $event
 * @param string $mode oot or full
 * @return array
 */
function events_connect_event_snapshot(array $event, $mode)
{
    global $mybb;

    $days = array();
    foreach(events_get_event_days($event['id']) as $day)
    {
        $days[] = array(
            'id'         => (int)$day['id'],
            'date'       => $day['date'],
            // A board without arrival times ignores the key, and one sending none reads as
            // arriving at the start.
            'arrival_time' => isset($day['arrival_time']) ? (string)$day['arrival_time'] : '',
            'start_time' => (string)$day['start_time'],
            'end_time'   => (string)$day['end_time'],
        );
    }

    $cutoff = !empty($event['signup_cutoff']) && $event['signup_cutoff'] !== '0000-00-00 00:00:00' ? $event['signup_cutoff'] : '';

    return array(
        'id'            => (int)$event['id'],
        'revision'      => (int)$event['connect_revision'],
        'mode'          => $mode,
        'title'         => $event['title'],
        'type'          => events_event_type($event),
        'description'   => (string)$event['description'],
        'status'        => $event['status'],
        'region'        => (string)$event['region'],
        'address'       => isset($event['address']) ? (string)$event['address'] : '',
        'start_date'    => $event['start_date'],
        'arrival_time'  => isset($event['arrival_time']) ? (string)$event['arrival_time'] : '',
        'end_date'      => $event['end_date'],
        'signup_cutoff' => $cutoff,
        'timezone'      => events_event_timezone_name($event),
        'days'          => $days,
        'max_troopers'  => (int)$event['max_troopers'],
        'max_wranglers' => (int)$event['max_wranglers'],
        'max_attendees' => isset($event['max_attendees']) ? (int)$event['max_attendees'] : 0,
        'requires_wwcc' => events_event_requires_wwcc($event),
        'props_allowed' => !events_event_bans_props($event),
        'url'           => $mybb->settings['bburl'] . '/event.php?id=' . (int)$event['id'],
    );
}

// ---------------------------------------------------------------------------
// What the other board says about our events
// ---------------------------------------------------------------------------

/**
 * Their administrator took one of our events off their board.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_mirror_removed(array $peer, array $data)
{
    $event_id = isset($data['event_id']) ? (int)$data['event_id'] : 0;
    $event = events_get_event($event_id);
    if(!$event)
    {
        return array('data' => array());
    }

    events_connect_save_link($event_id, $peer['id'], array('state' => 'declined'));

    // Their members' signups go with it (events_connect_signups.php).
    if(function_exists('events_connect_withdraw_peer_signups'))
    {
        events_connect_withdraw_peer_signups($peer, array($event_id));
    }

    $by = isset($data['by']) ? events_connect_clean_text($data['by'], 120) : '';

    events_connect_notify_admins(
        "Garrison Connect: " . $peer['unit_name'] . " removed " . $event['title'],
        events_escape_bbcode($peer['unit_name']) . " took [b]" . events_escape_bbcode($event['title']) . "[/b] off their board"
        . ($by !== '' ? " (" . events_escape_bbcode($by) . ")" : '') . ".\n\n"
        . "[url=" . $GLOBALS['mybb']->settings['bburl'] . "/event.php?id=" . $event_id . "]View the event[/url]"
    );

    return array('data' => array());
}

/**
 * Their administrator put one of our events back on their board.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_mirror_restored(array $peer, array $data)
{
    $event_id = isset($data['event_id']) ? (int)$data['event_id'] : 0;
    if(events_get_event($event_id))
    {
        events_connect_save_link($event_id, $peer['id'], array('state' => 'none'));
        events_connect_event_changed($event_id);
    }

    return array('data' => array());
}

/**
 * Clean up this board's side of publishing to a connection that has ended.
 *
 * @param array $peer
 */
function events_connect_unpublish_peer(array $peer)
{
    global $db;

    foreach(array('connect_outbox', 'connect_links', 'connect_regions_out') as $table)
    {
        $db->delete_query("event_plugin_" . $table, "peer_id = " . (int)$peer['id']);
    }
}

/**
 * Events moved between this board's regions - a region renamed, deleted with its events
 * moved to another, or a board's first region taking every event it had.
 *
 * Both of Garrison Connect's maps are keyed by region name and have to follow: which of
 * this board's regions each connection is sent, and which region here each connection's
 * events land in. A rename keeps a region sent where it was; a deletion does not send the
 * region its events moved into - that would publish a region nobody chose to - so they go
 * or stay with that region's own setting. The connected boards are told of a rename, since
 * their maps of where our events land are keyed by our names too.
 *
 * @param array $moves old region => new region
 * @param array $regions_before The region list before the move
 * @param array $event_ids This board's own events that moved
 */
function events_connect_regions_moved(array $moves, array $regions_before, array $event_ids)
{
    global $db;

    $renamed = array();
    foreach($moves as $from => $to)
    {
        $from = (string)$from;
        $to = (string)$to;

        // A new name, or the board's first region taking over from "no region": the same
        // events under another name. Otherwise a deletion into a region already there.
        $rename = $from === '' || !in_array($to, $regions_before, true);

        if($rename)
        {
            $db->delete_query("event_plugin_connect_regions_out", "region = '" . $db->escape_string($to) . "'
                AND peer_id IN (SELECT peer_id FROM (SELECT peer_id FROM " . TABLE_PREFIX . "event_plugin_connect_regions_out
                    WHERE region = '" . $db->escape_string($from) . "') AS renamed)");
            $db->update_query("event_plugin_connect_regions_out", array('region' => $db->escape_string($to)),
                "region = '" . $db->escape_string($from) . "'");

            if($from !== '')
            {
                $renamed[$from] = $to;
            }
        }
        else
        {
            $db->delete_query("event_plugin_connect_regions_out", "region = '" . $db->escape_string($from) . "'");
        }

        // Their events land wherever ours moved to.
        $db->update_query("event_plugin_connect_regions_in", array('local_region' => $db->escape_string($to)),
            "local_region = '" . $db->escape_string($from) . "'");
        $db->update_query("event_plugin_connect_peers", array('regions_in_default' => $db->escape_string($to)),
            "regions_in_default = '" . $db->escape_string($from) . "'");
    }

    if($renamed)
    {
        events_connect_regions_changed($renamed);
    }

    foreach($event_ids as $event_id)
    {
        events_connect_event_changed($event_id);
    }
}

