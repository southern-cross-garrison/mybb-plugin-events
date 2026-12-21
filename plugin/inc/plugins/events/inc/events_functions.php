<?php
/**
 * MyBB Event Plugin - Core Helper Functions
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

/**
 * Rebuild MyBB's settings, and see that the next request reads the new ones.
 *
 * rebuild_settings() rewrites inc/settings.php, which every request loads with require.
 * Where opcache is on, PHP goes on running its cached copy of the file until it next
 * checks the timestamp - two seconds by default, and never on hosts that turn the check
 * off - so the page a save redirects to would show the settings as they were.
 */
function events_rebuild_settings()
{
    rebuild_settings();

    if(function_exists('opcache_invalidate'))
    {
        // Hosts can disable the function or restrict opcache to some paths, and either way
        // the settings are saved: the Admin CP reads them from the table regardless (see
        // events_admin_stored_settings()), and only a front-end page is left stale.
        @opcache_invalidate(MYBB_ROOT . "inc/settings.php", true);
    }
}

/**
 * Every setting in the plugin's group, as the settings table holds it right now.
 *
 * $mybb->settings comes from the generated inc/settings.php, and rebuild_settings()
 * rewrites that file without invalidating opcache. On a host that caches compiled
 * files, the page a save redirects to runs the old copy, and showed the values from
 * before the save until opcache next checked the file. events_rebuild_settings() asks
 * opcache to drop the file, but a host can refuse, so the Admin CP dispatcher merges
 * these over $mybb->settings before any tab runs.
 *
 * @return array Setting name => value
 */
