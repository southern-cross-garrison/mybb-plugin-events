<?php
/**
 * Garrison Connect: events other boards publish on this one.
 *
 * Each arrives as a snapshot of the event as its own board has it, and is kept as one
 * (event_plugin_connect_mirrors) whether or not it is shown here. Where it is shown is this
 * board's call: the connection's region map says which of this board's regions each of
 * theirs lands in, or that it is not shown at all (events_connect_local_region()). An
 * event that lands somewhere is an ordinary event row here - listed, announced in its
 * region's forum, on the calendar - written through events_save_event() like any other,
 * so a day taken off it cancels the signups on that day the way it would for one of
 * ours. It just cannot be edited here: the board that runs it is the only one that can
 * change it. Taking it off this board is allowed, and tells them.
 *
 * Its dates stay in the zone it was made in (events.timezone), so a Brisbane event says
 * 8am on a board in Sydney, labelled as Brisbane time.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_form.php";

/**
 * The signed messages publishing adds to the endpoint.
 *
 * @return array action => array(handler, statuses)
 */
function events_connect_publish_signed_actions()
{
    $active = array('active');

    $actions = array(
        'config'          => array('events_connect_api_config', $active),
        'event.upsert'    => array('events_connect_api_event_upsert', $active),
        'event.withdraw'  => array('events_connect_api_event_withdraw', $active),
        'mirror.removed'  => array('events_connect_api_mirror_removed', $active),
        'mirror.restored' => array('events_connect_api_mirror_restored', $active),
    );

    if(function_exists('events_connect_signup_signed_actions'))
    {
        $actions += events_connect_signup_signed_actions();
    }

    return $actions;
}

// ---------------------------------------------------------------------------
// Where their events land
// ---------------------------------------------------------------------------

/**
 * Which of this board's regions an event filed under one of theirs is shown in.
 *
 * A rule for their region if there is one, otherwise the connection's default - which
 * covers a region they add later. A rule that names a region this board no longer has
 * shows nothing rather than filing the event under a region that is not on the list.
 *
 * @param array $peer
 * @param string $remote_region
 * @return string|false The region, '' on a board with no regions, false for not shown
 */
