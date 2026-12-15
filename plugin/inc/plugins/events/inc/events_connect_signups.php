<?php
/**
 * Garrison Connect: members of one board signing up to another board's events.
 *
 * Once an event goes to a connection with full signups, a member of that board signs up
 * from their own board - the same form, their own profile, no account on the board that
 * runs the event. The signup is sent there and decided there (events_connect_api_signup()):
 * the event's cutoff and its limits are the board that runs it's to enforce, under the
 * same lock as its own members' signups, so a member of another board joins the same
 * queue and is waitlisted the same way.
 *
 * On the board that runs it the member is a pair - their board's address and their uid
 * there (events_member_key()) - with what their board told it about them kept in
 * event_plugin_connect_members: who they are, and how to reach them on the day, which is
 * what the attendance sheet shows for its own members. They are shown under their
 * garrison's name: "Southern Cross Garrison: kevin_kevin".
 *
 * Who is going is then sent back to every board the event went to with full signups (the
 * roster), whenever it changes - so each shows the whole list, the other garrisons'
 * members by garrison and its own by name. A roster is who and where they are in the
 * queue; contact details never go any further than the board that runs the event.
 *
 * What would be a PM to a member of this board - a place opening up, a day cancelled,
 * being removed by a coordinator - goes to their own board instead, which PMs them there
 * (events_connect_api_notice()).
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_publish.php";

/** Seconds a member waits on the board that runs the event before being told it is down. */
define('EVENTS_CONNECT_SIGNUP_TIMEOUT', 15);

/**
 * The signed messages signups add to the endpoint.
 *
 * @return array action => array(handler, statuses)
 */
function events_connect_signup_signed_actions()
{
    $active = array('active');

    return array(
        'signup' => array('events_connect_api_signup', $active),
        'roster' => array('events_connect_api_roster', $active),
        'notice' => array('events_connect_api_notice', $active),
        'credits' => array('events_connect_api_credits', $active),
    );
}

// ---------------------------------------------------------------------------
// On the board that runs the event
// ---------------------------------------------------------------------------

/**
 * The connections an event goes to with full signups.
 *
 * @param int $event_id
 * @return array of connection rows
 */