function events_admin_stored_settings()
{
    global $db;

    $query = $db->write_query("SELECT s.name, s.value
        FROM `" . TABLE_PREFIX . "settings` s
        INNER JOIN `" . TABLE_PREFIX . "settinggroups` g ON g.gid = s.gid
        WHERE g.name = 'events'
        ORDER BY s.name");

    $values = array();
    while($row = $db->fetch_array($query))
    {
        $values[$row['name']] = $row['value'];
    }

    return $values;
}

/**
 * Read a plugin setting without tripping undefined-index notices.
 *
 * @param string $name Setting name without the events_ prefix
 * @return string
 */
function events_get_setting($name)
{
    global $mybb;

    $full_name = "events_" . $name;
    return isset($mybb->settings[$full_name]) ? $mybb->settings[$full_name] : '';
}

/**
 * Whether the board uses working with children checks at all.
 *
 * Read as on unless the setting says otherwise, so a board that has not been re-activated
 * since the setting was added keeps the behaviour it had.
 *
 * @return bool
 */
function events_wwcc_enabled()
{
    return (string)events_get_setting('wwcc_enabled') !== '0';
}

/**
 * Whether a member signing up to troop can name a preapproved costume instead of one on
 * their profile. Off unless the setting says otherwise.
 *
 * @return bool
 */
function events_preapproval_enabled()
{
    return (string)events_get_setting('preapproval_enabled') === '1';
}

/**
 * The post a member troops in a preapproved costume under the terms of, or null when the
 * board names none. A post that has since been deleted or unapproved counts as none, so a
 * stale setting cannot leave members agreeing to steps nobody can read.
 *
 * @return array|null The post row, with the thread's subject as 'thread_subject'
 */
function events_preapproval_requirements()
{
    global $db;

    $pid = (int)events_get_setting('preapproval_post');
    if($pid <= 0)
    {
        return null;
    }

    $query = $db->write_query("SELECT p.pid, p.tid, p.fid, p.message, t.subject AS thread_subject
        FROM `" . TABLE_PREFIX . "posts` p
        INNER JOIN `" . TABLE_PREFIX . "threads` t ON t.tid = p.tid
        WHERE p.pid = " . $pid . " AND p.visible = 1 AND t.visible = 1
        LIMIT 1");
    $post = $db->fetch_array($query);

    return $post ? $post : null;
}

/**
 * What the board calls a working with children check - "Blue Card" in Queensland, for
 * one. Every label that names the check is built from this.
 *
 * @return string
 */
function events_wwcc_name()
{
    $name = trim((string)events_get_setting('wwcc_name'));

    return $name !== '' ? $name : EVENTS_DEFAULT_WWCC_NAME;
}

/**
 * Whether an event asks its attendees for a working with children check.
 *
 * Every surface asks this rather than reading requires_wwcc, so turning the check off
 * for the board switches it off on events that were saved requiring one - and turning
 * it back on brings them back, since the flag on the event is left as it was.
 *
 * @param array $event
 * @return bool
 */
function events_event_requires_wwcc($event)
{
    return events_wwcc_enabled() && !empty($event['requires_wwcc']);
}

/**
 * Whether an event turns away blasters and other hand-held props.
 *
 * Only ever a troop: nobody brings a prop to a social event, so whatever the box was left
 * at there means nothing. Read defensively, since a board that has not run the upgrade
 * adding the column has no key - and an event saying nothing about props allows them.
 *
 * @param array $event
 * @return bool
 */
function events_event_bans_props($event)
{
    return !events_is_social($event) && isset($event['props_allowed']) && empty($event['props_allowed']);
}

/**
 * The most invited wranglers the board can allow each member: the settings page refuses
 * anything above it, and the signup form draws a box for each.
 */
define('EVENTS_GUESTS_MAX_LIMIT', 20);

/**
 * The longest name an invited wrangler can be given, which is what the column holds.
 */
define('EVENTS_GUEST_NAME_MAX_LENGTH', 100);

/**
 * Whether the board has the invited wranglers' tables: one that has not been re-activated
 * since the upgrade adding them has not, and has no guests to read. Asked once a request,
 * since the queues are read on every signup page.
 *
 * @return bool
 */
function events_guest_tables_exist()
{
    global $db;
    static $exists = null;

    if($exists === null)
    {
        $exists = (bool)$db->table_exists("event_plugin_rsvp_guest_days");
    }

    return $exists;
}

/**
 * Whether the board lets members invite wranglers who have no forum account.
 *
 * @return bool
 */
function events_guests_enabled()
{
    return (string)events_get_setting('guests_enabled') === '1';
}

/**
 * How many wranglers each member can invite to an event.
 *
 * @return int
 */
function events_guests_max()
{
    return max(0, min(EVENTS_GUESTS_MAX_LIMIT, (int)events_get_setting('guests_max')));
}

/**
 * Whether a new event starts with invited wranglers allowed.
 *
 * @return bool
 */
function events_guests_default()
{
    return events_guests_enabled() && (string)events_get_setting('guests_default') === '1';
}

/**
 * Whether new invited wranglers can be signed up to an event.
 *
 * A troop only: a social event has no wranglers. Never another board's event, whose
 * signups that board decides and which knows nothing of this board's guests. Read
 * defensively, since a board that has not run the upgrade adding the column has no key.
 *
 * Only ever about inviting more. Guests already signed up keep their places whatever
 * the board or the event says now.
 *
 * @param array $event
 * @return bool
 */
function events_event_allows_guests($event)
{
    return events_guests_enabled()
        && !empty($event['guests_allowed'])
        && !events_is_social($event)
        && empty($event['connect_mirror_id']);
}

/**
 * Whether a member is in the Garrison Members Group, which is who may invite wranglers
 * and write troop reports (events_is_troop_report_author()).
 *
 * @param int|null $user_id
 * @return bool
 */
function events_is_garrison_member($user_id = null)
{
    $group = (int)events_get_setting('garrison_members_group');
    $user = events_get_user($user_id);
    if($group <= 0 || empty($user['uid']))
    {
        return false;
    }

    return in_array($group, events_user_group_ids($user), true);
}

/**
 * How many invited wranglers a member may hold on an event: the board's maximum if they
 * can invite any, and 0 if not.
 *
 * @param array $event
 * @param int|null $user_id
 * @return int
 */
function events_guest_limit($event, $user_id = null)
{
    if(!events_event_allows_guests($event) || !events_is_garrison_member($user_id))
    {
        return 0;
    }

    return events_guests_max();
}

/**
 * The wranglers a member has invited to an event, in the order they were invited.
 *
 * @param int $event_id
 * @param int|null $user_id
 * @return array list of array(id, name, wwcc, status, claimed_at, days (int[]), day_status (day id => status))
 */
function events_get_user_guests($event_id, $user_id = null)
{
    global $db, $mybb;

    $uid = $user_id === null ? (int)$mybb->user['uid'] : (int)$user_id;
    if($uid <= 0 || !events_guest_tables_exist())
    {
        return array();
    }

    $guests = array();
    $query = $db->simple_select("event_plugin_rsvp_guests", "id, name, wwcc, status, claimed_at",
        "event_id = " . (int)$event_id . " AND user_id = " . $uid, array('order_by' => 'claimed_at, id'));
    while($row = $db->fetch_array($query))
    {
        $guests[(int)$row['id']] = array(
            'id'         => (int)$row['id'],
            'name'       => $row['name'],
            'wwcc'       => $row['wwcc'],
            'status'     => $row['status'] === 'waitlisted' ? 'waitlisted' : 'attending',
            'claimed_at' => $row['claimed_at'],
            'days'       => array(),
            'day_status' => array(),
        );
    }

    if($guests)
    {
        $query = $db->simple_select("event_plugin_rsvp_guest_days", "guest_id, event_day_id, status",
            "guest_id IN (" . implode(',', array_keys($guests)) . ")");
        while($row = $db->fetch_array($query))
        {
            $guests[(int)$row['guest_id']]['days'][] = (int)$row['event_day_id'];
            $guests[(int)$row['guest_id']]['day_status'][(int)$row['event_day_id']] = $row['status'];
        }
    }

    return array_values($guests);
}

/**
 * Delete invited wranglers and their day claims.
 *
 * @param string $where A WHERE clause over event_plugin_rsvp_guests
 * @return void
 */
function events_delete_guests_where($where)
{
    global $db;

    if(!events_guest_tables_exist())
    {
        return;
    }

    $ids = array();
    $query = $db->simple_select("event_plugin_rsvp_guests", "id", $where);
    while($row = $db->fetch_array($query))
    {
        $ids[] = (int)$row['id'];
    }

    if($ids)
    {
        $in = implode(',', $ids);
        $db->delete_query("event_plugin_rsvp_guest_days", "guest_id IN (" . $in . ")");
        $db->delete_query("event_plugin_rsvp_guests", "id IN (" . $in . ")");
    }
}

/**
 * The timezone every date the plugin stores is written and read in.
 *
 * Nothing the plugin stores carries an offset: an event's start, its signup cutoff, the
 * day rows under it and the stamps on a troop report are all wall clocks, and a wall
 * clock only means something once a zone is named for it. The board names one, so a
 * garrison whose events happen in Sydney types 18:00 and gets 18:00 in Sydney - whether
 * the forum is hosted there, in Frankfurt, or on a host that moved between the two. The
 * server's own timezone deliberately does not enter into it.
 *
 * A board starts on UTC and names its own zone in Admin CP -> Event Management ->
 * Settings. UTC is also where an unset or unrecognised setting lands: it is the one zone
 * every PHP build can resolve, so a board still renders its dates when the setting names
 * a zone this host has never heard of.
 */
define('EVENTS_DEFAULT_TIMEZONE', 'UTC');

/**
 * What a working with children check is called until the board names its own.
 */
define('EVENTS_DEFAULT_WWCC_NAME', 'WWCC');

/**
 * The 501st Legion's public API, which members' costumes are fetched from
 * (events_legion_api.php).
 */
define('EVENTS_DEFAULT_LEGION_API_URL', 'https://api.501st.com');

/**
 * The timezone dates are being read and written in: the board's, unless the code running
 * is working on an event that keeps its own (events_in_event_timezone()).
 *
 * @return string
 */
function events_timezone_name()
{
    global $events_timezone_scope;

    if(!empty($events_timezone_scope))
    {
        return end($events_timezone_scope);
    }

    return events_board_timezone_name();
}

/**
 * The configured timezone's identifier, or UTC when there is not a usable one.
 *
 * @return string
 */
function events_board_timezone_name()
{
    return events_valid_timezone_name(events_get_setting('timezone'));
}

/**
 * A timezone identifier PHP can resolve, or the default.
 *
 * @param string $name
 * @return string
 */
function events_valid_timezone_name($name)
{
    // Keyed by the raw name rather than resolved once, so a request that changes the
    // setting (the Admin CP settings page) does not go on answering with the old zone.
    static $resolved = array();

    $name = trim((string)$name);

    if(!isset($resolved[$name]))
    {
        $resolved[$name] = EVENTS_DEFAULT_TIMEZONE;

        if($name !== '')
        {
            try
            {
                new DateTimeZone($name);
                $resolved[$name] = $name;
            }
            catch(Exception $e)
            {
                // A zone this build of PHP has never heard of. Falling back is better
                // than fataling on every page that shows a date.
            }
        }
    }

    return $resolved[$name];
}

/**
 * The timezone an event's dates are wall clocks in.
 *
 * The board's, for every event the board made. An event another board publishes here
 * through Garrison Connect keeps the zone it was made in (events.timezone): a Brisbane
 * event that starts at 8am starts at 8am in Brisbane, and a board in Sydney during
 * daylight saving shows it as 8am Brisbane time rather than moving it to 9am, which is
 * when nobody from Brisbane will be there.
 *
 * @param array $event
 * @return string
 */
function events_event_timezone_name(array $event)
{
    $zone = isset($event['timezone']) ? trim((string)$event['timezone']) : '';

    return $zone === '' ? events_board_timezone_name() : events_valid_timezone_name($zone);
}

/**
 * Do some work in an event's timezone: every date read or written while it runs is a wall
 * clock in that zone. Nests, and is put back however the work ends.
 *
 * @param array $event
 * @param callable $work
 * @return mixed What $work returns
 */
function events_in_event_timezone(array $event, $work)
{
    global $events_timezone_scope;

    if(!is_array($events_timezone_scope))
    {
        $events_timezone_scope = array();
    }

    $events_timezone_scope[] = events_event_timezone_name($event);

    try
    {
        return $work();
    }
    finally
    {
        array_pop($events_timezone_scope);
    }
}

/**
 * Put the rest of the request in an event's timezone - for a page that is about one event
 * from top to bottom (the signup form, the attendance sheet).
 *
 * @param array $event
 */
function events_enter_event_timezone(array $event)
{
    global $events_timezone_scope;

    if(!is_array($events_timezone_scope))
    {
        $events_timezone_scope = array();
    }

    $events_timezone_scope[] = events_event_timezone_name($event);
}

/**
 * Where an event's times are, when that is not where the board is: "Brisbane time".
 *
 * @param array $event
 * @return string '' for an event in the board's own zone
 */
function events_event_timezone_label(array $event)
{
    $zone = events_event_timezone_name($event);
    if($zone === events_board_timezone_name())
    {
        return '';
    }

    $parts = explode('/', $zone);

    return str_replace('_', ' ', end($parts)) . ' time';
}

/**
 * @return DateTimeZone
 */
function events_timezone()
{
    static $zones = array();

    $name = events_timezone_name();

    if(!isset($zones[$name]))
    {
        $zones[$name] = new DateTimeZone($name);
    }

    return $zones[$name];
}

/**
 * Format an instant as a wall clock in the event timezone.
 *
 * The plugin's replacement for date()/my_date(): every date it renders, and every date
 * it writes to a DATETIME column, goes through here so the board reads back exactly the
 * wall clock that was entered.
 *
 * my_date() rather than gmdate() so the board's own date handling still runs, and the
 * offset is worked out for this particular instant so a date either side of a daylight
 * saving change is rendered under the offset that was actually in force then.
 *
 * @param string $format
 * @param int|false|null $timestamp Defaults to now; false (an unparseable date) yields ''
 * @return string
 */
function events_date($format, $timestamp = null)
{
    if($timestamp === null)
    {
        $timestamp = TIME_NOW;
    }

    if($timestamp === false || $timestamp === '')
    {
        return '';
    }

    $timestamp = (int)$timestamp;

    return my_date($format, $timestamp, events_timezone_offset($timestamp) / 3600, 0);
}

/**
 * The event timezone's offset from UTC, in seconds, at a given instant.
 *
 * @param int|null $timestamp
 * @return int
 */
function events_timezone_offset($timestamp = null)
{
    if($timestamp === null)
    {
        $timestamp = TIME_NOW;
    }

    return events_timezone()->getOffset(new DateTime('@' . (int)$timestamp));
}

/**
 * Read a stored or submitted date as a wall clock in the event timezone.
 *
 * The plugin's replacement for strtotime(). PHP would read the same string against the
 * server's zone, which is what made a cutoff of "17:00" close at 17:00 wherever the
 * forum happened to be hosted rather than at 17:00 where the event is.
 *
 * @param string $value A date, a time, or a relative expression ('+1 day')
 * @param int|null $base Instant a relative expression is measured from; now by default
 * @return int|false false when the value is not a date at all
 */
function events_strtotime($value, $base = null)
{
    $value = trim((string)$value);

    // MySQL's zero date is how a nullable DATETIME reads on a non-strict server. It is
    // not a moment, and PHP reading it as one (the year zero) put events a long way in
    // the past rather than reporting them as undated.
    if($value === '' || substr($value, 0, 10) === '0000-00-00')
    {
        return false;
    }

    try
    {
        if($base === null)
        {
            $date = new DateTime($value, events_timezone());
        }
        else
        {
            // A timestamp carries no zone of its own, so it is moved into the event's
            // before the expression is applied: "-1 month" from the 1st of a month has
            // to step by that month in the zone the calendar is drawn in.
            $date = new DateTime('@' . (int)$base);
            $date->setTimezone(events_timezone());

            if($date->modify($value) === false)
            {
                return false;
            }
        }
    }
    catch(Exception $e)
    {
        return false;
    }

    return $date->getTimestamp();
}

/**
 * The time of day before which an event's end belongs to the night before: a troop that
 * finishes at 01:00 on Sunday was a Saturday night out. Late enough for any night, early
 * enough that no event is only its last few hours.
 */
define('EVENTS_NIGHT_ENDS', '06:00:00');

/**
 * The dates an event runs on, first to last, as Y-m-d in the event timezone.
 *
 * Every date from the start's to the end's, except where the event finishes in the night
 * after one of them. A 22:00 to 01:00 troop is one night out, not a Saturday and a Sunday:
 * counted by date it became a two-day event, and the form offered a whole-day row for each,
 * to be signed up for separately. So:
 *
 * - an event shorter than a day is on the date it starts, wherever it ends;
 * - an event that ends before EVENTS_NIGHT_ENDS finished the night before, so the date it
 *   ends on is not one of its own. Two nights of 22:00 to 01:00 are two dates, not three,
 *   and the third would otherwise be a row starting at midnight that the second night
 *   runs into.
 *
 * Lengths and times are read off the wall clock rather than counted in seconds, so the
 * answer does not move by an hour on the night the clocks change, and the form's script,
 * which knows nothing about the zone, can reach the same one.
 *
 * The dates are walked in UTC, where every day is the same length - a date has no hours
 * for a daylight saving change to move, and stepping 86400 seconds skips or repeats one.
 *
 * @param string $start_date
 * @param string $end_date
 * @param int $limit Most dates to return
 * @return array empty when either end is not a date or the end is before the start
 */
function events_event_dates($start_date, $end_date, $limit = 400)
{
    $start = events_strtotime($start_date);
    $end = events_strtotime($end_date);

    if($start === false || $end === false || $end < $start)
    {
        return array();
    }

    $utc = new DateTimeZone('UTC');
    $cursor = new DateTime(events_date('Y-m-d', $start), $utc);
    $last = new DateTime(events_date('Y-m-d', $end), $utc);

    $wall_start = new DateTime(events_date('Y-m-d H:i:s', $start), $utc);
    $wall_end = new DateTime(events_date('Y-m-d H:i:s', $end), $utc);
    if($wall_end->getTimestamp() - $wall_start->getTimestamp() < 86400)
    {
        $last = clone $cursor;
    }
    elseif(events_date('H:i:s', $end) < EVENTS_NIGHT_ENDS)
    {
        // At least a day long, so the date before the end's is never before the start's.
        $last->modify('-1 day');
    }

    $dates = array();
    while($cursor <= $last && count($dates) < $limit)
    {
        $dates[] = $cursor->format('Y-m-d');
        $cursor->modify('+1 day');
    }

    return $dates;
}

/**
 * Every timezone the admin can choose from, as identifier => label.
 *
 * The label carries the offset the zone is on *now*, which is what makes a list of 400
 * identifiers pickable; a zone that observes daylight saving will read an hour out for
 * half the year, and that is honest - the plugin follows the zone, not the label.
 *
 * @return array
 */
function events_timezone_choices()
{
    // Four hundred zones, built twice on a settings save (once to check what was posted,
    // once to draw the box) and never changing within a request.
    static $choices = null;

    if($choices !== null)
    {
        return $choices;
    }

    $now = new DateTime('now', new DateTimeZone('UTC'));
    $choices = array();

    foreach(DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $identifier)
    {
        $zone = new DateTimeZone($identifier);
        $minutes = (int)round(abs($zone->getOffset($now)) / 60);

        $choices[$identifier] = $identifier . ' (UTC' . sprintf(
            '%s%02d:%02d',
            $zone->getOffset($now) < 0 ? '-' : '+',
            intdiv($minutes, 60),
            $minutes % 60
        ) . ')';
    }

    return $choices;
}

/**
 * Load a user row, defaulting to the logged in user.
 *
 * @param int|null $user_id
 * @return array|null
 */
function events_get_user($user_id = null)
{
    global $mybb, $db;
    static $cache = array();

    if($user_id === null || (int)$user_id === (int)$mybb->user['uid'])
    {
        return $mybb->user;
    }

    $user_id = (int)$user_id;
    if(!isset($cache[$user_id]))
    {
        $cache[$user_id] = $db->fetch_array($db->simple_select("users", "*", "uid = " . $user_id));
    }

    return $cache[$user_id];
}

/**
 * Every group id a user belongs to (primary + additional).
 *
 * @param array $user
 * @return array of int
 */
function events_user_group_ids($user)
{
    if(empty($user))
    {
        return array();
    }

    $groups = array((int)$user['usergroup']);
    if(!empty($user['additionalgroups']))
    {
        foreach(explode(',', $user['additionalgroups']) as $gid)
        {
            $gid = (int)$gid;
            if($gid)
            {
                $groups[] = $gid;
            }
        }
    }

    return array_unique($groups);
}

/**
 * Is the user allowed to act as an Event Coordinator anywhere?
 *
 * Administrators always qualify. Otherwise the user must be in one of the groups
 * configured in the Event Coordinator User Groups setting.
 *
 * @param int|null $user_id
 * @return bool
 */
function events_is_gec($user_id = null)
{
    global $db;

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    if(events_user_can_admin($user))
    {
        return true;
    }

    $coordinator_groups = events_get_setting('event_coordinator_groups');
    if($coordinator_groups === '')
    {
        return false;
    }

    $coordinator_groups = array_map('intval', explode(',', $coordinator_groups));
    $user_groups = events_user_group_ids($user);

    return (bool)array_intersect($coordinator_groups, $user_groups);
}

/**
 * Does the user hold an admin-CP-capable group?
 *
 * @param array $user
 * @return bool
 */
function events_user_can_admin($user)
{
    global $mybb, $cache;

    if(empty($user['uid']))
    {
        return false;
    }

    // Fast path for the current request's user.
    if((int)$user['uid'] === (int)$mybb->user['uid'] && isset($mybb->usergroup['cancp']))
    {
        return $mybb->usergroup['cancp'] == 1;
    }

    $usergroups = $cache->read("usergroups");
    foreach(events_user_group_ids($user) as $gid)
    {
        if(isset($usergroups[$gid]) && $usergroups[$gid]['cancp'] == 1)
        {
            return true;
        }
    }

    return false;
}

/**
 * Is the user the coordinator for one specific event (or a general coordinator)?
 *
 * @param int $event_id
 * @param int|null $user_id
 * @return bool
 */
function events_is_event_gec($event_id, $user_id = null)
{
    global $db;

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    if(events_is_gec($user['uid']))
    {
        return true;
    }

    $event = events_get_event($event_id);

    return $event && (int)$event['gec_user_id'] === (int)$user['uid'];
}

/**
 * May the user open the event's attendance sheet?
 *
 * Its coordinators can, and so can its point of contact, who is the one the sheet's
 * mobile numbers are for on the day. Only the sheet: a point of contact edits nothing.
 *
 * @param array $event
 * @param int|null $user_id
 * @return bool
 */
function events_can_view_attendance_sheet($event, $user_id = null)
{
    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    return events_is_event_gec($event['id'], $user['uid'])
        || (!empty($event['poc_user_id']) && (int)$event['poc_user_id'] === (int)$user['uid']);
}

/**
 * The kinds of event, token => label.
 *
 * A troop is what the plugin was built for: troopers in costume, wranglers helping, a
 * troop report afterwards that is what credits everybody with the troop. A social event
 * is a plain signup sheet - one list of attendees, who are asked for nothing a troop
 * needs on the day, and no report, so nobody is credited with trooping it.
 *
 * @return array
 */
function events_event_types()
{
    return array('troop' => 'Troop', 'social' => 'Social');
}

/**
 * An event's type. Read defensively: files deployed ahead of the activation that adds
 * the column leave every row without the key, and every one of those is a troop.
 *
 * @param array $event
 * @return string troop|social
 */
function events_event_type($event)
{
    return (is_array($event) && isset($event['event_type']) && $event['event_type'] === 'social') ? 'social' : 'troop';
}

/**
 * @param array $event
 * @return bool
 */
function events_is_social($event)
{
    return events_event_type($event) === 'social';
}

/**
 * Every role a signup can be held in, whatever the event.
 *
 * A trooper turns out in costume. A wrangler is a non-costumed helper, who is not
 * required to be a full member and so has no Legion ID. An attendee is somebody coming
 * to a social event, which has no roles to choose between.
 *
 * This is the list for anything that reads or clears signups whatever the event is (the
 * queues, the rewrite of a signup). What one event can be signed up to is
 * events_event_roles().
 *
 * @return array
 */
function events_rsvp_roles()
{
    return array('trooper', 'wrangler', 'attendee');
}

/**
 * The roles one event takes signups in, in the order they are offered.
 *
 * @param array $event
 * @return array
 */
function events_event_roles($event)
{
    return events_is_social($event) ? array('attendee') : array('trooper', 'wrangler');
}

/**
 * Normalise untrusted input to exactly one of the role tokens.
 *
 * Everything that reaches a query or a hidden input goes through here, so a role is
 * always provably one of the literals. It says nothing about whether an event takes that
 * role - see events_event_roles().
 *
 * @param string $input
 * @return string
 */
function events_rsvp_role($input)
{
    return in_array($input, events_rsvp_roles(), true) ? $input : 'trooper';
}

/**
 * @param string $role
 * @return string
 */
function events_role_label($role)
{
    $labels = array('trooper' => 'Trooper', 'wrangler' => 'Wrangler', 'attendee' => 'Attendee');

    return isset($labels[$role]) ? $labels[$role] : 'Trooper';
}

/**
 * @param int $event_id
 * @return array|null
 */
function events_get_event($event_id)
{
    global $db;

    $event_id = (int)$event_id;
    if(!$event_id)
    {
        return null;
    }

    $event = $db->fetch_array($db->simple_select("event_plugin_events", "*", "id = " . $event_id));

    return $event ? $event : null;
}

/**
 * Ordered list of an event's configured days.
 *
 * @param int $event_id
 * @return array
 */
function events_get_event_days($event_id)
{
    global $db;

    $days = array();
    $query = $db->simple_select("event_plugin_event_days", "*", "event_id = " . (int)$event_id, array("order_by" => "date, start_time", "order_dir" => "ASC"));
    while($day = $db->fetch_array($query))
    {
        $days[] = $day;
    }

    return $days;
}

/**
 * The two ways the events index can be shown.
 *
 * @return array of string
 */
function events_views()
{
    return array('list', 'calendar');
}

/**
 * The view the toggle switches to from the one being shown.
 *
 * @param string $view
 * @return string
 */
function events_other_view($view)
{
    return $view === 'calendar' ? 'list' : 'calendar';
}

/**
 * The view this member last looked at the events index in.
 *
 * Members who have never touched the toggle have no row, and get the list - it is the
 * denser of the two and the one every link into the plugin has always landed on.
 *
 * @param int|null $user_id
 * @return string 'list' or 'calendar'
 */
function events_view_preference($user_id = null)
{
    global $mybb, $db;

    $user_id = $user_id === null ? (int)$mybb->user['uid'] : (int)$user_id;
    if($user_id <= 0)
    {
        return 'list';
    }

    $row = $db->fetch_array($db->simple_select("event_plugin_user_prefs", "events_view", "user_id = " . $user_id));

    return (!empty($row) && in_array($row['events_view'], events_views(), true)) ? $row['events_view'] : 'list';
}

/**
 * Remember the view this member is looking at, for their next visit.
 *
 * Written on every request that names a view rather than only on the toggle itself, so
 * that paging the calendar or filtering a list - both of which carry the view along -
 * keeps the preference current. The read guards the write because that makes the common
 * case, revisiting the view you already prefer, a select on a primary key instead of a
 * write to a MyISAM table that locks for every other reader of the page.
 *
 * @param string $view
 * @param int|null $user_id
 * @return void
 */
function events_save_view_preference($view, $user_id = null)
{
    global $mybb, $db;

    $user_id = $user_id === null ? (int)$mybb->user['uid'] : (int)$user_id;
    if($user_id <= 0 || !in_array($view, events_views(), true))
    {
        return;
    }

    if(events_view_preference($user_id) === $view)
    {
        return;
    }

    $db->replace_query("event_plugin_user_prefs", array(
        'user_id'     => $user_id,
        'events_view' => $db->escape_string($view)
    ), 'user_id');
}

/**
 * May this user open the events pages at all?
 *
 * The events index is members-only. The navigation link is gated on the same check, so
 * nobody is offered a link that would only ever answer "no permission".
 *
 * @param int|null $user_id
 * @return bool
 */
function events_can_view_events_page($user_id = null)
{
    $user = events_get_user($user_id);

    return !empty($user['uid']);
}

/**
 * Is the user on one event's exclusion list?
 *
 * The bare fact, with none of the coordinator carve-out events_hidden_event_ids()
 * applies: being excluded closes signups to you whoever you are, including the
 * coordinator of the event you have been excluded from.
 *
 * @param int $event_id
 * @param int|null $user_id
 * @return bool
 */
function events_is_excluded($event_id, $user_id = null)
{
    global $db;

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    // Every exclusion the member has, read once for the request: the listing asks this of
    // every row it draws. Cached on the same terms as events_hidden_event_ids() - nothing
    // that changes an exclusion goes on to render anything that reads this.
    static $cache = array();

    $uid = (int)$user['uid'];
    if(!isset($cache[$uid]))
    {
        $cache[$uid] = array();

        // Exclusions have no role column: being excluded from an event excludes you from
        // every way of signing up to it.
        $query = $db->simple_select("event_plugin_event_exclusions", "event_id", "user_id = " . $uid);
        while($row = $db->fetch_array($query))
        {
            $cache[$uid][(int)$row['event_id']] = true;
        }
    }

    return isset($cache[$uid][(int)$event_id]);
}

/**
 * The events this user is not allowed to know about.
 *
 * An exclusion used to leave the event in full view with the signup button locked, which
 * told the excluded member everything about an event except the one thing they wanted -
 * and "you have been excluded" beside a list of everyone who is going is a worse way to
 * find out than not being told at all. So an exclusion now hides the event: it is gone
 * from the listing and the calendar, its page, feed and troop report form answer no, and
 * its announcement thread is unreachable (see events_hidden_thread_ids()).
 *
 * Two people are never hidden from an event: whoever coordinates it, and any general
 * coordinator or administrator. Somebody who has to run an event has to be able to open
 * it, and the Admin CP is where an exclusion is put right.
 *
 * Cached for the request. Exclusions only change when an event is saved, and both forms
 * redirect straight afterwards rather than rendering anything that reads this.
 *
 * @param int|null $user_id
 * @return array of int event id
 */
function events_hidden_event_ids($user_id = null)
{
    global $db;

    static $cache = array();

    $user = events_get_user($user_id);
    $uid = empty($user['uid']) ? 0 : (int)$user['uid'];

    // Exclusions name members, so a guest has none. Whether a guest sees an event at all
    // is events_can_view_event()'s business.
    if(!$uid)
    {
        return array();
    }

    if(!isset($cache[$uid]))
    {
        $ids = array();

        if(!events_is_gec($uid))
        {
            $query = $db->query("
                SELECT x.event_id
                FROM " . TABLE_PREFIX . "event_plugin_event_exclusions x
                INNER JOIN " . TABLE_PREFIX . "event_plugin_events e ON e.id = x.event_id
                WHERE x.user_id = " . $uid . " AND e.gec_user_id != " . $uid . "
            ");

            while($row = $db->fetch_array($query))
            {
                $ids[] = (int)$row['event_id'];
            }
        }

        $cache[$uid] = $ids;
    }

    return $cache[$uid];
}

/**
 * The members an event is hidden from - events_hidden_event_ids() asked the other way
 * round, for everything that has to reach those members from the event's side.
 *
 * @param int $event_id
 * @return array of int user id
 */
function events_event_hidden_uids($event_id)
{
    global $db;

    $uids = array();

    $query = $db->query("
        SELECT x.user_id
        FROM " . TABLE_PREFIX . "event_plugin_event_exclusions x
        INNER JOIN " . TABLE_PREFIX . "event_plugin_events e ON e.id = x.event_id
        WHERE x.event_id = " . (int)$event_id . " AND x.user_id != e.gec_user_id
    ");

    while($row = $db->fetch_array($query))
    {
        if(!events_is_gec((int)$row['user_id']))
        {
            $uids[] = (int)$row['user_id'];
        }
    }

    return $uids;
}

/**
 * The announcement threads this user is not allowed to know about.
 *
 * The board's members follow the forums rather than the events listing, so an event that
 * is hidden from the listing but still has a thread anybody can read and reply to is not
 * hidden at all. These are the thread ids the hooks in events_hooks.php keep out of the
 * forums for this member.
 *
 * Only the announcement thread. A troop report is posted to its own forum as its own
 * thread and is deliberately left alone: the report is the garrison's record of what
 * happened, it names who turned out rather than who may sign up, and somebody who was
 * excluded from one event has no reason to be cut out of the board's history of it.
 *
 * @param int|null $user_id
 * @return array of int thread id
 */
function events_hidden_thread_ids($user_id = null)
{
    global $db;

    static $cache = array();

    $user = events_get_user($user_id);
    $uid = empty($user['uid']) ? 0 : (int)$user['uid'];

    if(!$uid)
    {
        return array();
    }

    if(!isset($cache[$uid]))
    {
        $thread_ids = array();
        $event_ids = events_hidden_event_ids($uid);

        if(!empty($event_ids))
        {
            $query = $db->simple_select("event_plugin_events", "thread_id",
                "id IN (" . implode(',', $event_ids) . ") AND thread_id > 0");

            while($row = $db->fetch_array($query))
            {
                $thread_ids[] = (int)$row['thread_id'];
            }
        }

        // A moderator moving the thread with MyBB's default "leave redirect" leaves a
        // stub behind in the old forum: a thread of its own, with its own tid and the
        // announcement's subject, which says "Moved:" in front of it in the listing.
        if(!empty($thread_ids))
        {
            $stubs = array();
            foreach($thread_ids as $thread_id)
            {
                $stubs[] = "'moved|" . $thread_id . "'";
            }

            $query = $db->simple_select("threads", "tid", "closed IN (" . implode(',', $stubs) . ")");
            while($row = $db->fetch_array($query))
            {
                $thread_ids[] = (int)$row['tid'];
            }
        }

        $cache[$uid] = $thread_ids;
    }

    return $cache[$uid];
}

/**
 * Every thread that is some event's announcement thread.
 *
 * One query for the whole request, since the thread listings ask it once per row.
 *
 * @return array of int thread id
 */
function events_announcement_thread_ids()
{
    global $db;

    static $thread_ids = null;

    if($thread_ids === null)
    {
        $thread_ids = array();

        $query = $db->simple_select("event_plugin_events", "thread_id", "thread_id > 0");
        while($row = $db->fetch_array($query))
        {
            $thread_ids[] = (int)$row['thread_id'];
        }
    }

    return $thread_ids;
}

/**
 * Look the given threads up, remembering them for the rest of the request.
 *
 * The listing and the calendar ask after every event they show, so they hand the whole
 * page's thread ids over at once rather than paying a query per event.
 *
 * @param array $thread_ids
 * @return array tid => thread row, holding only the threads that exist
 */
function events_thread_rows(array $thread_ids)
{
    global $db;

    static $cache = array();

    $missing = array();
    foreach($thread_ids as $thread_id)
    {
        $thread_id = (int)$thread_id;
        if($thread_id > 0 && !array_key_exists($thread_id, $cache))
        {
            $missing[$thread_id] = $thread_id;
        }
    }

    if(!empty($missing))
    {
        $query = $db->simple_select("threads", "tid, fid, uid, firstpost, visible, closed",
            "tid IN (" . implode(',', $missing) . ")");
        while($row = $db->fetch_array($query))
        {
            $cache[(int)$row['tid']] = $row;
            unset($missing[(int)$row['tid']]);
        }

        // Remembered as absent too, so a thread that has been deleted is not looked for
        // again on every row that names it.
        foreach($missing as $thread_id)
        {
            $cache[$thread_id] = null;
        }
    }

    $rows = array();
    foreach($thread_ids as $thread_id)
    {
        $thread_id = (int)$thread_id;
        if(!empty($cache[$thread_id]))
        {
            $rows[$thread_id] = $cache[$thread_id];
        }
    }

    return $rows;
}

/**
 * The event's announcement thread, when there is one this member can open.
 *
 * This is what decides whether an event is read in its thread or on event.php, so it asks
 * everything showthread.php would before rendering the thread: that it still exists, has
 * a first post, is approved, is not a moved-thread stub, and sits in a forum this member
 * may read threads in. Anything short of that and the event stays on event.php, because a
 * link that ends on "you do not have permission" loses the event along with the thread.
 *
 * Whether the member may see the *event* is not asked here; everything that calls this has
 * already checked events_can_view_event().
 *
 * @param array $event Event row
 * @param int|null $user_id The member to ask for; the current one when omitted. The
 *                          calendar feed is fetched as a guest and has to name its member.
 * @return array|null thread row
 */
function events_event_thread(array $event, $user_id = null)
{
    global $mybb;

    $user_id = $user_id === null ? (int)$mybb->user['uid'] : (int)$user_id;

    $thread_id = empty($event['thread_id']) ? 0 : (int)$event['thread_id'];
    if(!$thread_id)
    {
        return null;
    }

    $rows = events_thread_rows(array($thread_id));
    if(empty($rows[$thread_id]))
    {
        return null;
    }

    $thread = $rows[$thread_id];
    if((int)$thread['visible'] !== 1 || !(int)$thread['firstpost'] || strpos((string)$thread['closed'], 'moved|') === 0)
    {
        return null;
    }

    // forum_permissions() reads uid 0 as "the current member", which for a guest is the
    // same thing.
    $permissions = forum_permissions((int)$thread['fid'], $user_id);
    if(empty($permissions['canview']) || empty($permissions['canviewthreads']))
    {
        return null;
    }

    if(!empty($permissions['canonlyviewownthreads']) && (int)$thread['uid'] !== $user_id)
    {
        return null;
    }

    return $thread;
}

/**
 * Where a link to this event should go: its thread when there is one to read it in,
 * event.php otherwise.
 *
 * event.php would forward the member to the thread anyway; linking there directly saves
 * the hop, and puts the address the member actually lands on under their cursor.
 *
 * @param array $event Event row
 * @param int|null $user_id Who the link is for; the current member when omitted
 * @return string URL relative to the board root
 */
function events_event_url(array $event, $user_id = null)
{
    $thread = events_event_thread($event, $user_id);
    if($thread)
    {
        return 'showthread.php?tid=' . (int)$thread['tid'];
    }

    return 'event.php?id=' . (int)$event['id'];
}

/**
 * Can the user see this event at all?
 *
 * Pending events are only visible to coordinators and admins; live and archived
 * events are visible to every logged in member except one who has been excluded from
 * them - see events_hidden_event_ids() for why an exclusion hides rather than locks.
 *
 * @param array $event
 * @param int|null $user_id
 * @return bool
 */
function events_can_view_event($event, $user_id = null)
{
    if(empty($event))
    {
        return false;
    }

    if($event['status'] === 'pending')
    {
        return events_is_event_gec($event['id'], $user_id);
    }

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    return !in_array((int)$event['id'], events_hidden_event_ids($user_id), true);
}

/**
 * Why can this user not sign up to this event?
 *
 * Returns null when the signup form may be opened, otherwise a machine-readable reason.
 * The reasons double as the assertions the e2e suite makes when travelling the clock.
 *
 * Signups close at the signup cutoff when one is set. With no cutoff they stay open
 * until the event ends, so somebody who turns up late can still be recorded.
 *
 * Holding a signup already is deliberately *not* a reason: the signup form doubles as
 * the edit form, so a member who wants to add a day or switch from trooping to
 * wrangling walks the same wizard again. The gate is only about whether the event is
 * still accepting changes at all.
 *
 * @param int|array $event Event id or row
 * @param int|null $user_id
 * @return string|null one of: guest, not_found, not_live, excluded, cutoff_passed, event_ended
 */
function events_signup_lock_reason($event, $user_id = null)
{
    if(!is_array($event))
    {
        $event = events_get_event($event);
    }

    if(!$event)
    {
        return 'not_found';
    }

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return 'guest';
    }

    if($event['status'] !== 'live')
    {
        return 'not_live';
    }

    // An excluded member normally cannot reach a page that asks this - the event is
    // hidden from them outright - so this is the check that still has to hold for the
    // coordinator of an event they have been excluded from, and for anything that posts
    // to rsvp.php without having been offered the form.
    if(events_is_excluded($event['id'], $user['uid']))
    {
        return 'excluded';
    }

    return events_event_signup_lock_reason($event);
}

/**
 * Why an event is closed to signups from anybody at all, whoever is asking: not live, past
 * its cutoff, or over. Asked for a member of this board by events_signup_lock_reason(),
 * and for a member of a connected board by the signup another board sends here.
 *
 * @param array $event
 * @return string|null not_live, cutoff_passed or event_ended; null when it is open
 */
function events_event_signup_lock_reason(array $event)
{
    if($event['status'] !== 'live')
    {
        return 'not_live';
    }

    return events_in_event_timezone($event, function() use ($event)
    {
        if(!empty($event['signup_cutoff']) && $event['signup_cutoff'] !== '0000-00-00 00:00:00')
        {
            if(events_strtotime($event['signup_cutoff']) <= TIME_NOW)
            {
                return 'cutoff_passed';
            }
        }
        elseif(events_strtotime($event['end_date']) <= TIME_NOW)
        {
            return 'event_ended';
        }

        return null;
    });
}

/**
 * @param int|array $event
 * @param int|null $user_id
 * @return bool
 */
function events_can_sign_up($event, $user_id = null)
{
    return events_signup_lock_reason($event, $user_id) === null;
}

/**
 * Human readable form of a signup lock reason.
 *
 * @param string $reason
 * @return string
 */
function events_signup_lock_message($reason)
{
    $messages = array(
        'guest'         => 'You must be logged in to sign up.',
        'not_found'     => 'Event not found.',
        'not_live'      => 'This event is not open for signups.',
        'excluded'      => 'You have been excluded from signing up to this event.',
        'cutoff_passed' => 'Signups for this event have closed.',
        'event_ended'   => 'This event has finished, so signups have closed.',
    );

    return isset($messages[$reason]) ? $messages[$reason] : 'You cannot sign up to this event.';
}

/**
 * Short form of a signup lock reason, for the listing's "You" column.
 *
 * That column is one narrow cell holding either a button, a role pill or this, and the
 * sentences events_signup_lock_message() returns are nearly as long as the rest of the
 * row. They sized the column, which left every button in it looking a different size from
 * the message beside it. The event page and the signup page have room to explain; in the
 * column the state is the whole point, so it gets the state and keeps the sentence on the
 * pill's title attribute - "Closed" on its own cannot say whether the cutoff passed or the
 * event is over, and that difference is the reason a member is looking.
 *
 * A reason with no short form falls back to the sentence rather than to a word invented
 * here, so adding a lock reason cannot quietly mislabel itself.
 *
 * @param string $reason
 * @param array|null $event The event row, where one is at hand - see below
 * @return string
 */
function events_signup_lock_label($reason, $event = null)
{
    // One reason, two states. events_signup_lock_reason() answers 'not_live' for anything
    // whose status is not live, so a pending event and an archived one reach this point
    // indistinguishable - and they want opposite words: a pending event is waiting to
    // open, an archived one is shut for good. Only the row knows which, so the label needs
    // it. Without this an archived row read "Pending" next to a Status column that said
    // "Archived". The reason token itself stays 'not_live' - it is what the event page and
    // the suite read, and the distinction is a matter of wording, not of permission.
    if($reason === 'not_live' && isset($event['status']) && $event['status'] === 'archived')
    {
        return 'Closed';
    }

    $labels = array(
        'cutoff_passed' => 'Closed',
        'event_ended'   => 'Closed',
        'not_live'      => 'Pending',
    );

    return isset($labels[$reason]) ? $labels[$reason] : events_signup_lock_message($reason);
}

/**
 * Who a signup belongs to, as one string: "host|uid".
 *
 * Every trooper is a pair - the board their account is on, and their uid there - because
 * Garrison Connect lets members of other boards sign up to this board's events without an
 * account here. '' is this board, so this board's member 5 is "|5", and member 5 of the
 * board at garrison-b.test is "garrison-b.test|5": two different people, though they share
 * a uid. Queues, waitlist moves and the attendance sheet tell people apart by this, never
 * by the uid alone; and nothing that hands a uid to MyBB - a PM, a profile link - is ever
 * given one whose host is not ''.
 *
 * @param string $host
 * @param int $uid
 * @return string
 */
function events_member_key($host, $uid)
{
    return (string)$host . '|' . (int)$uid;
}

/**
 * The member a signup function was asked about, from whatever it was given: a uid or null
 * (the current user) for this board's members, or a key from events_member_key().
 *
 * @param int|string|null $member
 * @return array|null 'host', 'uid' and 'key'; null for a member of this board who does
 *                    not exist
 */
function events_signup_member($member = null)
{
    if(is_string($member) && strpos($member, '|') !== false)
    {
        list($host, $uid) = explode('|', $member, 2);
        if($host !== '')
        {
            return array('host' => $host, 'uid' => (int)$uid, 'key' => events_member_key($host, $uid));
        }
        $member = (int)$uid;
    }

    $user = events_get_user($member);
    if(empty($user['uid']))
    {
        return null;
    }

    return array('host' => '', 'uid' => (int)$user['uid'], 'key' => events_member_key('', $user['uid']));
}

/**
 * What a member is called on this board: their username, or for a member of another
 * board, their garrison's name and their username there ("Redback Garrison: casey").
 *
 * @param string $host
 * @param int $uid
 * @return string Unescaped; '' for somebody nobody here knows of
 */
function events_member_display_name($host, $uid)
{
    global $db;

    if($host === '')
    {
        $user = get_user((int)$uid);
        return $user ? (string)$user['username'] : '';
    }

    $member = $db->fetch_array($db->simple_select("event_plugin_connect_members", "unit_name, username",
        "source_host = '" . $db->escape_string($host) . "' AND source_uid = " . (int)$uid));

    return $member ? $member['unit_name'] . ': ' . $member['username'] : '';
}

/**
 * Whether an event is another board's, with signups taken on that board - the
 * Garrison Connect question, asked from anywhere without loading Garrison Connect for
 * every event that is not one.
 *
 * @param array $event
 * @return bool
 */
function events_is_full_mirror_event($event)
{
    if(empty($event['connect_mirror_id']))
    {
        return false;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";

    return events_connect_is_full_mirror($event);
}

/**
 * The key of a member, without looking anybody up: for comparing against keys already in
 * hand.
 *
 * @param int|string $member A uid of this board's, or a key
 * @return string
 */
function events_member_key_of($member)
{
    return is_string($member) && strpos($member, '|') !== false ? $member : events_member_key('', (int)$member);
}

/**
 * The SQL that picks out one member's rows.
 *
 * @param array $member From events_signup_member()
 * @param string $alias Table alias, with its dot
 * @return string
 */
function events_member_sql(array $member, $alias = '')
{
    global $db;

    return $alias . "source_host = '" . $db->escape_string($member['host']) . "' AND " . $alias . "user_id = " . (int)$member['uid'];
}

/**
 * Does the user hold a place on this event? One on the waitlist does not.
 *
 * @param int $event_id
 * @param int|null $user_id
 * @param string|null $role null for a place in any role
 * @return bool
 */
function events_has_rsvped($event_id, $user_id = null, $role = null)
{
    global $db;

    $user = events_get_user($user_id);
    if(empty($user['uid']))
    {
        return false;
    }

    $where = "event_id = " . (int)$event_id . " AND source_host = '' AND user_id = " . (int)$user['uid']
        . " AND status = 'attending'";
    if($role !== null)
    {
        $where .= " AND role = '" . $db->escape_string(events_rsvp_role($role)) . "'";
    }

    return $db->num_rows($db->simple_select("event_plugin_rsvps", "id", $where)) > 0;
}

/**
 * How many people have signed up to an event in a given role? Invited wranglers count
 * as wranglers.
 *
 * @param int $event_id
 * @param string|null $role null counts every role
 * @return int
 */
function events_rsvp_count($event_id, $role = 'trooper')
{
    global $db;

    $where = "event_id = " . (int)$event_id . " AND status = 'attending'";
    if($role !== null)
    {
        $where .= " AND role = '" . $db->escape_string(events_rsvp_role($role)) . "'";
    }

    $count = (int)$db->fetch_field(
        $db->simple_select("event_plugin_rsvps", "COUNT(*) AS rsvps", $where),
        "rsvps"
    );

    // Invited wranglers hold wrangler places of their own.
    if(($role === null || events_rsvp_role($role) === 'wrangler') && events_guest_tables_exist())
    {
        $count += (int)$db->fetch_field(
            $db->simple_select("event_plugin_rsvp_guests", "COUNT(*) AS guests", "event_id = " . (int)$event_id . " AND status = 'attending'"),
            "guests"
        );
    }

    return $count;
}

/**
 * How many people hold a place in each role the event takes.
 *
 * @param array $event
 * @return array role => count, in events_event_roles() order
 */
function events_signup_role_counts(array $event)
{
    $counts = array();
    foreach(events_event_roles($event) as $role)
    {
        $counts[$role] = events_rsvp_count($event['id'], $role);
    }

    return $counts;
}

/**
 * Does anybody hold a signup to this event, confirmed or waitlisted?
 *
 * @param int $event_id
 * @return bool
 */
function events_event_has_signups($event_id)
{
    global $db;

    return $db->num_rows($db->simple_select("event_plugin_rsvps", "id", "event_id = " . (int)$event_id, array('limit' => 1))) > 0;
}

/**
 * The whole of one member's signup to an event, keyed by role.
 *
 * A signup is up to two rows in event_plugin_rsvps - one per role - because a member can
 * troop some of an event's days and wrangle others. This returns them together so the
 * event page and the signup wizard can reason about the signup as one thing.
 *
 * Waitlisted rows are included: a place in a queue is still the member's signup, and
 * events_write_signup() reads this to find the row it is updating. A caller that only
 * cares about confirmed places reads status and day_status.
 *
 * @param int $event_id
 * @param int|null $user_id
 * @return array role => array(rsvp_id, rsvp_date, status, days (int[]), day_status (day id => status), costumes (string[]))
 */
function events_get_user_signup($event_id, $user_id = null)
{
    global $db;

    // A member of another board has no account here to look up: their key is them.
    $member = events_signup_member($user_id);
    if(!$member)
    {
        return array();
    }

    $signup = array();
    $query = $db->simple_select("event_plugin_rsvps", "id, role, rsvp_date, status",
        "event_id = " . (int)$event_id . " AND " . events_member_sql($member));
    while($row = $db->fetch_array($query))
    {
        $rsvp_id = (int)$row['id'];

        $days = array();
        $day_status = array();
        $day_query = $db->simple_select("event_plugin_rsvp_days", "event_day_id, status", "rsvp_id = " . $rsvp_id);
        while($day = $db->fetch_array($day_query))
        {
            $days[] = (int)$day['event_day_id'];
            $day_status[(int)$day['event_day_id']] = $day['status'];
        }

        $costumes = array();
        $costume_query = $db->simple_select("event_plugin_rsvp_costumes", "costume", "rsvp_id = " . $rsvp_id);
        while($costume = $db->fetch_array($costume_query))
        {
            $costumes[] = $costume['costume'];
        }

        $signup[events_rsvp_role($row['role'])] = array(
            'rsvp_id'    => $rsvp_id,
            'rsvp_date'  => $row['rsvp_date'],
            'status'     => $row['status'] === 'waitlisted' ? 'waitlisted' : 'attending',
            'days'       => $days,
            'day_status' => $day_status,
            'costumes'   => $costumes,
        );
    }

    return $signup;
}

/**
 * Whether a signup holds a confirmed place anywhere - the ones that belong on the
 * calendar, and the ones the troop report and reminders count.
 *
 * @param array $signup From events_get_user_signup()
 * @return bool
 */
function events_signup_has_place(array $signup)
{
    foreach($signup as $held)
    {
        if($held['status'] === 'attending')
        {
            return true;
        }
    }

    return false;
}

/**
 * Take a named database lock, waiting up to $timeout seconds for whoever holds it.
 *
 * The plugin's tables are MyISAM, so there are no transactions to make a read-then-write
 * atomic, and a double-clicked submit is two requests racing through the same check. A
 * write that has to see the state the previous one left must hold one of these around
 * the read *and* the write. Anything read before the lock was taken is stale.
 *
 * Named locks belong to the connection, so this goes over the write connection - where
 * the writes it guards go - and one left behind by a request that died in error() or
 * exit is released when that connection closes. Lock names are server-wide, so the
 * database name and table prefix go into the hash to keep two boards on one server apart.
 *
 * @param string $name
 * @param int $timeout
 * @return bool false if the lock could not be had in time
 */
function events_acquire_lock($name, $timeout = 15)
{
    global $db;

    $query = $db->write_query("SELECT GET_LOCK('" . events_lock_name($name) . "', " . (int)$timeout . ") AS acquired");

    return (int)$db->fetch_field($query, 'acquired') === 1;
}

/**
 * Release a lock taken with events_acquire_lock().
 *
 * @param string $name
 * @return void
 */
function events_release_lock($name)
{
    global $db;

    $db->write_query("SELECT RELEASE_LOCK('" . events_lock_name($name) . "')");
}

/**
 * @param string $name
 * @return string
 */
function events_lock_name($name)
{
    global $db;

    return 'events_' . md5($db->database . '|' . TABLE_PREFIX . '|' . $name);
}

/**
 * The name of the lock every write to an event's signups holds.
 *
 * One lock for the whole event rather than one per member, because a signup's place
 * depends on everybody else's: two members confirming at once for the last place both
 * read "one left" under per-member locks, and both get it. It still covers the
 * double-clicked Confirm the per-member lock was for.
 *
 * @param int $event_id
 * @return string
 */
function events_signup_lock($event_id)
{
    return 'signup:' . (int)$event_id;
}

/**
 * The name of the lock held while an event's troop report is posted, reminded about or
 * counted: troop_report.php, the reminder task and the attendance recount all read the
 * report row and then write on the strength of it.
 *
 * @param int $event_id
 * @return string
 */
function events_troop_report_lock($event_id)
{
    return 'troop_report:' . (int)$event_id;
}

/**
 * Write a member's signup, replacing whatever they had before.
 *
 * $role_days is the whole intent: a role that is absent from it is a role the member is
 * no longer holding, and its row (with its days and costumes) is deleted. A role that is
 * present keeps its existing row - and so its original rsvp_date, which is what a
 * coordinator sorts on - and has its days and costumes rewritten.
 *
 * Costumes only ever attach to the trooper row; a wrangler is not in costume.
 *
 * The whole write holds the event's signup lock (events_signup_lock()), and the signup it
 * replaces is read inside that lock. A double-clicked Confirm is two of these at once,
 * and without it both read "no signup yet": the second insert then trips the
 * event_user_role key, or both rewrite the same row's costumes and leave each one twice.
 * Held, the second request finds the row the first just wrote and updates it. The same
 * lock is what makes a place taken by one member visible to the next.
 *
 * Anybody the write moves up off a waitlist - a member dropping a day frees a place - is
 * PMed once the lock is released. The member saving is not: they know what they did.
 *
 * @param int $event_id
 * @param int $user_id
 * @param array $role_days role => array of event_day_id (empty array for an event with no days)
 * @param array $costumes
 * @param array|null $guests The wranglers the member is inviting, as events_write_guests()
 *                           takes them; null leaves the ones they have as they are
 * The member's exclusion is read again once the lock is held, because the page checked it
 * before the lock was taken and events_save_event() writes exclusions under this same
 * lock: a member excluded while their form was open is refused here rather than left
 * holding a signup the exclusion was meant to withdraw. Withdrawing is still allowed.
 *
 * @return bool|string true once written; false if the lock could not be had, or
 *                     'excluded' if the member has been excluded - nothing is written
 *                     in either case
 */
function events_save_signup($event_id, $user_id, array $role_days, array $costumes, $guests = null)
{
    global $db;

    $event_id = (int)$event_id;
    $member = events_signup_member($user_id);
    if(!$member)
    {
        return false;
    }
    $lock = events_signup_lock($event_id);

    if(!events_acquire_lock($lock))
    {
        return false;
    }

    // Straight from the table: events_is_excluded() caches for the request, and what it
    // cached was read before the lock. Exclusions are this board's members only.
    if(!empty($role_days) && $member['host'] === '' && $db->fetch_field($db->simple_select("event_plugin_event_exclusions", "COUNT(*) AS excluded",
        "event_id = " . $event_id . " AND user_id = " . $member['uid']), 'excluded'))
    {
        events_release_lock($lock);
        return 'excluded';
    }

    events_write_signup($event_id, $member['key'], $role_days, $costumes, $guests);
    $moves = events_rebalance_waitlist($event_id);
    events_release_lock($lock);

    events_send_waitlist_pms($event_id, $moves, null, $member['key']);

    return true;
}

/**
 * The body of events_save_signup(), which must only be called with its lock held.
 *
 * Day claims the member already holds are kept rather than rewritten, because a claim's
 * claimed_at is its place in that day's queue: re-inserting it on every save would send
 * a member to the back of the waitlist for changing their costume. A new claim joins the
 * back of its queue, confirmed if there is room there and waitlisted if not.
 *
 * Leaves the rows' own status to events_rebalance_waitlist(), which every caller runs
 * before releasing the lock.
 *
 * @param int $event_id
 * @param int $user_id
 * @param array $role_days
 * @param array $costumes
 * @param array|null $guests See events_write_guests()
 * @return void
 */
function events_write_signup($event_id, $user_id, array $role_days, array $costumes, $guests = null)
{
    global $db;

    $event_id = (int)$event_id;
    $member = events_signup_member($user_id);
    if(!$member)
    {
        return;
    }
    $event = events_get_event($event_id);
    $existing = events_get_user_signup($event_id, $member['key']);
    $queues = events_signup_queues($event_id);
    $now = $db->escape_string(events_date('Y-m-d H:i:s'));

    // A role the event does not take is never written: a troop has no attendees and a
    // social event no troopers. Left out of the intent, a role is dropped below like any
    // other, so a signup can only ever end up holding what the event offers.
    $role_days = $event ? array_intersect_key($role_days, array_flip(events_event_roles($event))) : array();

    foreach(events_rsvp_roles() as $role)
    {
        $held = isset($existing[$role]) ? $existing[$role] : null;

        if(!array_key_exists($role, $role_days))
        {
            if($held)
            {
                $db->delete_query("event_plugin_rsvp_days", "rsvp_id = " . (int)$held['rsvp_id']);
                $db->delete_query("event_plugin_rsvp_costumes", "rsvp_id = " . (int)$held['rsvp_id']);
                $db->delete_query("event_plugin_rsvps", "id = " . (int)$held['rsvp_id']);
            }

            continue;
        }

        $day_ids = array_values(array_unique(array_map('intval', $role_days[$role])));

        if($held)
        {
            $rsvp_id = (int)$held['rsvp_id'];
            $held_days = $held['days'];

            $dropped = array_diff($held_days, $day_ids);
            if($dropped)
            {
                $db->delete_query("event_plugin_rsvp_days", "rsvp_id = " . $rsvp_id
                    . " AND event_day_id IN (" . implode(',', array_map('intval', $dropped)) . ")");
            }

            $db->delete_query("event_plugin_rsvp_costumes", "rsvp_id = " . $rsvp_id);
        }
        else
        {
            $held_days = array();

            // An event with no days has no claims to carry the place, so the row does.
            $place = events_place_status($event, $role, 0, $member['key'], $queues);

            $rsvp_id = (int)$db->insert_query("event_plugin_rsvps", array(
                'event_id'    => $event_id,
                'user_id'     => $member['uid'],
                'source_host' => $db->escape_string($member['host']),
                'role'      => $db->escape_string($role),
                'rsvp_date' => $now,
                'status'    => $place['status'],
            ));
        }

        foreach(array_diff($day_ids, $held_days) as $day_id)
        {
            $place = events_place_status($event, $role, $day_id, $member['key'], $queues);

            $db->insert_query("event_plugin_rsvp_days", array(
                'rsvp_id'      => $rsvp_id,
                'event_day_id' => (int)$day_id,
                'status'       => $place['status'],
                'claimed_at'   => $now,
            ));
        }

        if($role === 'trooper')
        {
            foreach(array_unique($costumes) as $costume)
            {
                $db->insert_query("event_plugin_rsvp_costumes", array(
                    'rsvp_id' => $rsvp_id,
                    'costume' => $db->escape_string($costume),
                ));
            }
        }
    }

    // Only this board's members invite anybody.
    if($member['host'] === '' && $event)
    {
        events_write_guests($event, $member['uid'], $role_days, $guests);
    }
}

/**
 * Write the wranglers a member has invited, and keep them on the member's days. The body
 * of events_write_signup(), under the same lock.
 *
 * A member's guests are only ever there with the member: a signup with no roles left
 * takes every one of them with it, whoever withdrew it - the member, a coordinator, an
 * exclusion, a day the event lost. Otherwise each guest is on every day the member is, in
 * either role, and claims a day the member adds at the back of that day's queue.
 *
 * A guest the member keeps keeps their place, even renamed, for the same reason a member
 * keeps theirs when changing costume. A new one joins the back of every queue it claims,
 * after the member's own claims, which have just been written.
 *
 * @param array $event
 * @param int $uid The member who invited them
 * @param array $role_days The member's whole intent, as events_write_signup() wrote it
 * @param array|null $guests list of array('id' => an existing guest's, or 0 for a new one, 'name', 'wwcc');
 *                           null leaves who they are as it is
 * @return void
 */
function events_write_guests(array $event, $uid, array $role_days, $guests)
{
    global $db;

    if(!events_guest_tables_exist())
    {
        return;
    }

    $event_id = (int)$event['id'];
    $uid = (int)$uid;
    $where = "event_id = " . $event_id . " AND user_id = " . $uid;

    if(empty($role_days))
    {
        events_delete_guests_where($where);
        return;
    }

    $existing = array();
    foreach(events_get_user_guests($event_id, $uid) as $guest)
    {
        $existing[$guest['id']] = $guest;
    }

    $now = $db->escape_string(events_date('Y-m-d H:i:s'));

    // Every queue as the member's own claims have left it, and how long each one is: a
    // claim made now is attending while there is room, and joins the back either way.
    $queues = events_signup_queues($event_id);
    $cap = events_event_cap($event, 'wrangler');
    $lengths = array();
    $claim_status = function($place) use ($queues, $cap, &$lengths)
    {
        if(!isset($lengths[$place]))
        {
            $lengths[$place] = isset($queues['wrangler'][$place]) ? count($queues['wrangler'][$place]) : 0;
        }

        $status = ($cap === 0 || $lengths[$place] < $cap) ? 'attending' : 'waitlisted';
        $lengths[$place]++;

        return $status;
    };

    // The days the member is on, in either role; none for an event with no days, where a
    // guest's own row is their place.
    $member_days = array();
    foreach($role_days as $day_ids)
    {
        foreach($day_ids as $day_id)
        {
            $member_days[(int)$day_id] = true;
        }
    }
    $member_days = array_keys($member_days);
    sort($member_days);

    if($guests !== null)
    {
        $kept = array();
        foreach($guests as $guest)
        {
            $name = my_substr(trim((string)(isset($guest['name']) ? $guest['name'] : '')), 0, EVENTS_GUEST_NAME_MAX_LENGTH);
            $wwcc = my_substr(trim((string)(isset($guest['wwcc']) ? $guest['wwcc'] : '')), 0, 64);
            if($name === '')
            {
                continue;
            }

            $id = isset($guest['id']) ? (int)$guest['id'] : 0;
            if($id && isset($existing[$id]) && !isset($kept[$id]))
            {
                $db->update_query("event_plugin_rsvp_guests", array(
                    'name' => $db->escape_string($name),
                    'wwcc' => $db->escape_string($wwcc),
                ), "id = " . $id);
                $kept[$id] = true;
                continue;
            }

            $id = (int)$db->insert_query("event_plugin_rsvp_guests", array(
                'event_id'   => $event_id,
                'user_id'    => $uid,
                'name'       => $db->escape_string($name),
                'wwcc'       => $db->escape_string($wwcc),
                'status'     => empty($member_days) ? $claim_status(0) : 'attending',
                'claimed_at' => $now,
            ));
            $existing[$id] = array('id' => $id, 'days' => array());
            $kept[$id] = true;
        }

        $gone = array_diff(array_keys($existing), array_keys($kept));
        if($gone)
        {
            events_delete_guests_where($where . " AND id IN (" . implode(',', array_map('intval', $gone)) . ")");
            $existing = array_intersect_key($existing, $kept);
        }
    }

    // In the order they were invited, so guests claiming the same day at once queue that way.
    ksort($existing);
    foreach($existing as $guest_id => $guest)
    {
        $dropped = array_diff($guest['days'], $member_days);
        if($dropped)
        {
            $db->delete_query("event_plugin_rsvp_guest_days", "guest_id = " . (int)$guest_id
                . " AND event_day_id IN (" . implode(',', array_map('intval', $dropped)) . ")");
        }

        foreach(array_diff($member_days, $guest['days']) as $day_id)
        {
            $db->insert_query("event_plugin_rsvp_guest_days", array(
                'guest_id'     => (int)$guest_id,
                'event_day_id' => (int)$day_id,
                'status'       => $claim_status((int)$day_id),
                'claimed_at'   => $now,
            ));
        }
    }
}

/**
 * An event's maximum for a role. 0 is no limit.
 *
 * The same number applies to every day of the event: each day has a queue of its own
 * for each role, and the maximum is how many of each queue get a place.
 *
 * @param array $event
 * @param string $role
 * @return int
 */
function events_event_cap(array $event, $role)
{
    $columns = array('trooper' => 'max_troopers', 'wrangler' => 'max_wranglers', 'attendee' => 'max_attendees');
    $column = $columns[events_rsvp_role($role)];

    return isset($event[$column]) ? max(0, (int)$event[$column]) : 0;
}

/**
 * Every queue for an event's places, in queue order.
 *
 * A place is a role on one day, keyed by the day's id, or by 0 for a signup with no day
 * claims - which is every signup to an event with no days, where the row itself carries
 * the place. A queue is ordered by when each claim was made, which is signup order: a
 * claim is kept, with its claimed_at, for as long as the member holds that day. Claims
 * made in the same second are in the order they were inserted, which is the claim's id -
 * never the signup's, which says when the member first signed up, not when they claimed
 * this day.
 *
 * Invited wranglers (events_get_user_guests()) are in the wrangler queues too, each in a
 * place of their own. Their claims are in tables of their own, so an id cannot order a
 * guest's claim against a member's. A guest is claimed straight after the member who
 * invited them, in the same save, so within one second a guest sorts directly behind the
 * last claim (any role) its member made on that place in that second - ahead of a member
 * who signed up later in the same second - and behind every member's claim if its
 * member made none then. Guests tied on that are in the order of their own ids. A
 * guest's entry is keyed 'guest:<id>' rather than by the member who invited them, whose
 * own place it is not, and names that member as host_member.
 *
 * @param int $event_id
 * @return array role => place => list of array(rsvp_id, uid, host, member, status, claimed_at,
 *               guest_id, host_member, name) - guest_id is 0 for a member's own claim
 */
function events_signup_queues($event_id)
{
    global $db;

    $event_id = (int)$event_id;
    $queues = array_fill_keys(events_rsvp_roles(), array());

    // place => member => claimed_at => the last claim they made on it in that second, which
    // is where a guest they invited then stands.
    $member_claims = array();

    $query = $db->query("
        SELECT r.id AS rsvp_id, r.user_id, r.source_host, r.role, d.id AS claim_id, d.event_day_id, d.status, d.claimed_at
        FROM " . TABLE_PREFIX . "event_plugin_rsvps r
        INNER JOIN " . TABLE_PREFIX . "event_plugin_rsvp_days d ON d.rsvp_id = r.id
        WHERE r.event_id = " . $event_id . "
        ORDER BY d.claimed_at ASC, d.id ASC
    ");
    while($row = $db->fetch_array($query))
    {
        $entry = events_queue_entry($row, (int)$row['claim_id'], $row['claimed_at']);
        $queues[events_rsvp_role($row['role'])][(int)$row['event_day_id']][] = $entry;
        $member_claims[(int)$row['event_day_id']][$entry['member']][$row['claimed_at']] = (int)$row['claim_id'];
    }

    $query = $db->query("
        SELECT r.id AS rsvp_id, r.user_id, r.source_host, r.role, r.status, r.rsvp_date
        FROM " . TABLE_PREFIX . "event_plugin_rsvps r
        WHERE r.event_id = " . $event_id . "
          AND NOT EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_days d WHERE d.rsvp_id = r.id)
        ORDER BY r.rsvp_date ASC, r.id ASC
    ");
    while($row = $db->fetch_array($query))
    {
        $entry = events_queue_entry($row, (int)$row['rsvp_id'], $row['rsvp_date']);
        $queues[events_rsvp_role($row['role'])][0][] = $entry;
        $member_claims[0][$entry['member']][$row['rsvp_date']] = (int)$row['rsvp_id'];
    }

    if(!events_guest_tables_exist())
    {
        return $queues;
    }

    $guest_places = array();

    $query = $db->query("
        SELECT g.id AS guest_id, g.user_id, g.name, d.id AS claim_id, d.event_day_id, d.status, d.claimed_at
        FROM " . TABLE_PREFIX . "event_plugin_rsvp_guests g
        INNER JOIN " . TABLE_PREFIX . "event_plugin_rsvp_guest_days d ON d.guest_id = g.id
        WHERE g.event_id = " . $event_id . "
        ORDER BY d.claimed_at ASC, d.id ASC
    ");
    while($row = $db->fetch_array($query))
    {
        $guest_places[(int)$row['event_day_id']][] = events_guest_queue_entry($row, (int)$row['claim_id'], $row['claimed_at']);
    }

    $query = $db->query("
        SELECT g.id AS guest_id, g.user_id, g.name, g.status, g.claimed_at
        FROM " . TABLE_PREFIX . "event_plugin_rsvp_guests g
        WHERE g.event_id = " . $event_id . "
          AND NOT EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days d WHERE d.guest_id = g.id)
        ORDER BY g.claimed_at ASC, g.id ASC
    ");
    while($row = $db->fetch_array($query))
    {
        $guest_places[0][] = events_guest_queue_entry($row, (int)$row['guest_id'], $row['claimed_at']);
    }

    foreach($guest_places as $place => $guests)
    {
        foreach($guests as $index => $guest)
        {
            $guests[$index]['tie'] = isset($member_claims[$place][$guest['host_member']][$guest['claimed_at']])
                ? $member_claims[$place][$guest['host_member']][$guest['claimed_at']]
                : PHP_INT_MAX;
        }
        $queue = isset($queues['wrangler'][$place]) ? $queues['wrangler'][$place] : array();
        $queues['wrangler'][$place] = events_merge_queue($queue, $guests);
    }

    return $queues;
}

/**
 * One member's claim, as events_signup_queues() lists it.
 *
 * @param array $row user_id, source_host, rsvp_id, status
 * @param int $claim_id What orders it within its second
 * @param string $claimed_at
 * @return array
 */
function events_queue_entry(array $row, $claim_id, $claimed_at)
{
    $member = events_member_key($row['source_host'], $row['user_id']);

    return array(
        'rsvp_id'     => (int)$row['rsvp_id'],
        'uid'         => (int)$row['user_id'],
        'host'        => $row['source_host'],
        'member'      => $member,
        'status'      => $row['status'],
        'claimed_at'  => $claimed_at,
        'claim_id'    => (int)$claim_id,
        'guest_id'    => 0,
        'host_member' => $member,
        'name'        => '',
    );
}

/**
 * One invited wrangler's claim, as events_signup_queues() lists it. The member who
 * invited them is always this board's.
 *
 * @param array $row guest_id, user_id, name, status
 * @param int $claim_id
 * @param string $claimed_at
 * @return array
 */
function events_guest_queue_entry(array $row, $claim_id, $claimed_at)
{
    return array(
        'rsvp_id'     => 0,
        'uid'         => (int)$row['user_id'],
        'host'        => '',
        'member'      => 'guest:' . (int)$row['guest_id'],
        'status'      => $row['status'],
        'claimed_at'  => $claimed_at,
        'claim_id'    => (int)$claim_id,
        'guest_id'    => (int)$row['guest_id'],
        'host_member' => events_member_key('', $row['user_id']),
        'name'        => $row['name'],
    );
}

/**
 * A place's member claims and guest claims as one queue: by claimed_at, and within a
 * second each guest directly behind its member's claim (see events_signup_queues()).
 *
 * @param array $members One place's member entries
 * @param array $guests Its guest entries, each with 'tie': the claim id of its member's
 *                      claim in the same second, PHP_INT_MAX for none
 * @return array
 */
function events_merge_queue(array $members, array $guests)
{
    $merged = array_merge($members, $guests);
    usort($merged, function($a, $b)
    {
        $compared = strcmp($a['claimed_at'], $b['claimed_at']);
        if($compared !== 0)
        {
            return $compared;
        }

        // Where in the second each stands: a member's claim at its own id, a guest just
        // after its member's.
        $a_at = $a['guest_id'] ? $a['tie'] : $a['claim_id'];
        $b_at = $b['guest_id'] ? $b['tie'] : $b['claim_id'];
        if($a_at !== $b_at)
        {
            return $a_at < $b_at ? -1 : 1;
        }

        if(!$a['guest_id'] !== !$b['guest_id'])
        {
            return $a['guest_id'] ? 1 : -1;
        }

        return $a['claim_id'] < $b['claim_id'] ? -1 : ($a['claim_id'] > $b['claim_id'] ? 1 : 0);
    });

    return $merged;
}

/**
 * Where a member stands, or would stand, in one place's queue.
 *
 * A member already in the queue is wherever they are. Anybody else is asked about as a
 * newcomer, who joins the back: confirmed if the queue is shorter than the maximum,
 * waitlisted behind everybody already waiting if not.
 *
 * @param array $event
 * @param string $role
 * @param int $day_id 0 for an event with no days
 * @param int $user_id
 * @param array|null $queues From events_signup_queues(), to save reading them per place
 * @return array('status' => attending|waitlisted, 'position' => place on the waitlist, 0 when confirmed, 'held' => bool)
 */
function events_place_status(array $event, $role, $day_id, $user_id, $queues = null)
{
    if($queues === null)
    {
        $queues = events_signup_queues($event['id']);
    }

    $role = events_rsvp_role($role);
    $queue = isset($queues[$role][(int)$day_id]) ? $queues[$role][(int)$day_id] : array();
    $key = events_member_key_of($user_id);

    $waiting = 0;
    foreach($queue as $claim)
    {
        if($claim['status'] === 'waitlisted')
        {
            $waiting++;
        }

        if($claim['member'] === $key)
        {
            return $claim['status'] === 'waitlisted'
                ? array('status' => 'waitlisted', 'position' => $waiting, 'held' => true)
                : array('status' => 'attending', 'position' => 0, 'held' => true);
        }
    }

    $cap = events_event_cap($event, $role);
    if($cap === 0 || count($queue) < $cap)
    {
        return array('status' => 'attending', 'position' => 0, 'held' => false);
    }

    return array('status' => 'waitlisted', 'position' => $waiting + 1, 'held' => false);
}

/**
 * The roles an event has no room left in for a newcomer, on any of its days.
 *
 * A role is full when every one of its places is: somebody signing up to it now can only
 * join a waitlist, whichever days they pick. A role with room on some days is not, since
 * the wizard is where somebody says which days they are coming.
 *
 * @param array $event
 * @param array|null $queues From events_signup_queues()
 * @return string[]
 */
function events_full_roles(array $event, $queues = null)
{
    if($queues === null)
    {
        $queues = events_signup_queues($event['id']);
    }

    $places = array();
    foreach(events_get_event_days($event['id']) as $day)
    {
        $places[] = (int)$day['id'];
    }
    if(empty($places))
    {
        $places[] = 0;
    }

    $full = array();
    foreach(events_event_roles($event) as $role)
    {
        $cap = events_event_cap($event, $role);
        if($cap === 0)
        {
            continue;
        }

        $has_room = false;
        foreach($places as $place)
        {
            $queue = isset($queues[$role][$place]) ? $queues[$role][$place] : array();
            if(count($queue) < $cap)
            {
                $has_room = true;
                break;
            }
        }

        if(!$has_room)
        {
            $full[] = $role;
        }
    }

    return $full;
}

/**
 * The places whose status would change if the event's queues were settled now.
 *
 * The whole rule: in each queue, the first max places are confirmed and the rest are
 * waitlisted. A new claim only ever joins the back and a claim keeps its place for as
 * long as it is held, so every confirmed claim is ahead of every waitlisted one and the
 * rule only ever moves people at the boundary - a dropout moves the next person up, a
 * higher maximum confirms that many more, and a lower one sends the most recent confirmed
 * places back to the waitlist, where they are first in line because they were earlier.
 *
 * Writes nothing, so the event form can ask what a save would do before it is made.
 *
 * @param array $event
 * @param array|null $caps role => maximum, to ask about maximums not yet saved
 * @param array $ignore 'uids' and 'days' a pending save is about to remove
 * @return array list of array(rsvp_id, guest_id, name, uid, host, member, role, day_id, status) -
 *               status is the new one; guest_id is an invited wrangler's (0 for a member's
 *               own place), whose member is the one who invited them
 */
function events_waitlist_moves(array $event, $caps = null, array $ignore = array())
{
    // Members to leave out, by key - or by uid, for this board's.
    $ignore_members = isset($ignore['members']) ? $ignore['members'] : array();
    foreach(isset($ignore['uids']) ? $ignore['uids'] : array() as $uid)
    {
        $ignore_members[] = events_member_key('', $uid);
    }
    $ignore_days = isset($ignore['days']) ? array_map('intval', $ignore['days']) : array();

    $moves = array();
    foreach(events_signup_queues($event['id']) as $role => $places)
    {
        $cap = ($caps !== null && isset($caps[$role])) ? max(0, (int)$caps[$role]) : events_event_cap($event, $role);

        foreach($places as $day_id => $queue)
        {
            if($day_id && in_array((int)$day_id, $ignore_days, true))
            {
                continue;
            }

            $position = 0;
            foreach($queue as $claim)
            {
                // A member's invited wranglers go with them, so a save removing the
                // member removes their guests' places too.
                if(in_array($claim['host_member'], $ignore_members, true))
                {
                    continue;
                }

                $position++;
                $status = ($cap === 0 || $position <= $cap) ? 'attending' : 'waitlisted';

                if($status !== $claim['status'])
                {
                    $moves[] = array(
                        'rsvp_id'  => $claim['rsvp_id'],
                        'guest_id' => $claim['guest_id'],
                        'name'     => $claim['name'],
                        'uid'      => $claim['uid'],
                        'host'     => $claim['host'],
                        'member'   => $claim['host_member'],
                        'role'     => $role,
                        'day_id'   => (int)$day_id,
                        'status'   => $status,
                    );
                }
            }
        }
    }

    return $moves;
}

/**
 * Settle an event's queues, and bring each signup's own status into step with its days.
 *
 * Must be called with events_signup_lock() held, by whatever changed the signups or the
 * maximums. An event that has finished is left as it was: its lists are the record of
 * who went, and a coordinator tidying the maximum afterwards should not reshuffle them or
 * PM anybody about a place at something that is over.
 *
 * @param int $event_id
 * @return array The moves made, from events_waitlist_moves(), for events_send_waitlist_pms()
 */
function events_rebalance_waitlist($event_id)
{
    global $db;

    $event_id = (int)$event_id;
    $event = events_get_event($event_id);
    if(!$event)
    {
        return array();
    }

    // Another board's event with full signups has its queue settled there, and only its
    // outcome comes here (events_connect_mirror.php): deciding it again here would move
    // members this board does not own the places of.
    if(!empty($event['connect_mirror_id']))
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
        if(events_connect_is_full_mirror($event))
        {
            return array();
        }
    }

    $moves = array();
    if(!events_has_ended($event))
    {
        $moves = events_waitlist_moves($event);
    }

    foreach($moves as $move)
    {
        if(!empty($move['guest_id']))
        {
            if($move['day_id'])
            {
                $db->update_query("event_plugin_rsvp_guest_days", array('status' => $move['status']),
                    "guest_id = " . (int)$move['guest_id'] . " AND event_day_id = " . (int)$move['day_id']);
            }
            else
            {
                $db->update_query("event_plugin_rsvp_guests", array('status' => $move['status']), "id = " . (int)$move['guest_id']);
            }
        }
        elseif($move['day_id'])
        {
            $db->update_query("event_plugin_rsvp_days", array('status' => $move['status']),
                "rsvp_id = " . (int)$move['rsvp_id'] . " AND event_day_id = " . (int)$move['day_id']);
        }
        else
        {
            $db->update_query("event_plugin_rsvps", array('status' => $move['status']), "id = " . (int)$move['rsvp_id']);
        }
    }

    // A signup with days is attending if any of them is: that is what every status =
    // 'attending' read elsewhere - reminders, counts, the calendar feed - means by it.
    $db->write_query("
        UPDATE " . TABLE_PREFIX . "event_plugin_rsvps r
        SET r.status = IF(EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_days d WHERE d.rsvp_id = r.id AND d.status = 'attending'), 'attending', 'waitlisted')
        WHERE r.event_id = " . $event_id . "
          AND EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_days d2 WHERE d2.rsvp_id = r.id)
    ");

    // And an invited wrangler's the same way, from their own claims.
    if(events_guest_tables_exist())
    {
        $db->write_query("
            UPDATE " . TABLE_PREFIX . "event_plugin_rsvp_guests g
            SET g.status = IF(EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days d WHERE d.guest_id = g.id AND d.status = 'attending'), 'attending', 'waitlisted')
            WHERE g.event_id = " . $event_id . "
              AND EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days d2 WHERE d2.guest_id = g.id)
        ");
    }

    // Every write to an event's signups ends here, so this is where the boards it is
    // published to with full signups are sent who is going now. Under the same lock as
    // the write, so the revision it is sent with is in the order the writes were.
    if(empty($event['connect_mirror_id']))
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
        events_connect_roster_changed($event);
    }

    return $moves;
}

/**
 * Moves from events_waitlist_moves(), gathered per member.
 *
 * An invited wrangler's moves are gathered under the member who invited them, in
 * 'guests', since that member is who hears about them: a guest has no account to tell.
 *
 * @param array $moves
 * @return array member key => array('uid', 'host', 'promoted' => role => day ids, 'demoted' => role => day ids,
 *               'guests' => guest id => array('name', 'promoted' => role => day ids, 'demoted' => role => day ids))
 */
function events_group_waitlist_moves(array $moves)
{
    $members = array();
    foreach($moves as $move)
    {
        $key = $move['member'];
        if(!isset($members[$key]))
        {
            $members[$key] = array('uid' => (int)$move['uid'], 'host' => $move['host'], 'promoted' => array(), 'demoted' => array(), 'guests' => array());
        }

        $kind = $move['status'] === 'attending' ? 'promoted' : 'demoted';
        if(!empty($move['guest_id']))
        {
            $guest_id = (int)$move['guest_id'];
            if(!isset($members[$key]['guests'][$guest_id]))
            {
                $members[$key]['guests'][$guest_id] = array('name' => (string)$move['name'], 'promoted' => array(), 'demoted' => array());
            }
            $members[$key]['guests'][$guest_id][$kind][$move['role']][] = (int)$move['day_id'];
            continue;
        }

        $members[$key][$kind][$move['role']][] = (int)$move['day_id'];
    }

    return $members;
}

/**
 * Every place one kind of move took from or gave to a member and their invited wranglers.
 *
 * @param array $member One entry from events_group_waitlist_moves()
 * @param string $kind 'promoted' or 'demoted'
 * @return array list of array('guest' => name, '' for the member's own, 'role', 'day_ids')
 */
function events_grouped_move_places(array $member, $kind)
{
    $places = array();
    foreach($member[$kind] as $role => $day_ids)
    {
        $places[] = array('guest' => '', 'role' => $role, 'day_ids' => $day_ids);
    }

    foreach(isset($member['guests']) ? $member['guests'] : array() as $guest)
    {
        foreach($guest[$kind] as $role => $day_ids)
        {
            $places[] = array('guest' => $guest['name'], 'role' => $role, 'day_ids' => $day_ids);
        }
    }

    return $places;
}

/**
 * PM each member the waitlist moved: given a place, or moved to the waitlist.
 *
 * Sent after the lock is released, like the day-change PMs, and one per member, because
 * MyBB refuses a whole multi-recipient PM over a single recipient who cannot receive it.
 * It comes from whoever made the change, so a reply reaches somebody who can answer it;
 * when that was a member changing their own signup - a dropout freeing a place - it
 * comes from the event's coordinator instead, since a PM from the member who pulled out
 * would be a strange way to hear you have a place.
 *
 * @param int $event_id
 * @param array $moves From events_rebalance_waitlist()
 * @param int|null $from_uid null to send from the event's coordinator
 * @param int $skip_uid A member not to PM - the one whose own save it was
 * @return void
 */
function events_send_waitlist_pms($event_id, array $moves, $from_uid = null, $skip_uid = 0)
{
    global $mybb;

    if(empty($moves))
    {
        return;
    }

    require_once MYBB_ROOT . "inc/datahandlers/pm.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";

    $event = events_get_event($event_id);
    if(!$event)
    {
        return;
    }

    if($from_uid === null)
    {
        $from_uid = (int)$event['gec_user_id'];
    }

    // A sender who has since been deleted sends as the board (uid 0). MyBB lands there
    // too, but only after reading fields off a user it could not find.
    if($from_uid && !get_user($from_uid))
    {
        $from_uid = 0;
    }

    $day_labels = array();
    foreach(events_get_event_days($event_id) as $day)
    {
        $day_labels[(int)$day['id']] = events_day_label($day);
    }

    $title = events_escape_bbcode($event['title']);

    $skip = $skip_uid ? events_member_key_of($skip_uid) : '';

    foreach(events_group_waitlist_moves($moves) as $key => $member)
    {
        $uid = $member['uid'];
        if($key === $skip || ($member['host'] === '' && $uid === (int)$from_uid))
        {
            continue;
        }

        // A member of another board is told by their own board, which knows how to reach
        // them (events_connect_signups.php).
        if($member['host'] !== '')
        {
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
            events_connect_notice_moves($event, $member, $day_labels);
            continue;
        }

        // Asked as the recipient: whoever saved may read threads in a forum they cannot.
        $url = $mybb->settings['bburl'] . '/' . events_event_url($event, $uid);

        foreach(array('promoted', 'demoted') as $kind)
        {
            $moved_places = events_grouped_move_places($member, $kind);
            if(empty($moved_places))
            {
                continue;
            }

            // Their invited wranglers are named on their own lines, by the name the member
            // gave them. Escaped, since the member typed it.
            $places = '';
            $own = false;
            foreach($moved_places as $place)
            {
                $role_label = ($place['guest'] !== '' ? events_escape_bbcode($place['guest']) . " (your guest) - " : "") . events_role_verb($place['role']);
                $own = $own || $place['guest'] === '';
                foreach($place['day_ids'] as $day_id)
                {
                    $places .= "[*]" . $role_label . (isset($day_labels[$day_id]) ? " - " . $day_labels[$day_id] : "") . "\n";
                }
            }

            if($kind === 'promoted' && !$own)
            {
                $subject = "Your guest has a place: " . $event['title'];
                $message = "A place has opened up at [b]" . $title . "[/b], and your invited wrangler has been moved off the waitlist. Now confirmed:\n"
                    . "[list]\n" . $places . "[/list]\n"
                    . "If they can no longer make it, please update your signup so the next person on the waitlist gets the place: "
                    . "[url=" . $url . "]" . $title . "[/url]";
            }
            elseif($kind === 'promoted')
            {
                $subject = "You have a place: " . $event['title'];
                $message = "A place has opened up at [b]" . $title . "[/b], and you have been moved off the waitlist. You are now confirmed for:\n"
                    . "[list]\n" . $places . "[/list]\n"
                    . "If you can no longer make it, please update your signup so the next person on the waitlist gets the place: "
                    . "[url=" . $url . "]" . $title . "[/url]";
            }
            else
            {
                $subject = "Moved to the waitlist: " . $event['title'];
                $message = "The number of places at [b]" . $title . "[/b] has been reduced, and " . ($own ? "you have" : "your invited wrangler has") . " been moved to the waitlist for:\n"
                    . "[list]\n" . $places . "[/list]\n"
                    . "You keep your place in the queue, ahead of anybody who signed up after you, and will be given a place back automatically as soon as one opens up. "
                    . "[url=" . $url . "]" . $title . "[/url]";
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
                'fromid'    => (int)$from_uid,
                'toid'      => array($uid),
                'ipaddress' => my_inet_pton(get_ip()),
                'options'   => array('savecopy' => 0),
            ));

            // An undeliverable PM does not undo the move: the place has already changed hands.
            if($pmhandler->validate_pm())
            {
                $pmhandler->insert_pm();
            }
        }
    }
}

/**
 * Why this member cannot be sent a PM from $from_uid, or '' when they can.
 *
 * Asked by the plugin rather than left to MyBB, because the PM handler waves every one of
 * these through for a sender whose group can override PM settings - which an
 * administrator's normally can - and a member who has turned PMs off has asked not to get
 * them, whoever from. The checks are MyBB's own, in the order it makes them. Anything
 * that PMs a member on somebody's behalf, rather than as a notice from the plugin, asks
 * this first: the Reports tab's nudge and a coordinator removing a signup.
 *
 * @param array $user The recipient's users row
 * @param int $from_uid
 * @return string Unescaped
 */
function events_pm_block_reason(array $user, $from_uid)
{
    global $mybb;

    $name = $user['username'];

    if(empty($mybb->settings['enablepms']))
    {
        return "Private messaging is turned off on this board.";
    }

    if(empty($user['receivepms']))
    {
        return $name . " has turned off private messages.";
    }

    $permissions = user_permissions((int)$user['uid']);
    if(empty($permissions['canusepms']))
    {
        return $name . "'s user group cannot use private messages.";
    }

    $from = ',' . (int)$from_uid . ',';

    if(!empty($user['ignorelist']) && strpos(',' . $user['ignorelist'] . ',', $from) !== false)
    {
        return $name . " has you on their ignore list.";
    }

    // MyBB reads an empty buddy list as nobody to restrict to, and so does this.
    if(!empty($mybb->settings['allowbuddyonly']) && !empty($user['receivefrombuddy'])
        && !empty($user['buddylist']) && strpos(',' . $user['buddylist'] . ',', $from) === false)
    {
        return $name . " only accepts private messages from their buddies.";
    }

    return '';
}

/**
 * A PM from the current user to one member, validated and ready for insert_pm(), or null
 * with $errors filled with MyBB's reasons for refusing it.
 *
 * Validated apart from sending so that a caller can refuse to act until it knows the PM
 * will go - a signup removed with a message the board then will not deliver is a member
 * dropped without being told why.
 *
 * @param array $user The recipient's users row
 * @param string $subject
 * @param string $message
 * @param array $errors
 * @return PMDataHandler|null
 */
function events_member_pm(array $user, $subject, $message, array &$errors)
{
    global $mybb;

    require_once MYBB_ROOT . "inc/datahandlers/pm.php";

    $pmhandler = new PMDataHandler();
    $pmhandler->set_data(array(
        'subject'   => $subject,
        'message'   => $message,
        'fromid'    => (int)$mybb->user['uid'],
        'toid'      => array((int)$user['uid']),
        'ipaddress' => my_inet_pton(get_ip()),
        // A copy in the sender's Sent Items, so there is a record of what was said.
        'options'   => array('savecopy' => 1),
    ));

    if(!$pmhandler->validate_pm())
    {
        foreach($pmhandler->get_friendly_errors() as $error)
        {
            $errors[] = $error;
        }
        return null;
    }

    return $pmhandler;
}

/**
 * Remove everything the plugin holds against members who no longer exist.
 *
 * A signup left behind by a deleted member is on no attendance list - those join the
 * users table - but it is still counted, so an event reads as having more attendees
 * than it lists and a capped one fills up with nobody. Worse, it keeps them on the
 * troop-report reminder, which is one PM to every attendee, and MyBB refuses the whole
 * PM over a recipient who does not exist - so one deleted member silenced the reminder
 * for everybody else on that event, every night, for good.
 *
 * Events and troop reports they created are kept: those belong to the garrison.
 *
 * A deleted member is a dropout like any other, so the places they held go to whoever
 * is next on each waitlist, and those members are told.
 *
 * @param int[] $user_ids
 * @return void
 */
function events_delete_member_data(array $user_ids)
{
    global $db;

    $user_ids = array_filter(array_map('intval', $user_ids));
    if(empty($user_ids))
    {
        return;
    }

    $uids = implode(',', $user_ids);

    $rsvp_ids = array();
    $event_ids = array();
    $held = array();
    $query = $db->simple_select("event_plugin_rsvps", "id, event_id, user_id", "source_host = '' AND user_id IN (" . $uids . ")");
    while($row = $db->fetch_array($query))
    {
        $rsvp_ids[] = (int)$row['id'];
        $event_ids[(int)$row['event_id']] = true;
        $held[(int)$row['event_id']][(int)$row['user_id']] = true;
    }

    // A signup to another board's event with full signups is a signup there too, so that
    // board is told to take it off its list (events_connect_signups.php).
    foreach($held as $event_id => $members)
    {
        $event = events_get_event($event_id);
        // Not one that has happened: they trooped it, and the board that ran it counts
        // their attendance from that signup.
        if($event && !empty($event['connect_mirror_id']) && !events_has_ended($event))
        {
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
            if(events_connect_is_full_mirror($event))
            {
                foreach(array_keys($members) as $uid)
                {
                    events_connect_queue_withdrawal($event, $uid);
                }
            }
        }
    }

    if(!empty($rsvp_ids))
    {
        $in = implode(',', $rsvp_ids);
        $db->delete_query("event_plugin_rsvp_days", "rsvp_id IN (" . $in . ")");
        $db->delete_query("event_plugin_rsvp_costumes", "rsvp_id IN (" . $in . ")");
        $db->delete_query("event_plugin_rsvps", "id IN (" . $in . ")");
    }

    // The wranglers they invited go with them, and free their places the same way.
    events_delete_guests_where("user_id IN (" . $uids . ")");

    foreach(array_keys($event_ids) as $event_id)
    {
        $lock = events_signup_lock($event_id);
        $locked = events_acquire_lock($lock);
        $moves = events_rebalance_waitlist($event_id);
        if($locked)
        {
            events_release_lock($lock);
        }

        events_send_waitlist_pms($event_id, $moves);
    }

    $db->delete_query("event_plugin_event_exclusions", "user_id IN (" . $uids . ")");
    $db->delete_query("event_plugin_user_prefs", "user_id IN (" . $uids . ")");

    // The feed already refuses a token whose member is gone; dropping it as well means a
    // credential is never left in the table with nobody able to revoke it.
    if($db->table_exists("event_plugin_feed_tokens"))
    {
        $db->delete_query("event_plugin_feed_tokens", "user_id IN (" . $uids . ")");
    }

    if($db->table_exists("event_plugin_connect_mirror_members"))
    {
        $db->delete_query("event_plugin_connect_mirror_members", "user_id IN (" . $uids . ")");
    }

    // Their troop attendance stays. It is the record of troops that happened, and the
    // event, region and costume reports would all shrink retrospectively without it; the
    // reports name a member who is gone as a deleted user.
}

/**
 * Read one of the mapped custom profile fields for a user.
 *
 * @param int $user_id
 * @param string $field_name One of costume, legion_id, wwcc, mobile, emergency_contact
 * @return string
 */
function events_get_user_field($user_id, $field_name)
{
    global $db;

    $field_id = (int)events_get_setting($field_name . '_field');
    if(!$field_id)
    {
        return '';
    }

    $row = $db->fetch_array($db->simple_select("userfields", "fid" . $field_id, "ufid = " . (int)$user_id));

    return $row && isset($row['fid' . $field_id]) ? (string)$row['fid' . $field_id] : '';
}

/**
 * Split a costume profile field into individual costumes.
 *
 * MyBB stores multiselect/checkbox fields newline separated; free-text fields are
 * conventionally comma separated here, so both are accepted.
 *
 * @param string $raw
 * @return array
 */
function events_parse_costumes($raw)
{
    if($raw === null || trim($raw) === '')
    {
        return array();
    }

    $parts = preg_split('/[\r\n,]+/', $raw);
    $parts = array_map('trim', $parts);
    $parts = array_filter($parts, 'strlen');

    return array_values(array_unique($parts));
}

/**
 * The costumes a user has selected on their profile.
 *
 * @param int $user_id
 * @return array
 */
function events_get_user_costumes($user_id)
{
    return events_parse_costumes(events_get_user_field($user_id, 'costume'));
}

/**
 * Which prerequisite profile fields is the user missing for this event?
 *
 * Wranglers are not required to be full members, so they are never asked for a Legion ID.
 * They are still asked for the details a coordinator needs on the day - a preferred name
 * and the two contact numbers - because a wrangler is on the attendance sheet and has to
 * be greeted and reached like anybody else on it.
 *
 * A signup can hold both roles at once (trooping one day, wrangling the next), so the
 * role argument is a set: the Legion ID is asked for as soon as one day is being trooped.
 *
 * @param int|array $event
 * @param int|null $user_id
 * @param string|array $roles One role, or the set of roles the signup holds
 * @return array field key => true
 */
function events_check_prerequisites($event, $user_id = null, $roles = 'trooper')
{
    if(!is_array($event))
    {
        $event = events_get_event($event);
    }

    $user = events_get_user($user_id);
    if(!$event || empty($user['uid']))
    {
        return array();
    }

    $missing = array();
    foreach(events_required_prerequisites($event, $roles) as $field)
    {
        if(trim(events_get_user_field($user['uid'], $field)) === '')
        {
            $missing[$field] = true;
        }
    }

    return $missing;
}

/**
 * The profile fields an event asks of somebody signing up to it in these roles - of a
 * member of this board, from their profile, and of a member of another board, from what
 * their board sends with the signup (events_connect_signups.php).
 *
 * @param array $event
 * @param string|array $roles
 * @return array Field names, in the order they are asked for
 */
function events_required_prerequisites(array $event, $roles)
{
    // An empty set is a signup with no days on it yet, not a trooper: filter the blanks
    // out before normalising, or events_rsvp_role() would turn '' into 'trooper'.
    $roles = array_map('events_rsvp_role', array_filter((array)$roles, 'strlen'));

    // Asked of a wrangler as well as a trooper: the username on the sheet is a forum
    // handle, and a coordinator calling the roll at a staging area needs the name the
    // person actually answers to.
    //
    // A social event keeps only that. Nobody is on duty at one, so there is nobody who
    // has to be reached on the day or whose next of kin a coordinator is answerable for.
    $required = events_is_social($event) ? array('preferred_name') : array('preferred_name', 'mobile', 'emergency_contact');
    if(in_array('trooper', $roles, true))
    {
        // Costumes belong here for the same reason the Legion ID does: they are asked of
        // a trooper and not of a wrangler, who turns out uncostumed. Asking in this step
        // is what keeps a member with an empty costume field inside the wizard - before,
        // the costumes step could only send them to the User CP to fill the field in and
        // start the signup again.
        array_unshift($required, 'legion_id', 'costume');
    }

    if(events_event_requires_wwcc($event))
    {
        $required[] = 'wwcc';
    }

    // A field that has not been mapped to a profile field cannot be required.
    $mapped = array();
    foreach($required as $field)
    {
        if(events_get_setting($field . '_field'))
        {
            $mapped[] = $field;
        }
    }

    return $mapped;
}

/**
 * The missing prerequisites the prerequisites step asks for this time round.
 *
 * Costumes wait until everything else is in: a Legion ID entered on the step is looked up
 * in the 501st Legion API (events_sync_user_costumes()), which normally fills the costume
 * field, so a member is only asked to type costumes in when that came up empty. The step
 * is then shown again with the costume field alone.
 *
 * @param array $missing field key => true, from events_check_prerequisites()
 * @return array field key => true
 */
function events_prerequisites_to_ask(array $missing)
{
    if(isset($missing['costume']) && count($missing) > 1)
    {
        unset($missing['costume']);
    }

    return $missing;
}

/**
 * Write prerequisite values back to the user's custom profile fields.
 *
 * @param int $user_id
 * @param array $values field key => value
 * @return void
 */
function events_save_user_fields($user_id, array $values)
{
    global $db;

    $update = array();
    foreach($values as $field => $value)
    {
        $field_id = (int)events_get_setting($field . '_field');
        if(!$field_id)
        {
            continue;
        }
        $update['fid' . $field_id] = $db->escape_string($value);
    }

    if(empty($update))
    {
        return;
    }

    $user_id = (int)$user_id;
    if($db->num_rows($db->simple_select("userfields", "ufid", "ufid = " . $user_id)) > 0)
    {
        $db->update_query("userfields", $update, "ufid = " . $user_id);
    }
    else
    {
        $update['ufid'] = $user_id;

        // A member with no userfields row at all - the account the MyBB installer creates
        // has none, and neither does anything imported around the datahandler - needs an
        // INSERT rather than an UPDATE, and a partial one will not do. MyBB declares each
        // fid column TEXT NOT NULL with no default, so under STRICT_TRANS_TABLES MySQL
        // refuses to fill in the columns this insert does not name and the signup dies
        // with "Field 'fid1' doesn't have a default value" - after the prerequisites step,
        // which is the point the member has just filled that form in. So name every field
        // the table has, blank for the ones this call carries no value for.
        foreach($db->show_fields_from("userfields") as $column)
        {
            if(preg_match('/^fid\d+$/', $column['Field']) && !isset($update[$column['Field']]))
            {
                $update[$column['Field']] = '';
            }
        }

        $db->insert_query("userfields", $update);
    }
}

/**
 * Label shown for each prerequisite on the RSVP prerequisites form.
 *
 * @return array
 */
function events_prerequisite_labels()
{
    // 'multiline' picks the control: costumes are a list rather than a value, so the field
    // is a textarea, matching the profile field they are saved to. The labels are HTML;
    // the check's name is the one an admin typed.
    return array(
        'legion_id'             => array('label' => 'Legion ID', 'hint' => 'Your 501st legion ID, e.g. if you are TK-12345 then type "12345" here.'),
        'costume'           => array('label' => 'Approved Costumes', 'hint' => 'One per line. These are saved to your profile, and you pick from them on the next step.', 'multiline' => true),
        'preferred_name'    => array('label' => 'Preferred Name', 'hint' => 'What the coordinator should call you on the day. A first name is fine.'),
        'wwcc'              => array('label' => htmlspecialchars_uni(events_wwcc_name()) . ' Number', 'hint' => 'Required for this event.'),
        'mobile'            => array('label' => 'Mobile Number', 'hint' => 'So the coordinator can reach you on the day.'),
        'emergency_contact' => array('label' => 'Emergency Contact', 'hint' => 'Name and number of someone to call in an emergency.'),
    );
}

/**
 * Load the attendee list for an event, including the data the attendance sheet and
 * troop report need.
 *
 * Confirmed places by default, which is what the troop report and the attendance list
 * mean by "attendees". Asked for the waitlist, it returns the people waiting instead, in
 * the order they are waiting - by their earliest waitlisted day, or by the one day asked
 * about - since that is the order a point of contact calls them in on the day.
 *
 * Either way a signup's days are only the ones with that status: somebody confirmed for
 * Saturday and waiting for Sunday is an attendee on Saturday and on the waitlist on
 * Sunday, and nowhere else.
 *
 * @param int $event_id
 * @param array $filters costume (string), day (int event_day_id), role (string), status (attending|waitlisted)
 * @return array
 */
function events_get_attendees($event_id, array $filters = array())
{
    global $db;

    $event_id = (int)$event_id;
    $status = (isset($filters['status']) && $filters['status'] === 'waitlisted') ? 'waitlisted' : 'attending';
    $day_id = !empty($filters['day']) ? (int)$filters['day'] : 0;

    $claims = "SELECT rsvp_id FROM " . TABLE_PREFIX . "event_plugin_rsvp_days WHERE status = '" . $status . "'"
        . ($day_id ? " AND event_day_id = " . $day_id : "");

    if($day_id)
    {
        $where = "r.event_id = " . $event_id . " AND r.id IN (" . $claims . ")";
    }
    else
    {
        // A signup with no day claims - every signup to an event with no days - carries
        // its status on the row itself.
        $where = "r.event_id = " . $event_id . " AND (r.id IN (" . $claims . ")"
            . " OR (r.status = '" . $status . "' AND NOT EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_days nd WHERE nd.rsvp_id = r.id)))";
    }

    if(!empty($filters['role']))
    {
        $where .= " AND r.role = '" . $db->escape_string(events_rsvp_role($filters['role'])) . "'";
    }

    if(!empty($filters['costume']))
    {
        $where .= " AND r.id IN (SELECT rsvp_id FROM " . TABLE_PREFIX . "event_plugin_rsvp_costumes WHERE costume LIKE '%" . $db->escape_string($filters['costume']) . "%')";
    }

    $queued_at = "COALESCE((SELECT MIN(q.claimed_at) FROM " . TABLE_PREFIX . "event_plugin_rsvp_days q"
        . " WHERE q.rsvp_id = r.id AND q.status = '" . $status . "'" . ($day_id ? " AND q.event_day_id = " . $day_id : "") . "), r.rsvp_date)";
    // Ties within the second go by the claim, as the queue itself does (events_signup_queues()).
    $queued_id = "(SELECT MIN(q.id) FROM " . TABLE_PREFIX . "event_plugin_rsvp_days q"
        . " WHERE q.rsvp_id = r.id AND q.status = '" . $status . "'" . ($day_id ? " AND q.event_day_id = " . $day_id : "") . ")";
    $order = $status === 'waitlisted' ? "queued_at ASC, " . $queued_id . " ASC, r.id ASC" : "COALESCE(u.username, cm.username) ASC";

    // A member of this board is a user here; a member of another board who signed up
    // through Garrison Connect is what that board told this one about them. A signup that
    // is neither - a member since deleted - is left off, as it always was.
    $query = $db->query("
        SELECT r.id, r.user_id, r.source_host, r.role, r.rsvp_date, {$queued_at} AS queued_at,
               u.username, u.usergroup, u.additionalgroups, uf.*,
               cm.source_uid AS cm_uid, cm.username AS cm_username, cm.unit_name AS cm_unit_name,
               cm.preferred_name AS cm_preferred_name, cm.legion_id AS cm_legion_id, cm.mobile AS cm_mobile,
               cm.emergency_contact AS cm_emergency_contact, cm.wwcc AS cm_wwcc
        FROM " . TABLE_PREFIX . "event_plugin_rsvps r
        LEFT JOIN " . TABLE_PREFIX . "users u ON r.source_host = '' AND r.user_id = u.uid
        LEFT JOIN " . TABLE_PREFIX . "userfields uf ON r.source_host = '' AND u.uid = uf.ufid
        LEFT JOIN " . TABLE_PREFIX . "event_plugin_connect_members cm ON r.source_host != '' AND cm.source_host = r.source_host AND cm.source_uid = r.user_id
        WHERE {$where} AND (u.uid IS NOT NULL OR cm.source_uid IS NOT NULL)
        ORDER BY {$order}
    ");

    $rows = array();
    while($row = $db->fetch_array($query))
    {
        $rows[(int)$row['id']] = $row;
    }

    if(empty($rows))
    {
        return array();
    }

    // Costumes and days for the whole list in one query each, rather than two per
    // attendee: the event card asks for four lists on every view.
    $rsvp_ids = implode(',', array_keys($rows));

    $costumes = array();
    $costume_query = $db->simple_select("event_plugin_rsvp_costumes", "rsvp_id, costume", "rsvp_id IN (" . $rsvp_ids . ")");
    while($costume = $db->fetch_array($costume_query))
    {
        $costumes[(int)$costume['rsvp_id']][] = $costume['costume'];
    }

    $days = array();
    $day_query = $db->query("
        SELECT rd.rsvp_id, ed.id, ed.date, ed.start_time, ed.end_time
        FROM " . TABLE_PREFIX . "event_plugin_rsvp_days rd
        INNER JOIN " . TABLE_PREFIX . "event_plugin_event_days ed ON rd.event_day_id = ed.id
        WHERE rd.rsvp_id IN (" . $rsvp_ids . ") AND rd.status = '" . $status . "'
        ORDER BY ed.date ASC
    ");
    while($day = $db->fetch_array($day_query))
    {
        $rsvp_id = (int)$day['rsvp_id'];
        unset($day['rsvp_id']);
        $days[$rsvp_id][] = $day;
    }

    // The profile fields come off the userfields row already joined above; which column
    // holds each is a setting, and a field left unmapped reads as blank.
    $field_columns = array();
    foreach(array('preferred_name', 'legion_id', 'mobile', 'emergency_contact', 'wwcc') as $field)
    {
        $field_id = (int)events_get_setting($field . '_field');
        $field_columns[$field] = $field_id ? 'fid' . $field_id : null;
    }

    $attendees = array();
    foreach($rows as $rsvp_id => $row)
    {
        $remote = $row['source_host'] !== '';
        $username = $remote ? (string)$row['cm_username'] : (string)$row['username'];
        $unit = $remote ? (string)$row['cm_unit_name'] : '';

        $attendee = array(
            'rsvp_id'           => $rsvp_id,
            'uid'               => (int)$row['user_id'],
            // Which board the member is on, '' for this one, and the two as one key: the
            // uid alone does not say who somebody is (events_member_key()).
            'host'              => $row['source_host'],
            'member'            => events_member_key($row['source_host'], $row['user_id']),
            'is_connect'        => $remote,
            'unit'              => $unit,
            'role'              => $row['role'],
            'username'          => $username,
            // How they are named on this board: their own name for a member here, their
            // garrison's name first for a member of another ("Redback Garrison: casey").
            'display_name'      => $remote ? $unit . ': ' . $username : $username,
            'usergroup'         => $remote ? 0 : (int)$row['usergroup'],
            'additionalgroups'  => $remote ? '' : $row['additionalgroups'],
            'rsvp_date'         => $row['rsvp_date'],
            'queued_at'         => $row['queued_at'],
            'status'            => $status,
            'costumes'          => isset($costumes[$rsvp_id]) ? $costumes[$rsvp_id] : array(),
            'days'              => isset($days[$rsvp_id]) ? $days[$rsvp_id] : array(),
        );

        foreach($field_columns as $field => $column)
        {
            if($remote)
            {
                $attendee[$field] = (string)$row['cm_' . $field];
            }
            else
            {
                $attendee[$field] = ($column !== null && isset($row[$column])) ? (string)$row[$column] : '';
            }
        }

        $attendees[] = $attendee;
    }

    return $attendees;
}

/**
 * An event's invited wranglers, as rows shaped like events_get_attendees()'s, so a list of
 * people can show them beside everybody else.
 *
 * Kept apart from events_get_attendees() on purpose: that list is what the troop report
 * counts and the attendance recount reads, and a guest is nobody either of them can
 * credit. Each row is the guest's own name, with is_guest set and the member who invited
 * them as host_name. A guest has no account, so the contact details are that member's;
 * the working with children check is the guest's own.
 *
 * @param int $event_id
 * @param array $filters As events_get_attendees(): day, role, costume, status
 * @return array
 */
function events_get_guests($event_id, array $filters = array())
{
    global $db;

    // Nobody invited is in costume, or anything but a wrangler.
    if(!events_guest_tables_exist() || !empty($filters['costume'])
        || (!empty($filters['role']) && events_rsvp_role($filters['role']) !== 'wrangler'))
    {
        return array();
    }

    $event_id = (int)$event_id;
    $status = (isset($filters['status']) && $filters['status'] === 'waitlisted') ? 'waitlisted' : 'attending';
    $day_id = !empty($filters['day']) ? (int)$filters['day'] : 0;

    $claims = "SELECT guest_id FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days WHERE status = '" . $status . "'"
        . ($day_id ? " AND event_day_id = " . $day_id : "");
    $where = $day_id
        ? "g.event_id = " . $event_id . " AND g.id IN (" . $claims . ")"
        : "g.event_id = " . $event_id . " AND (g.id IN (" . $claims . ")"
            . " OR (g.status = '" . $status . "' AND NOT EXISTS (SELECT 1 FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days nd WHERE nd.guest_id = g.id)))";

    $queued_at = "COALESCE((SELECT MIN(q.claimed_at) FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days q"
        . " WHERE q.guest_id = g.id AND q.status = '" . $status . "'" . ($day_id ? " AND q.event_day_id = " . $day_id : "") . "), g.claimed_at)";
    $order = $status === 'waitlisted' ? "queued_at ASC, g.id ASC" : "g.name ASC, g.id ASC";

    $query = $db->query("
        SELECT g.id, g.user_id, g.name, g.wwcc, g.claimed_at, {$queued_at} AS queued_at, u.username, uf.*,
            (SELECT MAX(hr.id) FROM " . TABLE_PREFIX . "event_plugin_rsvps hr
             WHERE hr.event_id = g.event_id AND hr.source_host = '' AND hr.user_id = g.user_id) AS host_rsvp_id
        FROM " . TABLE_PREFIX . "event_plugin_rsvp_guests g
        LEFT JOIN " . TABLE_PREFIX . "users u ON u.uid = g.user_id
        LEFT JOIN " . TABLE_PREFIX . "userfields uf ON uf.ufid = g.user_id
        WHERE {$where}
        ORDER BY {$order}
    ");

    $rows = array();
    while($row = $db->fetch_array($query))
    {
        $rows[(int)$row['id']] = $row;
    }

    if(empty($rows))
    {
        return array();
    }

    $days = array();
    $day_query = $db->query("
        SELECT gd.guest_id, ed.id, ed.date, ed.start_time, ed.end_time
        FROM " . TABLE_PREFIX . "event_plugin_rsvp_guest_days gd
        INNER JOIN " . TABLE_PREFIX . "event_plugin_event_days ed ON gd.event_day_id = ed.id
        WHERE gd.guest_id IN (" . implode(',', array_keys($rows)) . ") AND gd.status = '" . $status . "'
        ORDER BY ed.date ASC
    ");
    while($day = $db->fetch_array($day_query))
    {
        $guest_id = (int)$day['guest_id'];
        unset($day['guest_id']);
        $days[$guest_id][] = $day;
    }

    $contact_columns = array();
    foreach(array('mobile', 'emergency_contact') as $field)
    {
        $field_id = (int)events_get_setting($field . '_field');
        $contact_columns[$field] = $field_id ? 'fid' . $field_id : null;
    }

    $guests = array();
    foreach($rows as $guest_id => $row)
    {
        $guest = array(
            'rsvp_id'          => 0,
            'guest_id'         => $guest_id,
            'is_guest'         => true,
            'uid'              => (int)$row['user_id'],
            'host'             => '',
            'member'           => 'guest:' . $guest_id,
            'host_member'      => events_member_key('', $row['user_id']),
            'host_name'        => (string)$row['username'],
            'host_rsvp_id'     => (int)$row['host_rsvp_id'],
            'is_connect'       => false,
            'unit'             => '',
            'role'             => 'wrangler',
            'username'         => $row['name'],
            'display_name'     => $row['name'],
            'usergroup'        => 0,
            'additionalgroups' => '',
            'rsvp_date'        => $row['claimed_at'],
            'queued_at'        => $row['queued_at'],
            'status'           => $status,
            'costumes'         => array(),
            'days'             => isset($days[$guest_id]) ? $days[$guest_id] : array(),
            'preferred_name'   => $row['name'],
            'legion_id'        => '',
            'wwcc'             => (string)$row['wwcc'],
        );

        foreach($contact_columns as $field => $column)
        {
            $guest[$field] = ($column !== null && isset($row[$column])) ? (string)$row[$column] : '';
        }

        $guests[] = $guest;
    }

    return $guests;
}

/**
 * usort() comparator putting waitlisted rows - from events_get_attendees() and
 * events_get_guests(), fetched apart - back into the order of the queue they wait in:
 * by when they joined it, and within one second each guest behind the member who invited
 * them, as events_signup_queues() has them. Rows carry signup ids rather than claim ids,
 * which within one second are in the same order.
 *
 * @param array $a
 * @param array $b
 * @return int
 */
function events_compare_queue_order(array $a, array $b)
{
    $compared = strcmp($a['queued_at'], $b['queued_at']);
    if($compared !== 0)
    {
        return $compared;
    }

    $a_guest = !empty($a['is_guest']);
    $b_guest = !empty($b['is_guest']);
    $a_at = $a_guest ? ($a['host_rsvp_id'] ? $a['host_rsvp_id'] : PHP_INT_MAX) : $a['rsvp_id'];
    $b_at = $b_guest ? ($b['host_rsvp_id'] ? $b['host_rsvp_id'] : PHP_INT_MAX) : $b['rsvp_id'];
    if($a_at !== $b_at)
    {
        return $a_at < $b_at ? -1 : 1;
    }

    if($a_guest !== $b_guest)
    {
        return $a_guest ? 1 : -1;
    }

    return $a_guest ? $a['guest_id'] - $b['guest_id'] : $a['rsvp_id'] - $b['rsvp_id'];
}

/**
 * usort() comparator putting attendees in the order a roll is called: by the name the
 * person answers to, with their username standing in when they have not given one and
 * breaking ties when two of them go by the same thing.
 *
 * Case-insensitive, because the field is free text and a member who typed their name in
 * lower case should not sort into a block of their own below everybody else.
 *
 * @param array $a
 * @param array $b
 * @return int
 */
function events_compare_by_preferred_name(array $a, array $b)
{
    $a_name = trim($a['preferred_name']) !== '' ? $a['preferred_name'] : $a['username'];
    $b_name = trim($b['preferred_name']) !== '' ? $b['preferred_name'] : $b['username'];

    $compared = strcasecmp($a_name, $b_name);

    return $compared !== 0 ? $compared : strcasecmp($a['username'], $b['username']);
}

/**
 * Format a stored datetime for display using the board's configured formats.
 *
 * @param string $date
 * @param string|null $format
 * @return string
 */
function events_format_date($date, $format = null)
{
    global $mybb;

    if(empty($date) || $date === '0000-00-00 00:00:00')
    {
        return '';
    }

    if($format === null)
    {
        $format = $mybb->settings['dateformat'] . " " . $mybb->settings['timeformat'];
    }

    return events_date($format, events_strtotime($date));
}

/**
 * Format an event's dates for the listing column.
 *
 * A one-day event is a date and the hours it runs - "Oct 26 - 9AM to 5PM". A multi-day one
 * is the span of dates instead - "Oct 26 - Oct 28" - because the hours differ from day to
 * day and one pair of them would misreport the rest; the per-day times are on the event's
 * own page, which is where somebody reading them is going anyway.
 *
 * The year is added to either form once the date falls outside the current one, so
 * "Oct 26 2027 - 9AM to 5PM" - see events_format_date_day().
 *
 * With no end date the start alone is written, which is what every caller got before the
 * span existed.
 *
 * @param string $date
 * @param string|null $end_date
 * @return string
 */
function events_format_list_date($date, $end_date = null)
{
    if(empty($date) || $date === '0000-00-00 00:00:00')
    {
        return '';
    }

    $timestamp = events_strtotime($date);

    if($timestamp === false)
    {
        return '';
    }

    $end = empty($end_date) || $end_date === '0000-00-00 00:00:00'
        ? false
        : events_strtotime($end_date);

    if($end !== false && events_date('Y-m-d', $end) !== events_date('Y-m-d', $timestamp))
    {
        return events_format_date_day($timestamp) . ' - ' . events_format_date_day($end);
    }

    $time = events_format_list_time($timestamp);

    // An end that lands on the same minute as the start says nothing, so it is left off
    // rather than written as "9AM to 9AM".
    if($end !== false && $end > $timestamp)
    {
        $time .= ' to ' . events_format_list_time($end);
    }

    return events_format_date_day($timestamp) . ' - ' . $time;
}

/**
 * The clock half of the listing's date: "9AM", or "9:30AM" when there are minutes to say.
 *
 * @param int $timestamp
 * @return string
 */
function events_format_list_time($timestamp)
{
    return events_date((int)events_date('i', $timestamp) === 0 ? 'gA' : 'g:iA', $timestamp);
}

/**
 * The date half the dense formats share: month and day, with the year added only when
 * the date does not fall in the current one.
 *
 * A schedule that is almost all this year reads better without the year repeated down
 * every row, and a date in another year has to say which.
 *
 * @param int $timestamp
 * @return string
 */
function events_format_date_day($timestamp)
{
    $day = events_date('M j', $timestamp);

    if(events_date('Y', $timestamp) !== events_date('Y', TIME_NOW))
    {
        $day .= ' ' . events_date('Y', $timestamp);
    }

    return $day;
}

/**
 * "Friday, Oct 2 at 06:00 PM" - a stored datetime written out in full for the event card,
 * with the year added as events_format_date_day() adds it and the time in the board's
 * own time format.
 *
 * @param string $date
 * @return string
 */
function events_format_long_date($date)
{
    global $mybb;

    if(empty($date) || $date === '0000-00-00 00:00:00')
    {
        return '';
    }

    $timestamp = events_strtotime($date);

    if($timestamp === false)
    {
        return '';
    }

    return events_date('l', $timestamp) . ', ' . events_format_date_day($timestamp)
        . ' at ' . events_date($mybb->settings['timeformat'], $timestamp);
}

/**
 * An arrival time as stored ('H:i:s'), or '' when it says nothing the start does not.
 *
 * Blank is arriving at the start, and so is an arrival at the start itself, so neither is
 * worth a line of its own. A later one is refused by the forms and dropped on save
 * (events_arrival_time_to_store()), and is ignored here too in case a row predates that.
 *
 * @param mixed $arrival The stored arrival_time: 'H:i:s', NULL or absent
 * @param string $start_time 'H:i:s'
 * @return string
 */
function events_arrival_before($arrival, $start_time)
{
    $arrival = (string)$arrival;

    if(!preg_match('/^\d{2}:\d{2}:\d{2}$/', $arrival) || $arrival >= (string)$start_time)
    {
        return '';
    }

    return $arrival;
}

/**
 * When to arrive for a single-day event, or for the first day of one whose days have not
 * been given arrival times of their own: 'Y-m-d H:i:s' on the start date, or '' when that
 * is the start.
 *
 * @param array $event Event row
 * @return string
 */
function events_event_arrival(array $event)
{
    $start = (string)$event['start_date'];
    $arrival = events_arrival_before(isset($event['arrival_time']) ? $event['arrival_time'] : '', substr($start, 11, 8));

    return $arrival === '' ? '' : substr($start, 0, 10) . ' ' . $arrival;
}

/**
 * When to arrive on one day of a multi-day event: 'H:i:s', or '' when that is its start.
 * A day with no start time starts at midnight, so it can have no earlier arrival.
 *
 * @param array $day event_day row
 * @return string
 */
function events_day_arrival(array $day)
{
    $start = !empty($day['start_time']) ? (string)$day['start_time'] : '00:00:00';

    return events_arrival_before(isset($day['arrival_time']) ? $day['arrival_time'] : '', $start);
}

/**
 * "arrive 08:30" for a day whose arrival is before its start, or '' when there is nothing
 * to add. Lower case, because it follows a day's label.
 *
 * @param array $day event_day row
 * @param string $format The format of the times it sits beside: events_day_label()'s
 *                       H:i by default, the board's time format in the thread
 * @return string
 */
function events_day_arrival_text(array $day, $format = 'H:i')
{
    $arrival = events_day_arrival($day);
    if($arrival === '')
    {
        return '';
    }

    return 'arrive ' . events_date($format, events_strtotime($day['date'] . ' ' . $arrival));
}

/**
 * "Oct 20 at 10am" - a date written to sit inside a sentence.
 *
 * Joined with "at" and set in lower case, where events_format_list_date() writes the
 * same moment as "Oct 20 - 10AM". That one is a table cell: a dash reads as the column's
 * own punctuation and the capitals stay legible when the eye is running down a row of
 * them. This one is prose, and is read as prose.
 *
 * @param string $date
 * @return string empty when the date is missing or unparseable
 */
function events_format_when($date)
{
    if(empty($date) || $date === '0000-00-00 00:00:00')
    {
        return '';
    }

    $timestamp = events_strtotime($date);

    if($timestamp === false)
    {
        return '';
    }

    $time = events_date((int)events_date('i', $timestamp) === 0 ? 'ga' : 'g:ia', $timestamp);

    return events_format_date_day($timestamp) . ' at ' . $time;
}

/**
 * Has the event finished?
 *
 * @param array $event
 * @return bool
 */
function events_has_ended($event)
{
    return !empty($event) && events_in_event_timezone($event, function() use ($event)
    {
        return events_strtotime($event['end_date']) < TIME_NOW;
    });
}

/**
 * The troop report row for an event, if any.
 *
 * @param int $event_id
 * @return array|null
 */
function events_get_troop_report($event_id)
{
    global $db;

    $row = $db->fetch_array($db->simple_select("event_plugin_troop_reports", "*", "event_id = " . (int)$event_id));

    return $row ? $row : null;
}

/**
 * Is this event waiting on its troop report?
 *
 * A live event whose end date has gone by and which has no posted report yet. The three
 * clauses are the same ones events_send_reminders() selects on - the listing says what
 * the weekly PM is about to nag about, and the two must not be able to disagree.
 *
 * Archived and pending events are excluded by the status test on purpose: archiving is
 * how an event is closed out, so an archived event is not outstanding work whatever its
 * report says, and a pending one never happened.
 *
 * A row in event_plugin_troop_reports is *not* a report. events_send_reminders() inserts
 * one for an event that has none at all, purely to record when it last sent a reminder,
 * so the column that says a report exists is posted_at - the same test
 * events_can_create_troop_report() makes.
 *
 * Reads the report state off the event row when the caller has joined it on as
 * report_posted_at, which is what keeps the events listing at one query for the whole
 * page, and falls back to fetching it when they have not.
 *
 * @param array $event
 * @return bool
 */
function events_needs_troop_report($event)
{
    // A social event has no report to wait on, and nor, here, does another board's event
    // with full signups: it is reported on the board that runs it.
    if(empty($event) || events_is_social($event) || $event['status'] !== 'live' || !events_has_ended($event)
        || events_is_full_mirror_event($event))
    {
        return false;
    }

    if(array_key_exists('report_posted_at', $event))
    {
        return empty($event['report_posted_at']);
    }

    $report = events_get_troop_report($event['id']);

    return !$report || empty($report['posted_at']);
}

/**
 * Is this user one of the people who write this event's troop report?
 *
 * Its coordinators are, whether or not they went - which is also who is left to write it
 * when nobody from the garrison did. So is a garrison member who attended, in either role.
 * A board that has not said which group its members are in has nobody to tell apart, so
 * there anybody who attended counts.
 *
 * Only who, not whether there is a report to write: events_can_create_troop_report() is
 * both.
 *
 * @param array $event
 * @param int|null $user_id
 * @return bool
 */
function events_is_troop_report_author($event, $user_id = null)
{
    if(events_is_event_gec($event['id'], $user_id))
    {
        return true;
    }

    return events_has_rsvped($event['id'], $user_id)
        && ((int)events_get_setting('garrison_members_group') <= 0 || events_is_garrison_member($user_id));
}

/**
 * May this user draft/post the troop report for the event?
 *
 * The event must be a troop that went live and has ended, the user must be one of the
 * people who write its report (events_is_troop_report_author()), and none may have been
 * posted yet. Nobody writes one for a social event, or for a draft that never went live -
 * which its coordinators can still open.
 *
 * @param array $event
 * @param int|null $user_id
 * @return bool
 */
function events_can_create_troop_report($event, $user_id = null)
{
    if(events_is_social($event) || $event['status'] === 'pending' || !events_has_ended($event)
        || events_is_full_mirror_event($event))
    {
        return false;
    }

    if(!events_is_troop_report_author($event, $user_id))
    {
        return false;
    }

    $report = events_get_troop_report($event['id']);

    return !$report || empty($report['posted_at']);
}

/**
 * Record something done to an event in the board's administrator log
 * (Admin CP -> Tools & Maintenance -> Administrator Log).
 *
 * Not MyBB's log_admin_action(): that lives in the Admin CP's own functions file and takes
 * its module and action from the request, and events are also edited by coordinators from
 * manage_event.php, who have no Admin CP access at all. So the row is written here, the
 * same shape log_admin_action() writes, under the one module name `events` whichever side
 * it came from - the log's module filter then lists every event change together.
 *
 * The log renders a row by passing its data to $lang->sprintf() in order, so $data is a
 * plain list: see events_admin_log_action() for the wording each action gets. Only the
 * two event forms, the Admin CP's status and delete links and a coordinator removing a
 * signup call this; anything that writes events from the command line (the demo seed,
 * tests) is not an administrator.
 *
 * @param string $action add, edit, status or delete, with _frontend for manage_event.php;
 *                       or remove_signup
 * @param array $data Values for the log line's placeholders, in order
 */
function events_log_action($action, array $data)
{
    global $db, $mybb;

    $db->insert_query("adminlog", array(
        'uid'       => (int)$mybb->user['uid'],
        'ipaddress' => $db->escape_binary(my_inet_pton(get_ip())),
        'dateline'  => TIME_NOW,
        'module'    => 'events',
        'action'    => $db->escape_string($action),
        'data'      => $db->escape_string(my_serialize(array_values(array_map('strval', $data)))),
    ));
}

/**
 * The address of one of the plugin's files in jscripts/events/, stamped with when it last
 * changed.
 *
 * They are served under the same name from one version to the next, so without the stamp
 * a browser holding the old copy keeps using it after an upgrade: a page laid out for the
 * new stylesheet and drawn with the old one.
 *
 * @param string $base 'jscripts/events/' on the front end, '../jscripts/events/' in the ACP
 * @param string $file
 * @return string
 */
function events_asset_href($base, $file)
{
    $modified = @filemtime(MYBB_ROOT . 'jscripts/events/' . $file);

    return $base . $file . ($modified ? '?ver=' . $modified : '');
}