function events_connect_local_region(array $peer, $remote_region)
{
    global $db;

    $rule = $db->fetch_array($db->simple_select("event_plugin_connect_regions_in", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_region = '" . $db->escape_string((string)$remote_region) . "'"));

    if($rule)
    {
        $shown = (int)$rule['shown'] === 1;
        $region = (string)$rule['local_region'];
    }
    else
    {
        $shown = (int)$peer['regions_in_show'] === 1;
        $region = (string)$peer['regions_in_default'];
    }

    if(!$shown)
    {
        return false;
    }

    if(!events_has_regions())
    {
        return '';
    }

    return in_array($region, events_regions(), true) ? $region : false;
}

/**
 * The rules a connection has for their regions.
 *
 * @param int $peer_id
 * @return array remote region => array('shown' => bool, 'local_region' => string)
 */
function events_connect_region_rules($peer_id)
{
    global $db;

    $rules = array();
    $query = $db->simple_select("event_plugin_connect_regions_in", "*", "peer_id = " . (int)$peer_id);
    while($row = $db->fetch_array($query))
    {
        $rules[$row['remote_region']] = array('shown' => (int)$row['shown'] === 1, 'local_region' => $row['local_region']);
    }

    return $rules;
}

/**
 * The regions a connected board says it has.
 *
 * @param array $peer
 * @return array
 */
function events_connect_remote_regions(array $peer)
{
    $regions = !empty($peer['remote_regions']) ? json_decode($peer['remote_regions'], true) : array();

    return is_array($regions) ? $regions : array();
}

// ---------------------------------------------------------------------------
// Receiving
// ---------------------------------------------------------------------------

/**
 * The other board's regions, any renamed since it last said, and its name and logo.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_config(array $peer, array $data)
{
    global $db;

    $regions = array();
    foreach(isset($data['regions']) && is_array($data['regions']) ? $data['regions'] : array() as $region)
    {
        $region = events_connect_clean_text($region, 64);
        if($region !== '')
        {
            $regions[] = $region;
        }
    }

    events_connect_update_peer($peer['id'], array('remote_regions' => json_encode(array_values(array_unique($regions)))));

    foreach(isset($data['renamed']) && is_array($data['renamed']) ? $data['renamed'] : array() as $from => $to)
    {
        $from = events_connect_clean_text($from, 64);
        $to = events_connect_clean_text($to, 64);
        if($from === '' || $to === '' || $from === $to)
        {
            continue;
        }

        $where = "peer_id = " . (int)$peer['id'] . " AND remote_region = '" . $db->escape_string($from) . "'";
        if($db->num_rows($db->simple_select("event_plugin_connect_regions_in", "peer_id", $where)))
        {
            $db->delete_query("event_plugin_connect_regions_in", "peer_id = " . (int)$peer['id'] . " AND remote_region = '" . $db->escape_string($to) . "'");
            $db->update_query("event_plugin_connect_regions_in", array('remote_region' => $db->escape_string($to)), $where);
        }

        $db->update_query("event_plugin_connect_mirrors", array('remote_region' => $db->escape_string($to)),
            "peer_id = " . (int)$peer['id'] . " AND remote_region = '" . $db->escape_string($from) . "'");
    }

    events_connect_record_peer_info($peer, $data);
    events_connect_refile_mirrors(events_connect_peer($peer['id']));

    return array('data' => array());
}

/**
 * One of their events, new or changed.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_event_upsert(array $peer, array $data)
{
    global $db;

    $snapshot = events_connect_clean_snapshot(isset($data['event']) ? $data['event'] : null);
    if(!$snapshot)
    {
        return array('status' => 422, 'error' => 'invalid');
    }

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_event_id = " . (int)$snapshot['id']));

    // Taken off this board by an administrator here, and it stays off: they are told so,
    // and stop sending it.
    if($mirror && $mirror['state'] === 'removed')
    {
        return array('data' => array('declined' => true));
    }

    // Two versions of it arriving out of order: the older is ignored.
    if($mirror && $mirror['state'] === 'active' && (int)$snapshot['revision'] <= (int)$mirror['revision'])
    {
        return array('data' => array('shown' => (int)$mirror['local_event_id'] > 0));
    }

    $row = array(
        'mode'          => $db->escape_string($snapshot['mode']),
        'revision'      => (int)$snapshot['revision'],
        'remote_region' => $db->escape_string($snapshot['region']),
        'remote_url'    => $db->escape_string($snapshot['url']),
        'snapshot'      => $db->escape_string(json_encode($snapshot)),
        'state'         => 'active',
        'updated_at'    => TIME_NOW,
    );

    if($mirror)
    {
        $db->update_query("event_plugin_connect_mirrors", $row, "id = " . (int)$mirror['id']);
        $mirror_id = (int)$mirror['id'];
    }
    else
    {
        $row['peer_id'] = (int)$peer['id'];
        $row['remote_event_id'] = (int)$snapshot['id'];
        $mirror_id = (int)$db->insert_query("event_plugin_connect_mirrors", $row);
    }

    $mirror = events_connect_apply_mirror($peer, events_connect_load_mirror($mirror_id));

    return array('data' => array('shown' => (int)$mirror['local_event_id'] > 0));
}

/**
 * One of their events is no longer for this board: deleted there, taken back to a
 * draft, or no longer sent here.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_event_withdraw(array $peer, array $data)
{
    global $db;

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_event_id = " . (isset($data['event_id']) ? (int)$data['event_id'] : 0)));

    if($mirror && $mirror['state'] === 'active')
    {
        events_connect_take_down_mirror($mirror, 'withdrawn');
    }

    return array('data' => array());
}

/**
 * A mirror's row, read fresh.
 *
 * @param int $mirror_id
 * @return array|null
 */
function events_connect_load_mirror($mirror_id)
{
    global $db;

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*", "id = " . (int)$mirror_id));

    return $mirror ? $mirror : null;
}

/**
 * Check an event another board sent, field by field, and keep only what is usable.
 *
 * @param mixed $event
 * @return array|null null when something it cannot do without is missing or wrong
 */
function events_connect_clean_snapshot($event)
{
    if(!is_array($event))
    {
        return null;
    }

    $datetime = function($value)
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) ? $value : '';
    };

    // A time of day, or '' - which for an arrival is none, sent by a board without them.
    // Whether it is later than its start is events_save_event()'s to settle.
    $time = function($day, $key)
    {
        return isset($day[$key]) && is_string($day[$key]) && events_parse_day_time($day[$key]) !== false
            ? events_parse_day_time($day[$key]) : '';
    };

    $clean = array(
        'id'            => isset($event['id']) ? (int)$event['id'] : 0,
        'revision'      => isset($event['revision']) ? (int)$event['revision'] : 0,
        'mode'          => isset($event['mode']) && $event['mode'] === 'full' ? 'full' : 'oot',
        'title'         => isset($event['title']) ? events_connect_clean_text($event['title'], EVENTS_TITLE_MAX_LENGTH) : '',
        'type'          => isset($event['type']) && $event['type'] === 'social' ? 'social' : 'troop',
        'description'   => isset($event['description']) && is_string($event['description']) ? my_substr($event['description'], 0, 60000) : '',
        'status'        => isset($event['status']) && in_array($event['status'], array('live', 'archived'), true) ? $event['status'] : '',
        'region'        => isset($event['region']) ? events_connect_clean_text($event['region'], 64) : '',
        'address'       => isset($event['address']) ? events_connect_clean_text($event['address'], 255) : '',
        'start_date'    => isset($event['start_date']) ? $datetime($event['start_date']) : '',
        'arrival_time'  => $time($event, 'arrival_time'),
        'end_date'      => isset($event['end_date']) ? $datetime($event['end_date']) : '',
        'signup_cutoff' => isset($event['signup_cutoff']) ? $datetime($event['signup_cutoff']) : '',
        'timezone'      => isset($event['timezone']) && is_string($event['timezone']) ? events_valid_timezone_name($event['timezone']) : EVENTS_DEFAULT_TIMEZONE,
        'max_troopers'  => isset($event['max_troopers']) ? max(0, min(9999, (int)$event['max_troopers'])) : 0,
        'max_wranglers' => isset($event['max_wranglers']) ? max(0, min(9999, (int)$event['max_wranglers'])) : 0,
        'max_attendees' => isset($event['max_attendees']) ? max(0, min(9999, (int)$event['max_attendees'])) : 0,
        'requires_wwcc' => !empty($event['requires_wwcc']),
        // A board without the field sends no key, and saying nothing allows them.
        'props_allowed' => !isset($event['props_allowed']) || !empty($event['props_allowed']),
        'url'           => isset($event['url']) && is_string($event['url']) && events_valid_signup_url($event['url']) ? $event['url'] : '',
        'days'          => array(),
    );

    if($clean['id'] <= 0 || $clean['title'] === '' || $clean['status'] === '' || $clean['start_date'] === ''
        || $clean['end_date'] === '' || $clean['url'] === '')
    {
        return null;
    }

    foreach(isset($event['days']) && is_array($event['days']) ? $event['days'] : array() as $day)
    {
        if(!is_array($day) || empty($day['id']) || !isset($day['date']) || !is_string($day['date'])
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day['date']))
        {
            return null;
        }

        $clean['days'][] = array(
            'id'         => (int)$day['id'],
            'date'       => $day['date'],
            'arrival_time' => $time($day, 'arrival_time'),
            'start_time' => isset($day['start_time']) && events_parse_day_time($day['start_time']) !== false ? events_parse_day_time($day['start_time']) : '',
            'end_time'   => isset($day['end_time']) && events_parse_day_time($day['end_time']) !== false ? events_parse_day_time($day['end_time']) : '',
        );
    }

    return $clean;
}