function events_connect_full_peers($event_id)
{
    global $db;

    $peers = array();
    $query = $db->query("
        SELECT p.* FROM " . TABLE_PREFIX . "event_plugin_connect_links l
        INNER JOIN " . TABLE_PREFIX . "event_plugin_connect_peers p ON p.id = l.peer_id
        WHERE l.event_id = " . (int)$event_id . " AND l.state = 'sent' AND l.mode = 'full' AND p.status = 'active'
    ");
    while($peer = $db->fetch_array($query))
    {
        $peers[] = $peer;
    }

    return $peers;
}

/**
 * Somebody's place at an event changed: queue who is going now to every board it went to
 * with full signups. Called at the end of every rebalance, which every signup write ends
 * with.
 *
 * @param array $event
 */
function events_connect_roster_changed(array $event)
{
    global $db;

    $peers = events_connect_full_peers($event['id']);
    if(!$peers)
    {
        return;
    }

    $db->write_query("UPDATE " . TABLE_PREFIX . "event_plugin_events
        SET connect_roster_revision = connect_roster_revision + 1 WHERE id = " . (int)$event['id']);

    foreach($peers as $peer)
    {
        events_connect_queue($peer['id'], 'roster', (int)$event['id']);
    }
}

/**
 * The roster message for a connection, written now.
 *
 * @param array $peer
 * @param int $event_id
 * @return array|null
 */
function events_connect_roster_message(array $peer, $event_id)
{
    $event = events_get_event($event_id);
    $link = events_connect_link($event_id, $peer['id']);
    if(!$event || $link['state'] !== 'sent' || $link['mode'] !== 'full')
    {
        return null;
    }

    return array('action' => 'roster', 'data' => events_connect_roster_data($event));
}

/**
 * Who is going to an event, for the boards it went to with full signups.
 *
 * Each entry names its member by board and uid - this board's own members under this
 * board's address, since '' would mean the receiving board - with how they are shown and
 * where they are in each queue. The claims keep the time they were made, so the queue is
 * in the same order wherever it is shown. No contact details.
 *
 * @param array $event
 * @return array
 */
function events_connect_roster_data(array $event)
{
    global $db;

    $event_id = (int)$event['id'];
    $self = events_connect_self_address();
    $unit = events_connect_unit_name();
    $revision = (int)$db->fetch_field($db->simple_select("event_plugin_events", "connect_roster_revision", "id = " . $event_id), 'connect_roster_revision');

    $rows = array();
    $query = $db->query("
        SELECT r.id, r.user_id, r.source_host, r.role, r.rsvp_date, r.status, u.username,
               cm.username AS cm_username, cm.unit_name AS cm_unit_name, cm.preferred_name AS cm_preferred_name, cm.legion_id AS cm_legion_id
        FROM " . TABLE_PREFIX . "event_plugin_rsvps r
        LEFT JOIN " . TABLE_PREFIX . "users u ON r.source_host = '' AND u.uid = r.user_id
        LEFT JOIN " . TABLE_PREFIX . "event_plugin_connect_members cm ON r.source_host != '' AND cm.source_host = r.source_host AND cm.source_uid = r.user_id
        WHERE r.event_id = " . $event_id . " AND (u.uid IS NOT NULL OR cm.source_uid IS NOT NULL)
        ORDER BY r.id ASC
    ");
    while($row = $db->fetch_array($query))
    {
        $rows[(int)$row['id']] = $row;
    }

    $days = array();
    $costumes = array();
    if($rows)
    {
        $ids = implode(',', array_keys($rows));
        $query = $db->simple_select("event_plugin_rsvp_days", "rsvp_id, event_day_id, status, claimed_at", "rsvp_id IN (" . $ids . ")",
            array('order_by' => 'claimed_at ASC, id', 'order_dir' => 'ASC'));
        while($day = $db->fetch_array($query))
        {
            $days[(int)$day['rsvp_id']][] = array(
                'day_id'     => (int)$day['event_day_id'],
                'status'     => $day['status'],
                'claimed_at' => $day['claimed_at'],
            );
        }

        $query = $db->simple_select("event_plugin_rsvp_costumes", "rsvp_id, costume", "rsvp_id IN (" . $ids . ")");
        while($costume = $db->fetch_array($query))
        {
            $costumes[(int)$costume['rsvp_id']][] = $costume['costume'];
        }
    }

    $entries = array();
    foreach($rows as $rsvp_id => $row)
    {
        $local = $row['source_host'] === '';

        $entries[] = array(
            'host'           => $local ? $self : $row['source_host'],
            'unit_name'      => $local ? $unit : (string)$row['cm_unit_name'],
            'uid'            => (int)$row['user_id'],
            'username'       => $local ? (string)$row['username'] : (string)$row['cm_username'],
            'preferred_name' => $local ? events_get_user_field($row['user_id'], 'preferred_name') : (string)$row['cm_preferred_name'],
            'legion_id'      => $local ? events_get_user_field($row['user_id'], 'legion_id') : (string)$row['cm_legion_id'],
            'role'           => $row['role'],
            'status'         => $row['status'],
            'rsvp_date'      => $row['rsvp_date'],
            'costumes'       => isset($costumes[$rsvp_id]) ? $costumes[$rsvp_id] : array(),
            'days'           => isset($days[$rsvp_id]) ? $days[$rsvp_id] : array(),
        );
    }

    return array('event_id' => $event_id, 'revision' => $revision, 'entries' => $entries);
}

/**
 * A member of a connected board signs up to one of this board's events, changes their
 * signup, or withdraws (an empty role_days).
 *
 * Decided here exactly as for a member of this board: the event's cutoff, then what it
 * asks of everybody who signs up, then the same write under the same lock, so the member
 * joins the same queue. The answer carries the roster as it now is.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_signup(array $peer, array $data)
{
    global $db;

    $event_id = isset($data['event_id']) ? (int)$data['event_id'] : 0;
    $event = events_get_event($event_id);
    $link = events_connect_link($event_id, $peer['id']);
    if(!$event || $link['state'] !== 'sent' || $link['mode'] !== 'full')
    {
        return array('status' => 404, 'error' => 'not_shared');
    }

    $member = isset($data['member']) && is_array($data['member']) ? $data['member'] : array();
    $uid = isset($member['uid']) ? (int)$member['uid'] : 0;
    if($uid <= 0)
    {
        return array('status' => 422, 'error' => 'invalid');
    }

    $fields = array();
    foreach(array('username' => 120, 'preferred_name' => 255, 'legion_id' => 255, 'mobile' => 255, 'emergency_contact' => 255, 'wwcc' => 255) as $field => $length)
    {
        $fields[$field] = isset($member[$field]) ? events_connect_clean_text($member[$field], $length) : '';
    }

    $days = array();
    foreach(events_get_event_days($event_id) as $day)
    {
        $days[] = (int)$day['id'];
    }

    // Only the roles the event takes, and only days it has: on an event with days every
    // role needs at least one, as the form asks.
    $role_days = array();
    foreach(isset($data['role_days']) && is_array($data['role_days']) ? $data['role_days'] : array() as $role => $role_day_ids)
    {
        if(!in_array($role, events_event_roles($event), true) || !is_array($role_day_ids))
        {
            return array('status' => 422, 'error' => 'invalid');
        }

        $role_day_ids = array_values(array_unique(array_map('intval', $role_day_ids)));
        if(array_diff($role_day_ids, $days) || ($days && !$role_day_ids) || (!$days && $role_day_ids))
        {
            return array('status' => 422, 'error' => 'invalid');
        }
        $role_days[$role] = $role_day_ids;
    }

    $costumes = array();
    foreach(isset($data['costumes']) && is_array($data['costumes']) ? $data['costumes'] : array() as $costume)
    {
        $costume = events_connect_clean_text($costume, 255);
        if($costume !== '')
        {
            $costumes[] = $costume;
        }
    }

    // Withdrawing is held to the cutoff as well, as it is for this board's members: the
    // signup page itself closes then. A member deleted on their board, or an event their
    // board has taken down, is the exception - they are gone whatever the date. Not once
    // the event has happened, though: they trooped it, and their signup is what the
    // attendance is counted from.
    $deleted = !$role_days && isset($data['reason']) && in_array($data['reason'], array('deleted', 'removed'), true);
    if($deleted && events_has_ended($event))
    {
        return array('data' => array('roster' => events_connect_roster_data($event)));
    }
    $closed = $deleted ? null : events_event_signup_lock_reason($event);
    if($closed !== null)
    {
        return array('status' => 409, 'error' => 'closed', 'data' => array('reason' => $closed));
    }

    if($role_days)
    {
        if($fields['username'] === '')
        {
            return array('status' => 422, 'error' => 'invalid');
        }

        $missing = array();
        foreach(events_required_prerequisites($event, array_keys($role_days)) as $field)
        {
            $value = $field === 'costume' ? implode('', $costumes) : $fields[$field];
            if(trim($value) === '')
            {
                $missing[] = $field;
            }
        }
        if($missing)
        {
            return array('status' => 422, 'error' => 'prerequisites', 'data' => array('missing' => $missing));
        }

        events_connect_save_member($peer, $uid, $fields);
    }

    $saved = events_save_signup($event_id, events_member_key($peer['address'], $uid), $role_days, isset($role_days['trooper']) ? $costumes : array());
    if($saved !== true)
    {
        return array('status' => 503, 'error' => 'busy');
    }

    return array('data' => array('roster' => events_connect_roster_data(events_get_event($event_id))));
}

/**
 * Keep what a connected board says about one of its members who has signed up here.
 *
 * @param array $peer
 * @param int $uid
 * @param array $fields
 */
function events_connect_save_member(array $peer, $uid, array $fields)
{
    global $db;

    $row = array(
        'source_host' => "'" . $db->escape_string($peer['address']) . "'",
        'source_uid'  => (int)$uid,
        'unit_name'   => "'" . $db->escape_string($peer['unit_name']) . "'",
        'via_peer_id' => (int)$peer['id'],
        'updated_at'  => TIME_NOW,
    );
    foreach($fields as $field => $value)
    {
        $row[$field] = "'" . $db->escape_string($value) . "'";
    }

    $updates = array();
    foreach($row as $column => $value)
    {
        if($column !== 'source_host' && $column !== 'source_uid')
        {
            $updates[] = "`{$column}` = VALUES(`{$column}`)";
        }
    }

    $db->write_query("INSERT INTO " . TABLE_PREFIX . "event_plugin_connect_members (`" . implode('`, `', array_keys($row)) . "`)
        VALUES (" . implode(', ', $row) . ")
        ON DUPLICATE KEY UPDATE " . implode(', ', $updates));
}

/**
 * Take a connection's members off events of this board's - the ones still to come: one
 * they have already trooped is history - and give their places to whoever is next.
 *
 * @param array $peer
 * @param array|null $event_ids Only these events, or every event
 */
function events_connect_withdraw_peer_signups(array $peer, $event_ids = null)
{
    global $db;

    $where = "source_host = '" . $db->escape_string($peer['address']) . "'";
    if($event_ids !== null)
    {
        if(!$event_ids)
        {
            return;
        }
        $where .= " AND event_id IN (" . implode(',', array_map('intval', $event_ids)) . ")";
    }

    $members = array();
    $query = $db->simple_select("event_plugin_rsvps", "DISTINCT event_id, user_id", $where);
    while($row = $db->fetch_array($query))
    {
        $members[(int)$row['event_id']][] = (int)$row['user_id'];
    }

    foreach($members as $event_id => $uids)
    {
        $event = events_get_event($event_id);
        if(!$event || events_has_ended($event))
        {
            continue;
        }

        $lock = events_signup_lock($event_id);
        $locked = events_acquire_lock($lock);
        foreach($uids as $uid)
        {
            events_write_signup($event_id, events_member_key($peer['address'], $uid), array(), array());
        }
        $moves = events_rebalance_waitlist($event_id);
        if($locked)
        {
            events_release_lock($lock);
        }

        events_send_waitlist_pms($event_id, $moves);
    }
}

/** Days after the last event they signed up to that another board's members' contact details are kept. */
define('EVENTS_CONNECT_CONTACT_DAYS', 30);

/**
 * Forget how to reach members of other boards once nothing they signed up to here needs
 * it: a month after the last of their events ended. Their name stays, since the event's
 * attendance names them.
 */
function events_connect_scrub_expired_members()
{
    global $db;

    $cutoff = $db->escape_string(events_date('Y-m-d H:i:s', TIME_NOW - EVENTS_CONNECT_CONTACT_DAYS * 86400));

    $db->write_query("
        UPDATE " . TABLE_PREFIX . "event_plugin_connect_members cm
        SET cm.mobile = '', cm.emergency_contact = '', cm.wwcc = ''
        WHERE (cm.mobile != '' OR cm.emergency_contact != '' OR cm.wwcc != '')
          AND NOT EXISTS (
              SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvps r
              INNER JOIN " . TABLE_PREFIX . "event_plugin_events e ON e.id = r.event_id
              WHERE r.source_host = cm.source_host AND r.user_id = cm.source_uid AND e.end_date >= '{$cutoff}'
          )
    ");
}

/**
 * Forget how to reach a connection's members, once the connection has ended: their
 * contact details were only ever here for the events they signed up to through it.
 *
 * @param array $peer
 */
function events_connect_scrub_members(array $peer)
{
    global $db;

    $db->update_query("event_plugin_connect_members", array('mobile' => '', 'emergency_contact' => '', 'wwcc' => ''),
        "source_host = '" . $db->escape_string($peer['address']) . "'");
}

// ---------------------------------------------------------------------------
// Notices: what would be a PM to a member of another board
// ---------------------------------------------------------------------------

/**
 * Queue something to tell a member of another board, for their board to PM them.
 *
 * @param string $host Their board's address
 * @param array $event This board's event it is about
 * @param int $uid Their uid on their board
 * @param string $kind promoted, demoted, day_removed or removed
 * @param array $data What the PM says, by kind
 */
function events_connect_queue_notice($host, array $event, $uid, $kind, array $data)
{
    global $db;

    $peer = $db->fetch_array($db->simple_select("event_plugin_connect_peers", "*",
        "address = '" . $db->escape_string($host) . "' AND status = 'active'", array('limit' => 1)));
    if(!$peer)
    {
        return;
    }

    $id = events_connect_random_hex();
    events_connect_queue($peer['id'], 'notice', $id, array(
        'id'       => $id,
        'kind'     => $kind,
        'event_id' => (int)$event['id'],
        'title'    => $event['title'],
        'uid'      => (int)$uid,
        'data'     => $data,
    ));
}

/**
 * A member of another board was given a place, or moved to the waitlist.
 *
 * @param array $event
 * @param array $member From events_group_waitlist_moves()
 * @param array $day_labels day id => label
 */
function events_connect_notice_moves(array $event, array $member, array $day_labels)
{
    foreach(array('promoted', 'demoted') as $kind)
    {
        if(empty($member[$kind]))
        {
            continue;
        }

        $places = array();
        foreach($member[$kind] as $role => $day_ids)
        {
            foreach($day_ids as $day_id)
            {
                $places[] = events_role_verb($role) . (isset($day_labels[$day_id]) ? " - " . $day_labels[$day_id] : "");
            }
        }

        events_connect_queue_notice($member['host'], $event, $member['uid'], $kind, array('places' => $places));
    }
}

/**
 * Tell one of this board's members something the board that runs an event they signed up
 * to has to say.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_notice(array $peer, array $data)
{
    global $db, $mybb;

    $id = isset($data['id']) && is_string($data['id']) && preg_match('/^[a-f0-9]{32}$/', $data['id']) ? $data['id'] : '';
    $kind = isset($data['kind']) ? (string)$data['kind'] : '';
    if($id === '' || !in_array($kind, array('promoted', 'demoted', 'day_removed', 'removed'), true))
    {
        return array('status' => 422, 'error' => 'invalid');
    }

    // Delivered at most once, though it may be sent again if the answer went missing.
    $db->write_query("INSERT IGNORE INTO " . TABLE_PREFIX . "event_plugin_connect_received (peer_id, message_id, received_at)
        VALUES (" . (int)$peer['id'] . ", '" . $db->escape_string($id) . "', " . TIME_NOW . ")");
    if($db->affected_rows() < 1)
    {
        return array('data' => array());
    }

    $user = get_user(isset($data['uid']) ? (int)$data['uid'] : 0);
    if(!$user)
    {
        return array('data' => array());
    }

    // Only to a member who signed up to that board's event. The PM goes out as the board
    // itself, past the member's PM settings, so without this any connected board could
    // write to every member here.
    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_event_id = " . (isset($data['event_id']) ? (int)$data['event_id'] : 0)));
    if(!$mirror || !$db->fetch_field($db->simple_select("event_plugin_connect_mirror_members", "COUNT(*) AS n",
        "mirror_id = " . (int)$mirror['id'] . " AND user_id = " . (int)$user['uid']), 'n'))
    {
        return array('data' => array());
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";

    $event = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;

    $plain_title = isset($data['title']) && is_string($data['title']) ? events_connect_clean_text($data['title'], 255) : '';
    $title = events_escape_bbcode($plain_title);
    $link = $event ? "[url=" . $mybb->settings['bburl'] . "/" . events_event_url($event, $user['uid']) . "]" . $title . "[/url]" : $title;
    $unit = events_escape_bbcode($peer['unit_name']);
    $notice = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();

    $list = function($key) use ($notice)
    {
        $items = '';
        foreach(isset($notice[$key]) && is_array($notice[$key]) ? $notice[$key] : array() as $item)
        {
            $items .= "[*]" . events_escape_bbcode(events_connect_clean_text($item, 255)) . "\n";
        }
        return $items !== '' ? "[list]\n" . $items . "[/list]\n" : '';
    };

    switch($kind)
    {
        case 'promoted':
            $subject = "You have a place: " . $plain_title;
            $message = "A place has opened up at [b]" . $title . "[/b], run by " . $unit . ", and you have been moved off the waitlist. You are now confirmed for:\n"
                . $list('places')
                . "If you can no longer make it, please update your signup so the next person on the waitlist gets the place: " . $link;
            break;

        case 'demoted':
            $subject = "Moved to the waitlist: " . $plain_title;
            $message = "The number of places at [b]" . $title . "[/b], run by " . $unit . ", has been reduced, and you have been moved to the waitlist for:\n"
                . $list('places') . $link;
            break;

        case 'day_removed':
            $subject = "Event changed: " . $plain_title;
            $message = "[b]" . $title . "[/b], run by " . $unit . ", no longer runs on the days you were signed up for:\n"
                . $list('days')
                . "Because of that, your signup for the event has been cancelled. If the new times work for you, please sign up again: " . $link;
            break;

        default:
            // A coordinator there removed them, with their own words: a PM on somebody's
            // behalf, so it asks what the member's PM settings would ask of that person
            // (events_pm_block_reason()). Their words go as plain text - it is sent as a
            // notice from this board, and their MyCode would let another board put links
            // and images in it under this board's name.
            if(events_pm_block_reason($user, 0) !== '')
            {
                return array('data' => array());
            }
            $subject = isset($notice['subject']) && trim((string)$notice['subject']) !== ''
                ? events_connect_clean_text($notice['subject'], 85) : "Removed from: " . $plain_title;
            $message = isset($notice['message']) && is_string($notice['message'])
                ? events_escape_bbcode(my_substr(trim($notice['message']), 0, 10000)) : '';
            if($message === '')
            {
                $message = "You have been removed from " . $link . ".";
            }
            $message .= "\n\n[i]" . (isset($notice['from']) ? events_escape_bbcode(events_connect_clean_text($notice['from'], 120)) . ", " : '') . $unit . "[/i]";
            break;
    }

    events_connect_pm_member($user, $subject, $message);

    return array('data' => array());
}

/**
 * PM one of this board's members a notice from the board itself.
 *
 * @param array $user
 * @param string $subject
 * @param string $message
 */
function events_connect_pm_member(array $user, $subject, $message)
{
    global $mybb;

    require_once MYBB_ROOT . "inc/datahandlers/pm.php";

    if(!isset($mybb->user['uid']))
    {
        $mybb->user['uid'] = 0;
    }

    if(my_strlen($subject) > 85)
    {
        $subject = my_substr($subject, 0, 82) . "...";
    }

    $pmhandler = new PMDataHandler();
    $pmhandler->admin_override = true;
    $pmhandler->set_data(array(
        'subject'   => $subject,
        'message'   => $message,
        'fromid'    => 0,
        'toid'      => array((int)$user['uid']),
        'ipaddress' => my_inet_pton('127.0.0.1'),
        'options'   => array('savecopy' => 0),
    ));

    if($pmhandler->validate_pm())
    {
        $pmhandler->insert_pm();
    }
}

// ---------------------------------------------------------------------------
// On the board a member signs up from
// ---------------------------------------------------------------------------

/**
 * Send a member's signup - or withdrawal, with no roles - for another board's event to the
 * board that runs it, and bring this board's list of who is going up to date from its
 * answer.
 *
 * Sent while the member waits, with no lock held: nothing is queued, because a signup that
 * landed later would take a place in the queue the member never saw.
 *
 * @param array $event This board's copy of the event
 * @param int $uid
 * @param array $role_days role => this board's day ids
 * @param array $costumes
 * @return true|string true once they have it; otherwise why not, unescaped
 */
function events_connect_submit_signup(array $event, $uid, array $role_days, array $costumes)
{
    global $db;

    $mirror = events_connect_mirror_row($event['connect_mirror_id']);
    $peer = $mirror ? events_connect_peer($mirror['peer_id']) : null;
    $unit = $peer ? $peer['unit_name'] : 'the garrison that runs this event';

    if(!$peer || $peer['status'] !== 'active' || $mirror['state'] !== 'active')
    {
        return "This board is no longer connected to " . $unit . ", so you cannot sign up here.";
    }

    $remote_days = array();
    $query = $db->simple_select("event_plugin_event_days", "id, connect_remote_day_id", "event_id = " . (int)$event['id']);
    while($day = $db->fetch_array($query))
    {
        $remote_days[(int)$day['id']] = (int)$day['connect_remote_day_id'];
    }

    $remote_role_days = array();
    foreach($role_days as $role => $day_ids)
    {
        $remote_role_days[$role] = array();
        foreach($day_ids as $day_id)
        {
            if(empty($remote_days[(int)$day_id]))
            {
                return "That day is no longer on " . $unit . "'s event. Reload the page and try again.";
            }
            $remote_role_days[$role][] = $remote_days[(int)$day_id];
        }
    }

    $user = get_user($uid);
    $member = array('uid' => (int)$uid, 'username' => $user ? $user['username'] : '');
    foreach(array('preferred_name', 'legion_id', 'mobile', 'emergency_contact', 'wwcc') as $field)
    {
        $member[$field] = events_get_user_field($uid, $field);
    }

    $response = events_connect_send($peer, 'signup', array(
        'event_id'  => (int)$mirror['remote_event_id'],
        'member'    => $member,
        'role_days' => (object)$remote_role_days,
        'costumes'  => array_values($costumes),
    ), EVENTS_CONNECT_SIGNUP_TIMEOUT);

    if($response['ok'])
    {
        if(isset($response['data']['roster']) && is_array($response['data']['roster']))
        {
            events_connect_apply_roster($peer, events_connect_load_mirror_row($mirror['id']), $response['data']['roster']);
        }
        return true;
    }

    if($response['severed'])
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_handshake.php";
        events_connect_severed_by_them($peer);
        return "This board is no longer connected to " . $unit . ", so you cannot sign up here.";
    }

    switch($response['code'])
    {
        case 'closed':
            $reason = isset($response['data']['reason']) ? (string)$response['data']['reason'] : '';
            return events_signup_lock_message($reason);

        case 'prerequisites':
            $labels = events_prerequisite_labels();
            $missing = array();
            foreach(isset($response['data']['missing']) && is_array($response['data']['missing']) ? $response['data']['missing'] : array() as $field)
            {
                $missing[] = isset($labels[$field]) ? $labels[$field] : (string)$field;
            }
            return $unit . " needs your " . implode(', ', $missing) . " for this event. Add " . (count($missing) === 1 ? "it" : "them") . " to your profile and try again.";

        case 'not_shared':
            return $unit . " is no longer taking signups for this event from this board.";

        case 'busy':
            return "The event is busy. Please try again in a moment.";
    }

    return "Couldn't reach " . $unit . ", so your signup was not changed. Please try again later.";
}

/**
 * A mirror's row, read fresh rather than from the per-request cache.
 *
 * @param int $mirror_id
 * @return array|null
 */
function events_connect_load_mirror_row($mirror_id)
{
    global $db;

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*", "id = " . (int)$mirror_id));

    return $mirror ? $mirror : null;
}

/**
 * Who is going to another board's event, sent by that board.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_roster(array $peer, array $data)
{
    global $db;

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_event_id = " . (isset($data['event_id']) ? (int)$data['event_id'] : 0)));

    // Only a copy with full signups takes its list from the other board. Every other copy's
    // signups are this board's own members', signed up here.
    if($mirror && $mirror['state'] === 'active' && $mirror['mode'] === 'full')
    {
        events_connect_apply_roster($peer, $mirror, $data);
    }

    return array('data' => array());
}

/**
 * Replace this board's list of who is going to another board's event with the one that
 * board sent - unless a newer one has already arrived.
 *
 * The board that runs the event decided every place, so they are copied as they are:
 * this board never rebalances them (events_rebalance_waitlist()). Members of this board are
 * named by their uid here; everybody else - the other board's own members, and any third
 * garrison's - by board and uid, with how they are shown.
 *
 * @param array $peer
 * @param array $mirror
 * @param array $roster
 */
function events_connect_apply_roster(array $peer, array $mirror, array $roster)
{
    global $db;

    $revision = isset($roster['revision']) ? (int)$roster['revision'] : 0;
    if($revision <= (int)$mirror['roster_revision'])
    {
        return;
    }

    $event = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;
    if(!$event)
    {
        $db->update_query("event_plugin_connect_mirrors", array('roster_revision' => $revision), "id = " . (int)$mirror['id']);
        return;
    }

    $event_id = (int)$event['id'];
    $self = events_connect_self_address();

    $days = array();
    $query = $db->simple_select("event_plugin_event_days", "id, connect_remote_day_id", "event_id = " . $event_id);
    while($day = $db->fetch_array($query))
    {
        if((int)$day['connect_remote_day_id'])
        {
            $days[(int)$day['connect_remote_day_id']] = (int)$day['id'];
        }
    }

    $lock = events_signup_lock($event_id);
    $locked = events_acquire_lock($lock);

    // Re-read under the lock: two rosters arriving at once must not both apply.
    $current = (int)$db->fetch_field($db->simple_select("event_plugin_connect_mirrors", "roster_revision", "id = " . (int)$mirror['id']), 'roster_revision');
    if($revision <= $current)
    {
        if($locked)
        {
            events_release_lock($lock);
        }
        return;
    }

    $old = array();
    $query = $db->simple_select("event_plugin_rsvps", "id", "event_id = " . $event_id);
    while($row = $db->fetch_array($query))
    {
        $old[] = (int)$row['id'];
    }
    if($old)
    {
        $in = implode(',', $old);
        $db->delete_query("event_plugin_rsvp_days", "rsvp_id IN (" . $in . ")");
        $db->delete_query("event_plugin_rsvp_costumes", "rsvp_id IN (" . $in . ")");
        $db->delete_query("event_plugin_rsvps", "id IN (" . $in . ")");
    }

    $datetime = function($value)
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) ? $value : events_date('Y-m-d H:i:s');
    };

    $incomplete = false;
    foreach(isset($roster['entries']) && is_array($roster['entries']) ? $roster['entries'] : array() as $entry)
    {
        if(!is_array($entry))
        {
            continue;
        }

        $host = isset($entry['host']) && is_string($entry['host']) ? events_connect_clean_text($entry['host'], 191) : '';
        $uid = isset($entry['uid']) ? (int)$entry['uid'] : 0;
        $role = isset($entry['role']) ? (string)$entry['role'] : '';
        if($host === '' || $uid <= 0 || !in_array($role, events_rsvp_roles(), true))
        {
            continue;
        }

        if($host === $self)
        {
            // One of this board's own members.
            if(!get_user($uid))
            {
                continue;
            }
            $host = '';

            // Who that board may send notices to (events_connect_api_notice()).
            $db->write_query("INSERT IGNORE INTO " . TABLE_PREFIX . "event_plugin_connect_mirror_members (mirror_id, user_id)
                VALUES (" . (int)$mirror['id'] . ", " . (int)$uid . ")");
        }
        else
        {
            events_connect_record_member($peer, $host, $uid, $entry);
        }

        $status = isset($entry['status']) && $entry['status'] === 'waitlisted' ? 'waitlisted' : 'attending';
        $rsvp_id = (int)$db->insert_query("event_plugin_rsvps", array(
            'event_id'    => $event_id,
            'user_id'     => $uid,
            'source_host' => $db->escape_string($host),
            'role'        => $db->escape_string($role),
            'rsvp_date'   => $db->escape_string($datetime(isset($entry['rsvp_date']) ? $entry['rsvp_date'] : '')),
            'status'      => $status,
        ));

        foreach(isset($entry['days']) && is_array($entry['days']) ? $entry['days'] : array() as $claim)
        {
            $day_id = isset($claim['day_id'], $days[(int)$claim['day_id']]) ? $days[(int)$claim['day_id']] : 0;
            if(!$day_id)
            {
                // A day whose update has not arrived yet. The rest still applies, but the
                // revision is left unrecorded, so the roster that follows the update
                // (events_connect_event_message()) is applied again in full.
                $incomplete = true;
                continue;
            }
            $db->insert_query("event_plugin_rsvp_days", array(
                'rsvp_id'      => $rsvp_id,
                'event_day_id' => $day_id,
                'status'       => isset($claim['status']) && $claim['status'] === 'waitlisted' ? 'waitlisted' : 'attending',
                'claimed_at'   => $db->escape_string($datetime(isset($claim['claimed_at']) ? $claim['claimed_at'] : '')),
            ));
        }

        if($role === 'trooper')
        {
            foreach(isset($entry['costumes']) && is_array($entry['costumes']) ? $entry['costumes'] : array() as $costume)
            {
                $costume = events_connect_clean_text($costume, 255);
                if($costume !== '')
                {
                    $db->insert_query("event_plugin_rsvp_costumes", array('rsvp_id' => $rsvp_id, 'costume' => $db->escape_string($costume)));
                }
            }
        }
    }

    // Last, so a roster cut short partway is applied again whole by the next one.
    if(!$incomplete)
    {
        $db->update_query("event_plugin_connect_mirrors", array('roster_revision' => $revision), "id = " . (int)$mirror['id']);
    }

    if($locked)
    {
        events_release_lock($lock);
    }
}

/**
 * Keep who a member of another board is, as a roster names them. Never their contact
 * details: a roster carries none, and what the board that runs an event holds is not
 * overwritten with blanks.
 *
 * A roster can name a third board's members, who signed up through that board, and the
 * board that sent it is not the one that speaks for them. Their row is written once and
 * rewritten only by the board that wrote it or by their own board. Otherwise any connected
 * board could rename another board's members, change their Legion ID, and with it whether
 * a troop report counts them, on this board's own events.
 *
 * @param array $peer The connection the roster came through
 * @param string $host
 * @param int $uid
 * @param array $entry
 */
function events_connect_record_member(array $peer, $host, $uid, array $entry)
{
    global $db;

    $own = $host === $peer['address'];

    $values = array(
        'unit_name'      => isset($entry['unit_name']) ? events_connect_clean_text($entry['unit_name'], 120) : '',
        'username'       => isset($entry['username']) ? events_connect_clean_text($entry['username'], 120) : '',
        'preferred_name' => isset($entry['preferred_name']) ? events_connect_clean_text($entry['preferred_name'], 255) : '',
        'legion_id'      => isset($entry['legion_id']) ? events_connect_clean_text($entry['legion_id'], 255) : '',
    );

    $columns = array('source_host' => "'" . $db->escape_string($host) . "'", 'source_uid' => (int)$uid,
        'via_peer_id' => (int)$peer['id'], 'updated_at' => TIME_NOW);
    foreach($values as $column => $value)
    {
        $columns[$column] = "'" . $db->escape_string($value) . "'";
    }

    // via_peer_id is compared by every assignment but its own, so it must not change before
    // they run: MySQL applies them left to right. Only their own board ever changes it.
    $updates = array();
    foreach(array_keys($columns) as $column)
    {
        if($column === 'source_host' || $column === 'source_uid' || $column === 'via_peer_id')
        {
            continue;
        }
        $updates[] = $own
            ? "`{$column}` = VALUES(`{$column}`)"
            : "`{$column}` = IF(`via_peer_id` = " . (int)$peer['id'] . ", VALUES(`{$column}`), `{$column}`)";
    }
    if($own)
    {
        $updates[] = "`via_peer_id` = VALUES(`via_peer_id`)";
    }

    $db->write_query("INSERT INTO " . TABLE_PREFIX . "event_plugin_connect_members (`" . implode('`, `', array_keys($columns)) . "`)
        VALUES (" . implode(', ', $columns) . ")
        ON DUPLICATE KEY UPDATE " . implode(', ', $updates));
}

/**
 * A member of this board signed up to another board's event has been deleted here: tell
 * that board to take them off.
 *
 * @param array $event This board's copy of the event
 * @param int $uid
 * @param string $reason deleted, or removed when the copy has been taken off this board
 */
function events_connect_queue_withdrawal(array $event, $uid, $reason = 'deleted')
{
    $mirror = events_connect_mirror_row($event['connect_mirror_id']);
    if(!$mirror)
    {
        return;
    }

    events_connect_queue($mirror['peer_id'], 'signup', 'withdraw:' . (int)$mirror['remote_event_id'] . ':' . (int)$uid, array(
        'event_id'  => (int)$mirror['remote_event_id'],
        'member'    => array('uid' => (int)$uid),
        'role_days' => (object)array(),
        'costumes'  => array(),
        'reason'    => $reason,
    ));
}

/**
 * This board's copy of another board's event is coming down while the event is still to
 * come: tell that board to take this board's members off it, since nobody here can see it
 * to withdraw.
 *
 * @param array $event This board's copy of the event
 * @param string $reason
 */
function events_connect_queue_local_withdrawals(array $event, $reason)
{
    global $db;

    $query = $db->simple_select("event_plugin_rsvps", "DISTINCT user_id", "event_id = " . (int)$event['id'] . " AND source_host = ''");
    while($row = $db->fetch_array($query))
    {
        events_connect_queue_withdrawal($event, (int)$row['user_id'], $reason);
    }
}

// ---------------------------------------------------------------------------
// Troop credit
// ---------------------------------------------------------------------------

/**
 * An event's attendance was counted again: send every board it went to with full signups
 * which of its members the report credits. Each board is sent its own members only.
 *
 * @param int $event_id
 */
function events_connect_credits_changed($event_id)
{
    $event = events_get_event($event_id);
    if(!$event || !empty($event['connect_mirror_id']))
    {
        return;
    }

    foreach(events_connect_full_peers($event_id) as $peer)
    {
        if(events_connect_peer_can($peer, 'credits'))
        {
            events_connect_queue($peer['id'], 'credits', (int)$event_id);
        }
    }
}

/**
 * The credits message for a connection, written now: everybody from that board the
 * report credits, as their board knows them. A list with nobody on it takes back credit a
 * corrected report no longer gives.
 *
 * @param array $peer
 * @param int $event_id
 * @return array|null
 */
function events_connect_credits_message(array $peer, $event_id)
{
    global $db;

    $event = events_get_event($event_id);
    $link = events_connect_link($event_id, $peer['id']);
    if(!$event || $link['state'] !== 'sent' || $link['mode'] !== 'full')
    {
        return null;
    }

    $credits = array();
    $query = $db->simple_select("event_plugin_attendance", "id, user_id, role",
        "event_id = " . (int)$event_id . " AND source_host = '" . $db->escape_string($peer['address']) . "'");
    while($row = $db->fetch_array($query))
    {
        $costumes = array();
        $costume_query = $db->simple_select("event_plugin_attendance_costumes", "costume", "attendance_id = " . (int)$row['id']);
        while($costume = $db->fetch_array($costume_query))
        {
            $costumes[] = $costume['costume'];
        }

        $credits[] = array('uid' => (int)$row['user_id'], 'role' => $row['role'], 'costumes' => $costumes);
    }

    return array('action' => 'credits', 'data' => array('event_id' => (int)$event_id, 'credits' => $credits));
}

/**
 * Which of this board's members the board that ran an event credits for it. Recorded
 * against this board's copy of the event, so it counts in this board's reports and on
 * their My Troops like any troop of its own.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_credits(array $peer, array $data)
{
    global $db;

    $mirror = $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND remote_event_id = " . (isset($data['event_id']) ? (int)$data['event_id'] : 0)));
    $event = $mirror && (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;
    if(!$event)
    {
        return array('data' => array());
    }

    $event_id = (int)$event['id'];

    // Under the same lock a recount here would take, which none ever does for an event
    // whose report is on another board - but the lock is the rule for writing attendance.
    $lock = events_troop_report_lock($event_id);
    $locked = events_acquire_lock($lock);

    $old = array();
    $query = $db->simple_select("event_plugin_attendance", "id", "event_id = " . $event_id . " AND source_host = ''");
    while($row = $db->fetch_array($query))
    {
        $old[] = (int)$row['id'];
    }
    if($old)
    {
        $db->delete_query("event_plugin_attendance_costumes", "attendance_id IN (" . implode(',', $old) . ")");
        $db->delete_query("event_plugin_attendance", "id IN (" . implode(',', $old) . ")");
    }

    $now = $db->escape_string(events_date('Y-m-d H:i:s'));
    foreach(isset($data['credits']) && is_array($data['credits']) ? $data['credits'] : array() as $credit)
    {
        $uid = isset($credit['uid']) ? (int)$credit['uid'] : 0;
        $role = isset($credit['role']) && in_array($credit['role'], array('trooper', 'wrangler'), true) ? $credit['role'] : '';
        if($uid <= 0 || $role === '' || !get_user($uid))
        {
            continue;
        }

        $attendance_id = (int)$db->insert_query("event_plugin_attendance", array(
            'event_id'    => $event_id,
            'user_id'     => $uid,
            'source_host' => '',
            'role'        => $role,
            'recorded_at' => $now,
        ));

        foreach(isset($credit['costumes']) && is_array($credit['costumes']) ? $credit['costumes'] : array() as $costume)
        {
            $costume = events_connect_clean_text($costume, 255);
            if($costume !== '')
            {
                $db->insert_query("event_plugin_attendance_costumes", array('attendance_id' => $attendance_id, 'costume' => $db->escape_string($costume)));
            }
        }
    }

    if($locked)
    {
        events_release_lock($lock);
    }

    return array('data' => array());
}