/**
 * Put another board's event on this one as its snapshot and the region map say: shown in
 * the region it lands in, moved if that changed, or taken down if it lands nowhere.
 *
 * @param array $peer
 * @param array $mirror
 * @return array The mirror's row afterwards
 */
function events_connect_apply_mirror(array $peer, array $mirror)
{
    global $db;

    $snapshot = json_decode((string)$mirror['snapshot'], true);
    if(!is_array($snapshot) || $mirror['state'] !== 'active')
    {
        return $mirror;
    }

    // The row's region rather than the snapshot's: a rename on their board renames the
    // row (events_connect_api_config()), and the snapshot keeps the name it was sent with
    // until the event is next sent.
    $region = events_connect_local_region($peer, $mirror['remote_region']);
    if($region === false)
    {
        $existing = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;

        // One that has happened stays, wherever it would land now: its thread, signups and
        // attendance are this board's history, and deleting it would take members' credit
        // for the troop with it.
        if($existing && events_has_ended($existing))
        {
            return $mirror;
        }

        if($existing)
        {
            // Their list still has this board's members on it, and nobody here can see
            // the event to withdraw any more.
            if(events_connect_is_full_mirror($existing))
            {
                require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
                events_connect_queue_local_withdrawals($existing, 'removed');
            }
            events_delete_event((int)$existing['id']);
        }

        if((int)$mirror['local_event_id'] > 0)
        {
            $db->update_query("event_plugin_connect_mirrors", array('local_event_id' => 0, 'roster_revision' => 0), "id = " . (int)$mirror['id']);
        }

        return events_connect_load_mirror($mirror['id']);
    }

    // The days as the event form would post them, so events_save_event() keeps the ones
    // still there, adds new ones and cancels the signups on any that went.
    $days = array();
    foreach($snapshot['days'] as $day)
    {
        $days[] = array(
            'date'         => $day['date'],
            // A snapshot stored before arrival times were sent has no key.
            'arrival_time' => isset($day['arrival_time']) ? $day['arrival_time'] : '',
            'start_time'   => $day['start_time'],
            'end_time'     => $day['end_time'],
        );
    }

    $input = array(
        'title'               => $snapshot['title'],
        'event_type'          => $snapshot['type'],
        'description'         => $snapshot['description'],
        'status'              => $snapshot['status'],
        'region'              => $region,
        'address'             => $snapshot['address'],
        'start_date'          => $snapshot['start_date'],
        'arrival_time'        => isset($snapshot['arrival_time']) ? $snapshot['arrival_time'] : '',
        'end_date'            => $snapshot['end_date'],
        'signup_cutoff'       => $snapshot['signup_cutoff'],
        'requires_wwcc'       => $snapshot['requires_wwcc'] ? 1 : 0,
        // A snapshot stored before props were sent has no key.
        'props_allowed'       => (!isset($snapshot['props_allowed']) || $snapshot['props_allowed']) ? 1 : 0,
        'gec_user_id'         => 0,
        'poc_user_id'         => 0,
        // Out of territory, signing up here is this board's own list, with no limit -
        // the places that count are on their board. With full signups the places are
        // theirs, and shown here as they are there.
        'max_troopers'        => $snapshot['mode'] === 'full' ? $snapshot['max_troopers'] : 0,
        'max_wranglers'       => $snapshot['mode'] === 'full' ? $snapshot['max_wranglers'] : 0,
        'max_attendees'       => $snapshot['mode'] === 'full' ? $snapshot['max_attendees'] : 0,
        'days'                => $days,
        'exclusions'          => '',
        'connect'             => array(
            'mirror_id'  => (int)$mirror['id'],
            'timezone'   => $snapshot['timezone'],
            'signup_url' => $snapshot['mode'] === 'oot' ? $snapshot['url'] : '',
            'full'       => $snapshot['mode'] === 'full',
        ),
    );

    $local_id = (int)$mirror['local_event_id'];
    if($local_id && !events_get_event($local_id))
    {
        $local_id = 0;
    }

    // The days are read and written in the event's own zone, which is what its wall
    // clocks are in.
    $event_id = events_in_event_timezone(array('timezone' => $snapshot['timezone']), function() use ($local_id, $input)
    {
        return events_save_event($local_id, $input, 0, $thread_error);
    });

    // A copy made afresh has nobody signed up to it yet, so the next roster has to apply
    // whatever its revision.
    $values = array('local_event_id' => (int)$event_id);
    if((int)$event_id !== (int)$mirror['local_event_id'])
    {
        $values['roster_revision'] = 0;
    }
    $db->update_query("event_plugin_connect_mirrors", $values, "id = " . (int)$mirror['id']);

    // Which of their days each of ours is, for a signup sent to them.
    $remote_days = array();
    foreach($snapshot['days'] as $day)
    {
        $remote_days[$day['date']] = (int)$day['id'];
    }
    foreach(events_get_event_days($event_id) as $day)
    {
        $db->update_query("event_plugin_event_days",
            array('connect_remote_day_id' => isset($remote_days[$day['date']]) ? $remote_days[$day['date']] : 0),
            "id = " . (int)$day['id']);
    }

    return events_connect_load_mirror($mirror['id']);
}

/**
 * Take another board's event down from this one: gone if it is still to come, kept as
 * archived if it has happened, since what happened at it is history here too.
 *
 * @param array $mirror
 * @param string $state What the mirror is now: withdrawn, removed or severed
 */
function events_connect_take_down_mirror(array $mirror, $state)
{
    global $db;

    $event = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;
    $keep = $event && $state !== 'removed' && events_has_ended($event);

    if($event && $keep)
    {
        $db->update_query("event_plugin_events", array('status' => 'archived'), "id = " . (int)$event['id']);
        events_sync_event_thread($event['id']);
    }
    elseif($event)
    {
        events_delete_event($event['id']);
    }

    $db->update_query("event_plugin_connect_mirrors", array(
        'state'          => $db->escape_string($state),
        'local_event_id' => $keep ? (int)$event['id'] : 0,
    ), "id = " . (int)$mirror['id']);
}

/**
 * File every event from a connection again, after its region map, or their regions,
 * changed.
 *
 * @param array $peer
 */
function events_connect_refile_mirrors(array $peer)
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_mirrors", "id", "peer_id = " . (int)$peer['id'] . " AND state = 'active'");
    $ids = array();
    while($row = $db->fetch_array($query))
    {
        $ids[] = (int)$row['id'];
    }

    foreach($ids as $id)
    {
        $mirror = events_connect_load_mirror($id);
        $snapshot = json_decode((string)$mirror['snapshot'], true);
        if(!is_array($snapshot))
        {
            continue;
        }

        $region = events_connect_local_region($peer, $mirror['remote_region']);
        $event = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;

        // Only those that land somewhere else: resaving the rest would change nothing.
        if(($region === false) !== !$event || ($event && $region !== false && $event['region'] !== $region))
        {
            events_connect_apply_mirror($peer, $mirror);
        }
    }
}

// ---------------------------------------------------------------------------
// This board's administrators
// ---------------------------------------------------------------------------

/**
 * Take another board's event off this board, and tell them.
 *
 * @param array $mirror
 */
function events_connect_remove_mirror(array $mirror)
{
    global $db, $mybb;

    $snapshot = json_decode((string)$mirror['snapshot'], true);
    $title = is_array($snapshot) ? $snapshot['title'] : '';

    events_connect_take_down_mirror($mirror, 'removed');

    $db->update_query("event_plugin_connect_mirrors", array(
        'removed_by' => (int)$mybb->user['uid'],
        'removed_at' => TIME_NOW,
    ), "id = " . (int)$mirror['id']);

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_publish.php";
    events_connect_queue($mirror['peer_id'], 'mirror.removed', 'event:' . (int)$mirror['remote_event_id'], array(
        'event_id' => (int)$mirror['remote_event_id'],
        'by'       => (string)$mybb->user['username'],
    ));

    $peer = events_connect_peer($mirror['peer_id']);
    events_connect_log('mirror_remove', $peer ? $peer : array('id' => 0, 'unit_name' => '', 'address' => ''), array($title));
}

/**
 * Put back an event this board's administrators took off it. It comes back the next time
 * they send it, which asking them for it makes straight away.
 *
 * @param array $mirror
 */
function events_connect_restore_mirror(array $mirror)
{
    global $db;

    $db->update_query("event_plugin_connect_mirrors", array('state' => 'withdrawn', 'removed_by' => 0, 'removed_at' => 0),
        "id = " . (int)$mirror['id']);

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_publish.php";
    $db->delete_query("event_plugin_connect_outbox", "peer_id = " . (int)$mirror['peer_id']
        . " AND kind = 'mirror.removed' AND item = 'event:" . (int)$mirror['remote_event_id'] . "'");
    events_connect_queue($mirror['peer_id'], 'mirror.restored', 'event:' . (int)$mirror['remote_event_id'], array(
        'event_id' => (int)$mirror['remote_event_id'],
    ));
}

/**
 * Take down everything a connection that has ended published here.
 *
 * @param array $peer
 */
function events_connect_unmirror_peer(array $peer)
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_mirrors", "*", "peer_id = " . (int)$peer['id'] . " AND state IN ('active', 'removed', 'withdrawn')");
    $mirrors = array();
    while($mirror = $db->fetch_array($query))
    {
        $mirrors[] = $mirror;
    }

    foreach($mirrors as $mirror)
    {
        if($mirror['state'] === 'active')
        {
            events_connect_take_down_mirror($mirror, 'severed');
        }
        else
        {
            $db->update_query("event_plugin_connect_mirrors", array('state' => 'severed'), "id = " . (int)$mirror['id']);
        }
    }

    $db->delete_query("event_plugin_connect_regions_in", "peer_id = " . (int)$peer['id']);
}

/**
 * Everything both halves of publishing do when a connection ends. Hooked in by
 * events_connect_after_sever().
 *
 * @param array $peer
 */
function events_connect_publish_after_sever(array $peer)
{
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_publish.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";

    // Their members come off this board's events still to come, and this board stops
    // holding how to reach them. Before the links go, though nothing here reads them.
    events_connect_withdraw_peer_signups($peer);
    events_connect_scrub_members($peer);

    events_connect_unpublish_peer($peer);
    events_connect_unmirror_peer($peer);
}
