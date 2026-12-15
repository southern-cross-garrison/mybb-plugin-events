<?php
/**
 * MyBB Event Plugin - Signup wizard
 *
 * One flow covers both ways of turning up. The member signs up to *attend*, and chooses
 * whether they are trooping (in costume) or wrangling (a non-costumed helper). That one
 * answer covers the whole event, because that is what almost every signup is; a per-day
 * grid behind a checkbox is what lets a weekend event be trooped on the Saturday and
 * wrangled on the Sunday, or be sat out on the Sunday altogether.
 *
 * Steps: attendance -> prerequisites -> costumes -> confirm. Attendance comes first
 * because it decides the rest of the sequence: the Legion ID is only a prerequisite once a
 * day is being trooped, and the costumes step does not exist for a signup that is
 * wrangling throughout, or - unless the board takes preapproved costumes - for a member
 * with only one costume to pick. Each step POSTs
 * the accumulated selections forward as hidden inputs, so nothing is lost between steps
 * and the flow survives a refresh or a back button.
 *
 * The same wizard is the edit form. Re-opening it pre-selects whatever the member
 * already holds, and confirming rewrites it - which is how somebody adds wrangling to a
 * signup they made as a trooper, now that there is no separate wrangler button to press.
 * It is also how somebody pulls out: the edit form's leading question has a third answer,
 * "Not attending", which goes straight to a confirm step that deletes the signup.
 */

define("IN_MYBB", 1);
define("THIS_SCRIPT", "rsvp.php");

$templatelist = "events_rsvp_form,events_rsvp_success";

require_once "./global.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_legion_api.php";

if(!$mybb->user['uid'])
{
    error_no_permission();
}

$event_id = $mybb->get_input('id', MyBB::INPUT_INT);
$event = events_get_event($event_id);

if(!$event)
{
    error("Event not found.");
}

// Checked before the lock below, which would otherwise answer an excluded member with
// "you have been excluded from signing up to this event" - a sentence that tells them
// there is an event and that they were kept off it. The event is hidden from them, so
// the wizard answers the way it would for any page they cannot open.
if(!events_can_view_event($event))
{
    error_no_permission();
}

// Holding a signup is not a lock: the wizard doubles as the edit form.
$lock_reason = events_signup_lock_reason($event);
if($lock_reason !== null)
{
    error(events_signup_lock_message($lock_reason));
}

$event_title = htmlspecialchars_uni($event['title']);
// A troop is trooped or wrangled; a social event is attended, and there is nothing else
// to choose. Everything below asks about these roles rather than about the two a troop
// has, so the one wizard serves both.
$event_roles = events_event_roles($event);
$is_social = events_is_social($event);
$event_days = events_get_event_days($event_id);
$has_days = !empty($event_days);
$valid_day_ids = array();
foreach($event_days as $day)
{
    $valid_day_ids[] = (int)$day['id'];
}

$existing_signup = events_get_user_signup($event_id);
$is_update = !empty($existing_signup);

// Every queue for the event's places, read once for the labels and the confirm step. It
// only ever predicts: the save decides again under the event's lock, and the success page
// reports what that decided.
$queues = events_signup_queues($event_id);
$signup_mode = $is_update ? 'update' : 'create';

add_breadcrumb("Events", "events.php");
add_breadcrumb(htmlspecialchars_uni($event['title']), "event.php?id=" . $event_id);
add_breadcrumb($is_update ? "Update Signup" : "Sign Up", "rsvp.php?id=" . $event_id);

$user_costumes = events_get_user_costumes($mybb->user['uid']);

// A preapproved costume is one the member has been cleared to troop in but which is not
// on their Legion record yet, so it cannot be picked from the profile's list. It is typed
// in on the costumes step and stored as a costume like any other, under this prefix, which
// is what lets the attendance sheet, the troop report and the costume filter show it with
// no changes of their own.
define('EVENTS_PREAPPROVAL_PREFIX', 'Preapproval: ');
define('EVENTS_PREAPPROVAL_MAX_LENGTH', 200);
$preapproval_enabled = events_preapproval_enabled();
// What a member troops in a preapproved costume under. They confirm they have followed it
// every time they sign up with one, and the confirmation is only ever carried between the
// steps, never stored, so an edit asks again.
$preapproval_requirements = $preapproval_enabled ? events_preapproval_requirements() : null;

/**
 * Save the current member's signup, wherever it is decided.
 *
 * On another board's event with full signups (Garrison Connect) it is sent to that board,
 * which decides it and sends back who is going; anything it refuses is said here, in its
 * words, and nothing is changed.
 *
 * @param array $event
 * @param array $role_days
 * @param array $costumes
 * @param array|null $guests The wranglers the member is inviting; null leaves them be
 * @return bool|string As events_save_signup()
 */
function events_rsvp_save(array $event, array $role_days, array $costumes, $guests = null)
{
    global $mybb;

    if(events_is_full_mirror_event($event))
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";

        $sent = events_connect_submit_signup($event, $mybb->user['uid'], $role_days, $costumes);
        if($sent !== true)
        {
            error(htmlspecialchars_uni($sent));
        }

        return true;
    }

    return events_save_signup($event['id'], $mybb->user['uid'], $role_days, $costumes, $guests);
}

/**
 * What is wrong with the wranglers a member is inviting, or nothing.
 *
 * Guests already signed up are always allowed to stay, whatever the board allows now; a
 * new one needs the member to be able to invite, and room under their limit.
 *
 * @param array $guests From the form: list of array(id, name, wwcc)
 * @param array $existing The member's current guests, by id
 * @param int $limit events_guest_limit()
 * @param bool $requires_wwcc
 * @return string[]
 */
function events_rsvp_guest_errors(array $guests, array $existing, $limit, $requires_wwcc)
{
    $errors = array();
    $new = 0;
    foreach($guests as $guest)
    {
        if(my_strlen($guest['name']) > EVENTS_GUEST_NAME_MAX_LENGTH)
        {
            $errors['name'] = 'A wrangler\'s name can be at most ' . EVENTS_GUEST_NAME_MAX_LENGTH . ' characters.';
        }
        if($requires_wwcc && $guest['wwcc'] === '')
        {
            $errors['wwcc'] = 'Please enter a ' . events_wwcc_name() . ' number and expiry for each wrangler you are inviting.';
        }
        if(!$guest['id'])
        {
            $new++;
        }
    }

    $most = max($limit, count($existing));
    if($new > 0 && $limit === 0)
    {
        $errors['limit'] = 'You cannot invite wranglers to this event.';
    }
    elseif(count($guests) > $most)
    {
        $errors['limit'] = 'You can invite at most ' . $most . ' ' . ($most === 1 ? 'wrangler' : 'wranglers') . '.';
    }

    return array_values($errors);
}

/**
 * Where each guest would stand, before the save decides it under the lock: one already
 * holding a claim keeps it, and a new claim joins the back of its queue behind the
 * member's own.
 *
 * @param array $event
 * @param array $role_days
 * @param array $guests From the form
 * @param array $existing The member's current guests, by id
 * @param array $queues From events_signup_queues()
 * @param int $uid
 * @return array guest index => 'attending', 'some' or 'waitlisted'
 */
function events_rsvp_guest_outcomes(array $event, array $role_days, array $guests, array $existing, array $queues, $uid)
{
    $cap = events_event_cap($event, 'wrangler');
    $key = events_member_key('', $uid);

    $places = array();
    foreach($role_days as $role => $day_ids)
    {
        foreach($day_ids as $day_id)
        {
            $places[(int)$day_id] = true;
        }
    }
    $places = empty($places) ? array(0) : array_keys($places);

    // How long each queue is once the member's own new wrangling claims and the guests
    // they are dropping are accounted for.
    $kept = array();
    foreach($guests as $guest)
    {
        if($guest['id'])
        {
            $kept[$guest['id']] = true;
        }
    }
    $lengths = array();
    foreach($places as $place)
    {
        $queue = isset($queues['wrangler'][$place]) ? $queues['wrangler'][$place] : array();
        $length = 0;
        $member_holds = false;
        foreach($queue as $claim)
        {
            if($claim['guest_id'] && isset($existing[$claim['guest_id']]) && !isset($kept[$claim['guest_id']]))
            {
                continue;
            }
            $member_holds = $member_holds || $claim['member'] === $key;
            $length++;
        }
        $wrangling = isset($role_days['wrangler']) && ($place === 0 || in_array($place, array_map('intval', $role_days['wrangler']), true));
        $lengths[$place] = $length + ($wrangling && !$member_holds ? 1 : 0);
    }

    $outcomes = array();
    foreach($guests as $index => $guest)
    {
        $attending = 0;
        foreach($places as $place)
        {
            $held = $guest['id'] && isset($existing[$guest['id']]) ? $existing[$guest['id']] : null;
            if($held && $place && isset($held['day_status'][$place]))
            {
                $status = $held['day_status'][$place];
            }
            elseif($held && !$place && empty($held['days']))
            {
                $status = $held['status'];
            }
            else
            {
                $status = ($cap === 0 || $lengths[$place] < $cap) ? 'attending' : 'waitlisted';
                $lengths[$place]++;
            }

            if($status === 'attending')
            {
                $attending++;
            }
        }

        $outcomes[$index] = $attending === count($places) ? 'attending' : ($attending === 0 ? 'waitlisted' : 'some');
    }

    return $outcomes;
}

/**
 * The invited wranglers as a summary line: names, and where each one is waiting.
 *
 * @param array $guests list of array(name)
 * @param array $outcomes index => 'attending', 'some' or 'waitlisted'
 * @param string $id
 * @return string
 */
function events_rsvp_guest_summary(array $guests, array $outcomes, $id)
{
    if(empty($guests))
    {
        return '';
    }

    $names = array();
    foreach($guests as $index => $guest)
    {
        $outcome = isset($outcomes[$index]) ? $outcomes[$index] : 'attending';
        $names[] = '<span class="rsvp_guest_name">' . htmlspecialchars_uni($guest['name']) . '</span>'
            . ($outcome === 'waitlisted' ? ' (waitlist)' : ($outcome === 'some' ? ' (waitlist on some days)' : ''));
    }

    return '<p id="' . $id . '"><strong>Invited wranglers:</strong> ' . implode(', ', $names) . '</p>';
}

/**
 * The text of a stored preapproval costume, or null for a costume from the profile.
 *
 * @param string $costume
 * @return string|null
 */
function events_rsvp_preapproval_text($costume)
{
    $prefix_length = strlen(EVENTS_PREAPPROVAL_PREFIX);

    return strncmp($costume, EVENTS_PREAPPROVAL_PREFIX, $prefix_length) === 0
        ? substr($costume, $prefix_length)
        : null;
}

/**
 * What the costumes step starts with ticked: whatever the signup already holds that is
 * still on the profile, or a member's only costume when they hold nothing yet.
 *
 * @param array $user_costumes
 * @param array $existing_signup
 * @param string $preapproval The preapproval already chosen, which counts as holding one
 * @return array
 */
function events_rsvp_initial_costumes(array $user_costumes, array $existing_signup, $preapproval)
{
    $held = isset($existing_signup['trooper'])
        ? array_values(array_intersect($existing_signup['trooper']['costumes'], $user_costumes))
        : array();

    if(empty($held) && $preapproval === '' && count($user_costumes) === 1)
    {
        return $user_costumes;
    }

    return $held;
}

/**
 * Everything the member is trooping in, as it is saved: the profile's costumes they ticked
 * and the preapproval, if they gave one.
 *
 * @param array $selected_costumes
 * @param string $preapproval
 * @return array
 */
function events_rsvp_signup_costumes(array $selected_costumes, $preapproval)
{
    if($preapproval !== '')
    {
        $selected_costumes[] = EVENTS_PREAPPROVAL_PREFIX . $preapproval;
    }

    return $selected_costumes;
}

// ---------------------------------------------------------------------------
// Selections carried between steps
//
// $day_roles is the whole intent for a multi-day event: day id => role, with days the
// member is not attending simply absent. An event with no configured days has one role
// for the whole thing instead, in $solo_role.
// ---------------------------------------------------------------------------
// rsvp.php?id=N&role=wrangler pre-selects wrangling rather than opening a separate flow -
// the old wrangler links, and the way out of the costumes step for a member with no
// costume on file. An explicitly requested role beats an existing signup's selections,
// because asking for that link is the member saying they want the other role.
$requested_role = $mybb->get_input('role');
$role_requested = in_array($requested_role, $event_roles, true);
$preferred_role = $role_requested ? $requested_role : $event_roles[0];

$submitted_step = ($mybb->request_method === 'post') ? $mybb->get_input('step') : '';

$posted_day_roles = (array)$mybb->get_input('day_role', MyBB::INPUT_ARRAY);
$posted_solo_role = $mybb->get_input('signup_role');

// A radio group with nothing selected is simply absent from the POST, so the step the
// form came from is what proves the attendance answers were carried - not their presence.
$attendance_posted = !empty($posted_day_roles) || $posted_solo_role !== '' || $submitted_step === 'attendance';

// "Not attending" is only offered once there is a signup to withdraw. On a first signup it
// would be a way to sign up to nothing, so there it is ignored like any other junk value.
$withdraw_chosen = $is_update && $posted_solo_role === 'none';

// The attendance step asks one question - trooping or wrangling - and applies the answer
// to the whole event, because all but a handful of signups are the same the whole way
// through. Three values hold that shape:
//
//   $signup_role  the leading answer, always one of the role tokens
//   $day_choices  one entry per configured day: a role, or 'none' for a day being
//                 skipped. This is the form's state, so it carries the skipped days
//                 that $day_roles below drops
//   $per_day      whether the member opened the per-day grid
//
// $per_day is what decides whether the grid is consulted at all. The grid is closed with
// CSS, so its radios keep posting whatever they last held - and a member who opened it,
// changed a day and closed it again would otherwise be signed up to something the page
// was no longer showing them.
$signup_role = $preferred_role;
$day_choices = array();
$per_day = false;
$day_roles = array();
$solo_role = '';

if($attendance_posted)
{
    $signup_role = $withdraw_chosen ? 'none' : (in_array($posted_solo_role, $event_roles, true) ? $posted_solo_role : $event_roles[0]);
    $per_day = $mybb->get_input('per_day', MyBB::INPUT_INT) === 1;

    foreach($valid_day_ids as $day_id)
    {
        if(!$per_day)
        {
            $day_choices[$day_id] = $signup_role;
            continue;
        }

        $value = isset($posted_day_roles[$day_id]) ? $posted_day_roles[$day_id] : '';

        if($value === 'none')
        {
            $day_choices[$day_id] = 'none';
        }
        elseif(in_array($value, $event_roles, true))
        {
            $day_choices[$day_id] = $value;
        }
        else
        {
            // Every row in the grid holds a real answer, so this is a day that was never
            // drawn or one that came back mangled: it falls back to the leading answer.
            $day_choices[$day_id] = $signup_role;
        }
    }

    $solo_role = in_array($posted_solo_role, $event_roles, true) ? $posted_solo_role : '';
}
elseif($is_update && !$role_requested)
{
    $held_days = array();

    foreach($existing_signup as $role => $held)
    {
        foreach($held['days'] as $day_id)
        {
            if(in_array((int)$day_id, $valid_day_ids, true))
            {
                $held_days[(int)$day_id] = $role;
            }
        }

        $solo_role = $role;
    }

    $signup_role = $solo_role !== '' ? $solo_role : $preferred_role;

    if($has_days && empty($held_days))
    {
        // A signup made before the event gained days, or one whose days were deleted, has
        // nothing to pre-select. Fall back to the default rather than showing an empty
        // form - or, worse, one with every day already marked as skipped.
        foreach($valid_day_ids as $day_id)
        {
            $day_choices[$day_id] = $signup_role;
        }
    }
    else
    {
        // A day the member is not attending is simply absent from their signup, so it
        // comes back as skipped rather than as nothing.
        foreach($valid_day_ids as $day_id)
        {
            $day_choices[$day_id] = isset($held_days[$day_id]) ? $held_days[$day_id] : 'none';
        }

        // A signup that is not the same the whole way through opens the grid, so the
        // member is shown the shape of what they hold rather than a leading answer that
        // quietly speaks for days it does not describe.
        $per_day = count(array_unique($day_choices)) > 1;
    }
}
else
{
    // The default is the whole event, trooping.
    foreach($valid_day_ids as $day_id)
    {
        $day_choices[$day_id] = $preferred_role;
    }

    $solo_role = $preferred_role;
    $signup_role = $preferred_role;
}

// The leading question and the grid are two views of one answer, so they are kept in
// step rather than layered: with the grid open, what the days agree on *is* the leading
// answer, and days that disagree leave it unanswered, because no single chip up there
// describes them. (The script that does this live on the page is only mirroring what the
// next render would show anyway, which is what keeps the two honest with each other.)
$day_values = array_values($day_choices);
$uniform_choice = (count($day_values) > 0 && count(array_unique($day_values)) === 1) ? $day_values[0] : '';
$primary_choices = $is_update ? array_merge($event_roles, array('none')) : $event_roles;
$primary_choice = $per_day
    ? (in_array($uniform_choice, $primary_choices, true) ? $uniform_choice : '')
    : ($withdraw_chosen ? 'none' : $solo_role);

// Closing the grid makes the leading answer the only one on the page, so a member who
// cleared it by setting the days apart has to answer it again rather than be signed up
// to the fallback that resolves the days above.
$primary_missing = $attendance_posted && $has_days && !$per_day && $solo_role === '' && !$withdraw_chosen;

// The grid holds every day; the signup only holds the ones being attended.
foreach($day_choices as $day_id => $choice)
{
    if($choice !== 'none')
    {
        $day_roles[$day_id] = $choice;
    }
}

// role => day ids. An event with no days still records the role, against no days.
$role_days = array();
if($has_days)
{
    foreach($day_roles as $day_id => $role)
    {
        $role_days[$role][] = $day_id;
    }
}
elseif($solo_role !== '')
{
    $role_days[$solo_role] = array();
}

$roles = array_keys($role_days);

// A member holding a signup who answers "Not attending" - or opens the grid and sits out
// every day, which is the same answer given one day at a time - is withdrawing. On a first
// signup that same empty answer is still an error, because there is nothing to withdraw.
$withdrawing = $is_update && $attendance_posted && empty($role_days)
    && ($withdraw_chosen || ($has_days && $per_day));

$costumes_posted = isset($mybb->input['costumes']) || isset($mybb->input['costume_preapproval']) || $submitted_step === 'costumes';
$selected_costumes = array();
foreach((array)$mybb->get_input('costumes', MyBB::INPUT_ARRAY) as $costume)
{
    $costume = trim($costume);
    if($costume !== '' && in_array($costume, $user_costumes, true))
    {
        $selected_costumes[] = $costume;
    }
}
$selected_costumes = array_values(array_unique($selected_costumes));

// The box says a preapproval is wanted; the text is what it is. Ticked with nothing typed
// is caught on the costumes step, so it is kept apart from "not ticked" until then.
$preapproval_chosen = $preapproval_enabled && $mybb->get_input('costume_preapproval', MyBB::INPUT_INT) === 1;
$preapproval = $preapproval_chosen
    ? my_substr(trim($mybb->get_input('costume_preapproval_text')), 0, EVENTS_PREAPPROVAL_MAX_LENGTH)
    : '';
$preapproval_agreed = $mybb->get_input('costume_preapproval_agree', MyBB::INPUT_INT) === 1;

if(!$costumes_posted)
{
    if($preapproval_enabled && isset($existing_signup['trooper']))
    {
        foreach($existing_signup['trooper']['costumes'] as $costume)
        {
            $text = events_rsvp_preapproval_text($costume);
            if($text !== null && $text !== '')
            {
                $preapproval_chosen = true;
                $preapproval = $text;
            }
        }
    }

    // Worked out again once the attendance and prerequisites steps have had their chance
    // to change the list, since either can.
    $selected_costumes = events_rsvp_initial_costumes($user_costumes, $existing_signup, $preapproval);
}

if(!in_array('trooper', $roles, true))
{
    // Nothing is being trooped, so there is nothing to be in costume for. Dropping the
    // values here (rather than just skipping the step) is what stops a hand-crafted POST
    // writing rsvp_costumes rows for a wrangling-only signup.
    $selected_costumes = array();
    $preapproval_chosen = false;
    $preapproval = '';
}

// A member with a single costume has no choice to make, so the costumes step is skipped
// and that costume is simply what they are trooping in - unless the board takes
// preapprovals, which are only asked for on that step. Worked out again once the
// prerequisites step has saved, since that is where a member with none types theirs in.
$costume_choice = $preapproval_enabled || count($user_costumes) !== 1;
if(!$costume_choice && in_array('trooper', $roles, true))
{
    $selected_costumes = $user_costumes;
}

$signup_costumes = events_rsvp_signup_costumes($selected_costumes, $preapproval);

// Invited wranglers. Offered to a member who can invite them, and to one who already has
// some - who may keep or drop them whatever the board allows now. The box opens the list
// the same way the per-day checkbox opens the grid, and like it, the list counts only
// while it is open: closing it is inviting nobody.
$existing_guests = array();
foreach(events_get_user_guests($event_id) as $guest)
{
    $existing_guests[$guest['id']] = $guest;
}
$guest_limit = events_guest_limit($event);
$guest_slots = max($guest_limit, count($existing_guests));
$guests_require_wwcc = events_event_requires_wwcc($event);

$selected_guests = array();
if($attendance_posted)
{
    $bring_guests = $guest_slots > 0 && $mybb->get_input('bring_guests', MyBB::INPUT_INT) === 1;
    if($bring_guests)
    {
        $seen = array();
        foreach((array)$mybb->get_input('guests', MyBB::INPUT_ARRAY) as $row)
        {
            if(!is_array($row))
            {
                continue;
            }

            $name = isset($row['name']) && is_string($row['name']) ? trim($row['name']) : '';
            if($name === '')
            {
                continue;
            }

            // An id that is not one of the member's own guests, or one given twice, is a
            // new guest: it can only ever name a place the member already holds.
            $id = isset($row['id']) && is_scalar($row['id']) ? (int)$row['id'] : 0;
            if(!isset($existing_guests[$id]) || isset($seen[$id]))
            {
                $id = 0;
            }
            $seen[$id] = true;

            $selected_guests[] = array(
                'id'   => $id,
                'name' => $name,
                'wwcc' => isset($row['wwcc']) && is_string($row['wwcc']) ? my_substr(trim($row['wwcc']), 0, 64) : '',
            );
        }
    }
}
else
{
    foreach($existing_guests as $guest)
    {
        $selected_guests[] = array('id' => $guest['id'], 'name' => $guest['name'], 'wwcc' => $guest['wwcc']);
    }
    $bring_guests = !empty($selected_guests);
}
$guest_errors = events_rsvp_guest_errors($selected_guests, $existing_guests, $guest_limit, $guests_require_wwcc);
// What the save is given: null where the member could never have had any.
$guests_to_save = $guest_slots > 0 ? $selected_guests : null;

// Whether the costumes on screen are the Legion's, which earns them a notice saying where
// to look if they are wrong. Decided when the attendance step is answered and carried
// from there like every other selection.
$costumes_from_api = $mybb->get_input('costumes_from_api', MyBB::INPUT_INT) === 1;

$errors = array();
$render = 'attendance';
// Withdrawing asks nothing of the member's profile: nobody should have to fill in an
// emergency contact to say they are not coming.
$missing = $withdrawing ? array() : events_check_prerequisites($event, null, $roles);
$steps = events_signup_steps($roles, $missing, $costume_choice);

// A first signup to a social event of one day has one answer to the attendance step -
// "Attending" - so the wizard opens on whatever follows it instead, and the confirm step
// says when and where. It is still asked when editing, where "Not attending" makes it a
// question, and on a social event of several days, where the days are.
$skip_attendance = $is_social && !$is_update && count($event_days) <= 1;
if($skip_attendance)
{
    $render = events_signup_next_step('attendance', $roles, $missing, $costume_choice);
}

if($mybb->request_method === 'post')
{
    verify_post_check($mybb->get_input('my_post_key'));

    $submitted = $submitted_step;

    // A step that does not apply to these selections (or junk input) restarts the flow.
    if(!in_array($submitted, $steps, true))
    {
        $submitted = 'attendance';
    }

    if($submitted === 'attendance')
    {
        if($withdrawing)
        {
            $render = 'confirm';
        }
        elseif($primary_missing)
        {
            $errors[] = 'Please choose how you will be attending.';
            $render = 'attendance';
        }
        elseif(empty($role_days))
        {
            $errors[] = $has_days ? 'Please choose at least one day to attend.' : 'Please choose how you will be attending.';
            $render = 'attendance';
        }
        elseif(!empty($guest_errors))
        {
            $errors = array_merge($errors, $guest_errors);
            $render = 'attendance';
        }
        else
        {
            // Saying they will troop is when a member's costumes are fetched from the
            // Legion, before the prerequisites step decides whether to ask for them. Like
            // the prerequisites save below, everything read from the field is read again.
            $costumes_from_api = in_array('trooper', $roles, true) && events_sync_user_costumes($mybb->user['uid']);
            if($costumes_from_api)
            {
                $user_costumes = events_get_user_costumes($mybb->user['uid']);
                $selected_costumes = $costumes_posted
                    ? array_values(array_intersect($selected_costumes, $user_costumes))
                    : events_rsvp_initial_costumes($user_costumes, $existing_signup, $preapproval);
                $costume_choice = $preapproval_enabled || count($user_costumes) !== 1;
                if(!$costume_choice)
                {
                    $selected_costumes = $user_costumes;
                }
                $missing = events_check_prerequisites($event, null, $roles);
            }

            $render = events_signup_next_step('attendance', $roles, $missing, $costume_choice);
        }
    }
    elseif($submitted === 'prerequisites')
    {
        $asked = events_prerequisites_to_ask($missing);

        $values = array();
        foreach(array_keys($asked) as $field)
        {
            if(isset($mybb->input[$field]))
            {
                $values[$field] = trim($mybb->get_input($field));
            }
        }

        events_save_user_fields($mybb->user['uid'], $values);

        // A Legion ID typed in here is the first the board has known of it, so this is
        // the attendance step's fetch, a step late - and the reason the costume field
        // waits until now to be asked for.
        if(isset($values['legion_id']) && in_array('trooper', $roles, true))
        {
            $costumes_from_api = events_sync_user_costumes($mybb->user['uid']);
        }

        // Costumes are one of the prerequisites now, and they were read into
        // $user_costumes long before this POST was handled. Re-read them, or the costumes
        // step that follows would be built from the empty list the member arrived with and
        // send them to the User CP for costumes they have just this moment typed in.
        $user_costumes = events_get_user_costumes($mybb->user['uid']);
        if(!$costumes_posted && in_array('trooper', $roles, true))
        {
            $selected_costumes = events_rsvp_initial_costumes($user_costumes, $existing_signup, $preapproval);
        }
        $costume_choice = $preapproval_enabled || count($user_costumes) !== 1;
        if(!$costume_choice && in_array('trooper', $roles, true))
        {
            $selected_costumes = $user_costumes;
        }

        $missing = events_check_prerequisites($event, null, $roles);
        if(array_intersect_key($asked, $missing))
        {
            $errors[] = 'Please complete every required field.';
            $render = 'prerequisites';
        }
        elseif(!empty($missing))
        {
            // Only the costumes are left, held back until the Legion ID had its chance to
            // fill them in. Asked for now, on their own.
            $render = 'prerequisites';
        }
        else
        {
            // Saving the values is what removed this step from the sequence, so the
            // question is what follows attendance now, not what follows prerequisites.
            $render = events_signup_next_step('attendance', $roles, $missing, $costume_choice);
        }
    }
    elseif($submitted === 'costumes')
    {
        if($preapproval_chosen && $preapproval === '')
        {
            $errors[] = 'Please enter the costume you are preapproved for.';
            $render = 'costumes';
        }
        elseif(empty($selected_costumes) && $preapproval === '')
        {
            $errors[] = 'Please select at least one costume.';
            $render = 'costumes';
        }
        elseif($preapproval !== '' && $preapproval_requirements && !$preapproval_agreed)
        {
            $errors[] = 'Please confirm you have followed the preapproval steps.';
            $render = 'costumes';
        }
        else
        {
            $render = events_signup_next_step('costumes', $roles, $missing, $costume_choice);
        }
    }
    elseif($submitted === 'confirm')
    {
        // Confirm is reachable as the second page a member sees (nothing missing, a
        // wrangling-only signup), so this is the only server-side gate that every write
        // path is guaranteed to pass through. The checks run in wizard order, so a
        // skipped-ahead POST is sent back to the earliest step it failed rather than to
        // whichever one happened to be tested first.
        $missing = $withdrawing ? array() : events_check_prerequisites($event, null, $roles);

        if($withdrawing)
        {
            // An empty intent is every role dropped, so this deletes the signup's rows
            // along with their days and costumes.
            if(!events_rsvp_save($event, array(), array()))
            {
                error("Your signup is still being saved from another request. Please try again in a moment.");
            }
            $render = 'success';
        }
        elseif($primary_missing)
        {
            $errors[] = 'Please choose how you will be attending.';
            $render = 'attendance';
        }
        elseif(empty($role_days))
        {
            $errors[] = $has_days ? 'Please choose at least one day to attend.' : 'Please choose how you will be attending.';
            $render = 'attendance';
        }
        elseif(!empty($guest_errors))
        {
            $errors = array_merge($errors, $guest_errors);
            $render = 'attendance';
        }
        elseif(!empty($missing))
        {
            $errors[] = 'Please complete every required field.';
            $render = 'prerequisites';
        }
        elseif(in_array('trooper', $roles, true) && empty($signup_costumes))
        {
            $errors[] = 'Please select at least one costume.';
            $render = 'costumes';
        }
        elseif($preapproval !== '' && $preapproval_requirements && !$preapproval_agreed)
        {
            $errors[] = 'Please confirm you have followed the preapproval steps.';
            $render = 'costumes';
        }
        else
        {
            $saved = events_rsvp_save($event, $role_days, $signup_costumes, $guests_to_save);
            if($saved === 'excluded')
            {
                error(events_signup_lock_message('excluded'));
            }
            if(!$saved)
            {
                error("Your signup is still being saved from another request. Please try again in a moment.");
            }
            $render = 'success';
        }
    }

    $steps = events_signup_steps($roles, $missing, $costume_choice);
    $signup_costumes = events_rsvp_signup_costumes($selected_costumes, $preapproval);
}

// ---------------------------------------------------------------------------
// Success
// ---------------------------------------------------------------------------

/**
 * The confirmation's Add to Calendar menu: this event's .ics and the subscription page.
 * A <details>, so it opens with the script off; the script only closes it on an outside
 * click or Escape.
 *
 * @param int $event_id
 * @param bool $include_event False leaves out Add Event, for a signup with no place yet
 * @return string
 */
function events_rsvp_calendar_menu($event_id, $include_event)
{
    $items = '';
    if($include_event)
    {
        $items .= '<a href="ical.php?id=' . (int)$event_id . '" id="rsvp_ical">Add Event</a>';
    }
    $items .= '<a href="calendar_feed.php" id="rsvp_calendar_feed">Subscribe to All Events</a>';

    return '<details class="events_dropdown" id="rsvp_calendar_menu">'
        . '<summary class="events_dropdown_toggle" id="rsvp_calendar_toggle">Add to Calendar</summary>'
        . '<div class="events_dropdown_list">' . $items . '</div>'
        . '</details> | '
        . <<<'SCRIPT'
<script type="text/javascript">
(function() {
	var menu = document.getElementById('rsvp_calendar_menu');
	if(!menu) { return; }
	document.addEventListener('click', function(e) {
		if(menu.open && !menu.contains(e.target)) { menu.open = false; }
	});
	document.addEventListener('keydown', function(e) {
		if(menu.open && e.key === 'Escape') { menu.open = false; menu.querySelector('summary').focus(); }
	});
})();
</script>
SCRIPT;
}

if($render === 'success' && $withdrawing)
{
    $signup_mode = 'withdraw';
    $rsvp_calendar_menu = events_rsvp_calendar_menu($event_id, false);
    $rsvp_success_title = 'Signup Withdrawn';
    $rsvp_success_message = 'You are no longer signed up to attend <strong>' . $event_title . '</strong>.';
    $rsvp_summary = '';

    $events_print_header = events_print_header($rsvp_success_title, array($event['title']));

    eval("\$page = \"" . $templates->get("events_rsvp_success") . "\";");
    output_page($page);
    exit;
}

if($render === 'success')
{
    // Read back rather than taken from the confirm step: somebody else can have taken the
    // last place in between, and this page has to say what the member actually has.
    $outcomes = events_signup_place_outcomes($event, $role_days, $mybb->user['uid']);
    $waitlist_extent = events_signup_waitlist_extent($outcomes);

    if($waitlist_extent === 'all' && !$is_update)
    {
        $signup_mode = 'waitlist';
        $rsvp_success_title = "You're on the Waitlist";
        $rsvp_success_message = 'Every place you asked for at <strong>' . $event_title . '</strong> is taken, so you are on the waitlist.';
    }
    else
    {
        $rsvp_success_title = $is_update ? 'Signup Updated' : 'Signup Confirmed';
        $rsvp_success_message = $is_update
            ? 'Your signup for <strong>' . $event_title . '</strong> has been updated.'
            : 'You are signed up to attend <strong>' . $event_title . '</strong>.';
    }

    $rsvp_summary = events_signup_summary_html($event_days, $role_days, 'rsvp_summary')
        . events_signup_waitlist_html($event_days, $outcomes, 'rsvp_summary');

    // Read back, like the member's own places: the save decided where each guest stands.
    $saved_guests = events_get_user_guests($event_id);
    $saved_outcomes = array();
    foreach($saved_guests as $index => $guest)
    {
        $statuses = empty($guest['day_status']) ? array($guest['status']) : array_values($guest['day_status']);
        $attending = count(array_keys($statuses, 'attending', true));
        $saved_outcomes[$index] = $attending === count($statuses) ? 'attending' : ($attending === 0 ? 'waitlisted' : 'some');
    }
    $rsvp_summary .= events_rsvp_guest_summary($saved_guests, $saved_outcomes, 'rsvp_summary_guests');

    // A place in a queue is not on anybody's calendar yet.
    $rsvp_calendar_menu = events_rsvp_calendar_menu($event_id, $waitlist_extent !== 'all');

    if(!empty($signup_costumes))
    {
        $rsvp_summary .= '<p id="rsvp_summary_costumes"><strong>Costumes:</strong> ' . htmlspecialchars_uni(implode(', ', $signup_costumes)) . '</p>';
    }

    $events_print_header = events_print_header($rsvp_success_title, array($event['title']));

    eval("\$page = \"" . $templates->get("events_rsvp_success") . "\";");
    output_page($page);
    exit;
}

// ---------------------------------------------------------------------------
// Wizard steps
// ---------------------------------------------------------------------------
$rsvp_step = $render;
$rsvp_intro = '';
$rsvp_body = '';
$rsvp_carried_state = '';
$rsvp_submit_label = 'Continue';
$rsvp_page_title = ($is_update ? 'Update Signup: ' : 'Sign Up: ') . $event_title;

// Above the button rather than at the top of the form: a step can run long - the
// preapproval requirements do - and an error at the top is off screen from the button
// the member just pressed.
$rsvp_errors = events_form_errors($errors, 'rsvp_errors');

/**
 * Everything selected so far is re-posted with each step.
 */
function events_hidden_inputs($name, array $values)
{
    $html = '';
    foreach($values as $value)
    {
        $html .= '<input type="hidden" name="' . $name . '[]" value="' . htmlspecialchars_uni($value) . '" />';
    }

    return $html;
}

/**
 * The same, for the day id => role map.
 */
function events_hidden_map($name, array $map)
{
    $html = '';
    foreach($map as $key => $value)
    {
        $html .= '<input type="hidden" name="' . $name . '[' . (int)$key . ']" value="' . htmlspecialchars_uni($value) . '" />';
    }

    return $html;
}

// Built in PHP rather than added to the template: events_install_templates() only writes
// the master template set, so a board with a theme-level override would never receive a
// new field and would silently drop the attendance answers, turning a mixed signup into
// the default one.
//
// The grid is carried as every day's choice, skipped days included, alongside the answer
// they were resolved against - a later step re-posts the lot, and a day that came back
// absent would read as one following the leading answer rather than one being sat out.
$attendance_state = $has_days
    ? '<input type="hidden" name="signup_role" value="' . htmlspecialchars_uni($signup_role) . '" />'
      . ($per_day ? '<input type="hidden" name="per_day" value="1" />' : '')
      . events_hidden_map('day_role', $day_choices)
    : '<input type="hidden" name="signup_role" value="' . htmlspecialchars_uni($withdrawing ? 'none' : $solo_role) . '" />';
if($costumes_from_api)
{
    $attendance_state .= '<input type="hidden" name="costumes_from_api" value="1" />';
}
if($bring_guests && !$withdrawing)
{
    $attendance_state .= '<input type="hidden" name="bring_guests" value="1" />';
    foreach($selected_guests as $index => $guest)
    {
        $attendance_state .= '<input type="hidden" name="guests[' . (int)$index . '][id]" value="' . (int)$guest['id'] . '" />'
            . '<input type="hidden" name="guests[' . (int)$index . '][name]" value="' . htmlspecialchars_uni($guest['name']) . '" />'
            . '<input type="hidden" name="guests[' . (int)$index . '][wwcc]" value="' . htmlspecialchars_uni($guest['wwcc']) . '" />';
    }
}

$preapproval_state = $preapproval !== ''
    ? '<input type="hidden" name="costume_preapproval" value="1" />'
      . '<input type="hidden" name="costume_preapproval_text" value="' . htmlspecialchars_uni($preapproval) . '" />'
      . ($preapproval_agreed ? '<input type="hidden" name="costume_preapproval_agree" value="1" />' : '')
    : '';

// The Legion's record is looked up by the Legion ID on the member's profile, so a wrong ID
// is the likely reason for a wrong list, and the profile is where it is put right.
$costumes_from_api_notice = $costumes_from_api
    ? '<p class="events_notice rsvp_costumes_notice" id="rsvp_costumes_from_api">If these costumes are not correct, '
      . '<a href="usercp.php?action=profile">check that your Legion ID is set correctly in your profile</a> and try again.</p>'
    : '';

if($rsvp_step === 'attendance')
{
    $rsvp_page_title = $is_update ? 'Update Your Signup' : 'Sign Up to Attend';
    $day_count = count($event_days);

    // Both sentences say when, because a member arriving from a link or a reminder is
    // often answering "can I make that?" and should not have to go back to the event page
    // to find out. A single day says it inline; several are listed under the sentence,
    // where one line per day can be read down without the sentence itself growing into a
    // run of dates.
    if($day_count > 1)
    {
        $day_lines = '';
        foreach($event_days as $day)
        {
            $day_lines .= '<li>' . events_signup_day_when($day) . '</li>';
        }

        $rsvp_intro .= '<p>You are signing up for all <strong>' . $day_count . ' days</strong> of <strong>'
                     . $event_title . '</strong>.</p>'
                     . '<ul class="signup_intro_days">' . $day_lines . '</ul>';
    }
    elseif($day_count === 1)
    {
        $day = reset($event_days);

        $rsvp_intro .= '<p>You are signing up for <strong>' . $event_title . '</strong> on <strong>'
                     . events_signup_day_when($day) . '</strong>.</p>';
    }
    else
    {
        // No day rows at all, so the event's own start is the only date there is to name.
        $event_when = events_signup_event_when($event);

        $rsvp_intro .= '<p>You are signing up for <strong>' . $event_title . '</strong>'
                     . ($event_when === '' ? '' : ' on ' . $event_when) . '.</p>';
    }

    // And where, for the same reason.
    $address_link = events_address_link($event['address'], 'signup_intro_address_link');
    if($address_link !== '')
    {
        $rsvp_intro .= '<p class="signup_intro_address"><strong>Address:</strong> ' . $address_link . '</p>';
    }

    // The leading question, and for all but a handful of signups the only one. A div with
    // role="radiogroup" rather than a fieldset: a <legend> is lifted out of the fieldset's
    // box by the browser and themes restyle it freely, so the layout would be at the mercy
    // of whichever theme the board runs.
    //
    // Someone editing a signup can also answer that they are not coming after all. A first
    // signup is not offered it: there is nothing yet to withdraw.
    $primary_labels = $is_social
        ? array('attendee' => 'Attending')
        : array('trooper' => 'Trooping', 'wrangler' => 'Wrangling');

    // A role with no room says so on the choice itself, before anybody picks it, so
    // nobody arrives at the confirm step to find they were only ever joining a queue.
    $place_ids = $has_days ? $valid_day_ids : array(0);
    $full_days = array();
    foreach($event_roles as $role)
    {
        $full_days[$role] = array();
        foreach($place_ids as $place_id)
        {
            $place = events_place_status($event, $role, $place_id, $mybb->user['uid'], $queues);
            if($place['status'] === 'waitlisted')
            {
                $full_days[$role][] = $place_id;
            }
        }

        if(count($full_days[$role]) === count($place_ids))
        {
            $primary_labels[$role] .= ' (full - join the waitlist)';
        }
        elseif(!empty($full_days[$role]))
        {
            $primary_labels[$role] .= ' (full on some days)';
        }
    }

    if($is_update)
    {
        $primary_labels['none'] = 'Not attending';
    }

    $rsvp_body .= '<div class="signup_primary" role="radiogroup" aria-labelledby="signup_role_label">'
                . '<span class="signup_primary_label" id="signup_role_label">' . ($is_social ? 'Are you attending?' : 'How are you attending?') . '</span>'
                . events_signup_choices(
                    'signup_role',
                    $primary_labels,
                    $primary_choice,
                    'signup_role',
                    'signup_role_radio'
                )
                . '</div>';

    // One day, or none configured at all, and the answer above is the whole answer. The
    // grid only exists to say that one day differs from another.
    if($day_count > 1)
    {
        // The checkbox is the disclosure: the stylesheet opens the grid off its :checked
        // state, so it works with no JavaScript on the page, and its value is also what
        // tells the POST handler to read the grid rather than the answer above.
        $rsvp_body .= '<input type="checkbox" class="signup_per_day" id="signup_per_day" name="per_day" value="1"'
                    . ($per_day ? ' checked="checked"' : '') . ' aria-controls="signup_days" />'
                    . '<label class="signup_per_day_label" for="signup_per_day">'
                    . ($is_social ? 'I am not coming every day' : 'I am not doing the same thing every day') . '</label>';

        $rsvp_body .= '<div class="signup_days" id="signup_days">'
                    . '<p class="signup_days_hint">Set how you are attending on each day.</p>';

        // Every row says what that day is, rather than offering a "same as above" that
        // defers to the question above: two controls for one answer is what made the step
        // hard to read, because the chip above and the chips below could each be showing
        // something the other contradicted.
        $choices = $is_social
            ? array('attendee' => 'Attending')
            : array('trooper' => 'Trooping', 'wrangler' => 'Wrangling');
        $choices['none'] = 'Not attending';

        foreach($event_days as $day)
        {
            $day_id = (int)$day['id'];
            $current = isset($day_choices[$day_id]) ? $day_choices[$day_id] : $signup_role;

            $day_labels = $choices;
            foreach($event_roles as $role)
            {
                if(in_array($day_id, $full_days[$role], true))
                {
                    $day_labels[$role] .= ' (full - waitlist)';
                }
            }

            $rsvp_body .= '<div class="signup_day" role="radiogroup" aria-labelledby="day_' . $day_id . '_label" data-day-id="' . $day_id . '">'
                        . '<span class="signup_day_label" id="day_' . $day_id . '_label">' . events_day_label($day) . '</span>'
                        . events_signup_choices('day_role[' . $day_id . ']', $day_labels, $current, 'day_' . $day_id, 'day_role_radio')
                        . '</div>';
        }

        $rsvp_body .= '</div>' . events_signup_days_script();
    }

    // Invited wranglers, a box for each the member may have. A blank box invites nobody,
    // so emptying one is how a guest is taken off.
    if($guest_slots > 0)
    {
        $wwcc_label = htmlspecialchars_uni(events_wwcc_name()) . ' Number and Expiry';
        $rows = '';
        for($index = 0; $index < $guest_slots; $index++)
        {
            $guest = isset($selected_guests[$index]) ? $selected_guests[$index] : array('id' => 0, 'name' => '', 'wwcc' => '');
            $rows .= '<div class="signup_guest" data-guest-index="' . $index . '">'
                . ($guest['id'] ? '<input type="hidden" name="guests[' . $index . '][id]" value="' . (int)$guest['id'] . '" />' : '')
                . '<div class="events_field">'
                . '<label class="events_label" for="guest_' . $index . '_name">Wrangler ' . ($index + 1) . '</label>'
                . '<input type="text" class="events_input" id="guest_' . $index . '_name" name="guests[' . $index . '][name]"'
                . ' maxlength="' . EVENTS_GUEST_NAME_MAX_LENGTH . '" value="' . htmlspecialchars_uni($guest['name']) . '" />'
                . '</div>';
            if($guests_require_wwcc)
            {
                $rows .= '<div class="events_field">'
                    . '<label class="events_label" for="guest_' . $index . '_wwcc">' . $wwcc_label . '</label>'
                    . '<input type="text" class="events_input" id="guest_' . $index . '_wwcc" name="guests[' . $index . '][wwcc]"'
                    . ' maxlength="64" value="' . htmlspecialchars_uni($guest['wwcc']) . '" />'
                    . '</div>';
            }
            $rows .= '</div>';
        }

        $rsvp_body .= '<div class="signup_guests_section">'
            . '<input type="checkbox" class="signup_bring_guests" id="signup_bring_guests" name="bring_guests" value="1"'
            . ($bring_guests ? ' checked="checked"' : '') . ' aria-controls="signup_guests" />'
            . '<label class="signup_bring_guests_label" for="signup_bring_guests">I am bringing wranglers who are not on the forum</label>'
            . '<div class="signup_guests" id="signup_guests">' . $rows . '</div>'
            . '</div>';
    }
}
elseif($rsvp_step === 'prerequisites')
{
    $rsvp_page_title = 'Signup Prerequisites';
    $rsvp_intro .= '<p>Before you can sign up to <strong>' . $event_title . '</strong> we need the following details. They are saved to your profile.</p>';
    $rsvp_carried_state .= $attendance_state;

    $labels = events_prerequisite_labels();
    $asked = events_prerequisites_to_ask($missing);
    $legion_lookup = trim((string)events_get_setting('legion_api_url')) !== '';
    foreach($asked as $field => $unused)
    {
        $label = $labels[$field];
        $current = htmlspecialchars_uni($mybb->get_input($field));

        // A list-valued prerequisite gets a textarea: the costumes field holds one costume
        // per line, and a single-line input cannot express that at all - it would take the
        // first line and silently lose the rest.
        if(!empty($label['multiline']))
        {
            // .events_input only - not .events_textarea, which is the troop report's
            // 22em floor and would make a four-line costume list fill the screen.
            $control = '<textarea class="events_input" id="prereq_' . $field . '" name="' . $field . '"'
                . ' rows="4" required="required" aria-describedby="hint_' . $field . '">' . $current . '</textarea>';
        }
        else
        {
            $control = '<input type="text" class="events_input" id="prereq_' . $field . '" name="' . $field . '" value="' . $current . '"'
                . ' required="required" aria-describedby="hint_' . $field . '" />';
        }

        // Label, control, hint - each on its own line. The asterisk is decoration for
        // sighted readers; the required attribute is what actually says so, which is why
        // it is hidden from assistive technology rather than read out as "star".
        $rsvp_body .= '<div class="events_field">'
            . '<label class="events_label" for="prereq_' . $field . '">' . $label['label']
            . '<span class="events_required" aria-hidden="true">*</span></label>'
            . $control
            . '<span class="events_hint" id="hint_' . $field . '">' . $label['hint'] . '</span>'
            . ($field === 'legion_id' && $legion_lookup ? '<div class="events_legion_lookup" id="prereq_legion_id_lookup" aria-live="polite" hidden></div>' : '')
            . '</div>';
    }

    if(isset($asked['legion_id']) && $legion_lookup)
    {
        $rsvp_body .= events_legion_lookup_script();
    }

    // Being asked for costumes is a fair question, and a wall for somebody who has none
    // yet. A wrangler turns out uncostumed, so the way past is offered right here, at the
    // point they have hit the problem - the costumes step used to carry this, a step later
    // and only after the field had already stopped them. Costumes are only ever missing
    // for a trooper, so this needs no separate test for the role.
    if(isset($asked['costume']))
    {
        $rsvp_body .= '<p id="rsvp_wrangle_note" class="events_hint">No costumes to list yet? '
            . '<a href="rsvp.php?id=' . $event_id . '&amp;role=wrangler" id="rsvp_wrangle_instead">'
            . 'Sign up to wrangle instead</a> - wranglers help out without being in costume.</p>';
    }

    $rsvp_submit_label = 'Save and Continue';
}
elseif($rsvp_step === 'costumes')
{
    $rsvp_page_title = 'Select Costumes';
    $rsvp_intro .= '<p>Select the costume(s) you intend to wear at <strong>' . $event_title . '</strong>.</p>';
    $rsvp_carried_state .= $attendance_state;

    if(empty($user_costumes))
    {
        // The way out of this dead end is to wrangle instead, which needs no costume, so
        // say so rather than leaving the member with nowhere to go.
        $rsvp_body = '<p id="rsvp_no_costumes">No costumes are listed on your profile. '
            . '<a href="usercp.php?action=profile">Add your costumes</a> and then come back, or '
            . '<a href="rsvp.php?id=' . $event_id . '&amp;role=wrangler" id="rsvp_wrangle_instead">sign up to wrangle instead</a>.</p>';
    }

    $rsvp_body .= '<div class="events_options">';
    foreach($user_costumes as $index => $costume)
    {
        $checked = in_array($costume, $selected_costumes, true) ? ' checked="checked"' : '';
        $rsvp_body .= '<label class="events_option costume_option"><input type="checkbox" class="costume_checkbox" id="costume_' . $index . '" name="costumes[]" value="'
            . htmlspecialchars_uni($costume) . '"' . $checked . ' /> ' . htmlspecialchars_uni($costume) . '</label>';
    }

    // The text box sits inside the row's label, where clicking it focuses it rather than
    // toggling the box; the script ticks the box once something is typed, so nobody has
    // to do both. With the script off the box is ticked by hand and nothing is lost.
    $preapproval_after = '';
    if($preapproval_enabled)
    {
        $rsvp_body .= '<label class="events_option costume_option costume_preapproval_option">'
            . '<input type="checkbox" id="costume_preapproval" name="costume_preapproval" value="1"' . ($preapproval_chosen ? ' checked="checked"' : '') . ' /> '
            . '<span>Preapproval:</span>'
            . '<input type="text" class="events_input" id="costume_preapproval_text" name="costume_preapproval_text" maxlength="' . EVENTS_PREAPPROVAL_MAX_LENGTH . '"'
            . ' value="' . htmlspecialchars_uni($preapproval) . '" aria-label="Preapproved costume" />'
            . '</label>';

        // The requirements read like terms to accept: the post in a box of its own, and
        // the box to tick under it. They go under the costume list rather than in it, at
        // the page's full width, since the post can run long. The script shows them only
        // once a preapproval is chosen; without it they are always there, and asked about
        // only for one.
        if($preapproval_requirements)
        {
            $preapproval_after .= '<div id="costume_preapproval_requirements">'
                . '<div class="events_terms" id="costume_preapproval_terms">'
                . '<h3 class="events_terms_title"><a href="' . get_post_link((int)$preapproval_requirements['pid'], (int)$preapproval_requirements['tid']) . '#pid' . (int)$preapproval_requirements['pid'] . '">'
                . htmlspecialchars_uni($preapproval_requirements['thread_subject']) . '</a></h3>'
                . '<div class="events_terms_body">' . events_parse_description($preapproval_requirements['message']) . '</div>'
                . '</div>'
                . '<label class="events_option costume_preapproval_agree_option"><input type="checkbox" id="costume_preapproval_agree" name="costume_preapproval_agree" value="1"'
                . ($preapproval_agreed ? ' checked="checked"' : '') . ' /> '
                . 'I have followed these steps and have received confirmation of preapproval for this costume for this event</label>'
                . '</div>';
        }

        $preapproval_after .= <<<'SCRIPT'
<script type="text/javascript">
(function() {
	var box = document.getElementById('costume_preapproval');
	var text = document.getElementById('costume_preapproval_text');
	var requirements = document.getElementById('costume_preapproval_requirements');
	function update() {
		if(requirements) { requirements.hidden = !box.checked; }
	}
	text.addEventListener('input', function() { box.checked = text.value.trim() !== ''; update(); });
	box.addEventListener('change', function() { if(box.checked) { text.focus(); } update(); });
	update();
})();
</script>
SCRIPT;
    }

    $rsvp_body .= '</div>' . (empty($user_costumes) ? '' : $costumes_from_api_notice) . $preapproval_after;
}
elseif($rsvp_step === 'confirm' && $withdrawing)
{
    $rsvp_page_title = 'Withdraw Your Signup';
    $rsvp_carried_state .= $attendance_state;
    $rsvp_submit_label = 'Withdraw Signup';

    $rsvp_body = '<p><strong>Event:</strong> <span id="confirm_event">' . $event_title . '</span></p>'
        . '<p id="confirm_withdraw">You will be taken off the attendance list for this event. '
        . 'You can sign up again while signups are open.</p>';
}
elseif($rsvp_step === 'confirm')
{
    $rsvp_carried_state .= $attendance_state . events_hidden_inputs('costumes', $selected_costumes) . $preapproval_state;

    // The button says what pressing it does. Joining a waitlist is not signing up to
    // troop, and a button reading "Confirm Signup" over a full event would say it was.
    $outcomes = events_signup_place_outcomes($event, $role_days, $mybb->user['uid'], $queues);
    if($is_update)
    {
        $rsvp_page_title = 'Confirm Your Changes';
        $rsvp_submit_label = events_signup_waitlist_extent($outcomes, true) === 'none' ? 'Save Changes' : 'Save and Join the Waitlist';
    }
    else
    {
        $waitlist_extent = events_signup_waitlist_extent($outcomes);
        $rsvp_page_title = $waitlist_extent === 'all' ? 'Join the Waitlist' : 'Confirm Signup';
        $rsvp_submit_label = array(
            'none' => 'Confirm Signup',
            'some' => 'Confirm and Join the Waitlist',
            'all'  => 'Join the Waitlist',
        )[$waitlist_extent];
    }

    $rsvp_body = '<p><strong>Event:</strong> <span id="confirm_event">' . $event_title . '</span></p>';

    // The attendance step is where when and where are said, so with it skipped they are
    // said here instead.
    if($skip_attendance)
    {
        $event_when = $event_days ? events_signup_day_when(reset($event_days)) : events_signup_event_when($event);
        if($event_when !== '')
        {
            $rsvp_body .= '<p><strong>When:</strong> <span id="confirm_when">' . $event_when . '</span></p>';
        }

        $address_link = events_address_link($event['address'], 'confirm_address_link');
        if($address_link !== '')
        {
            $rsvp_body .= '<p><strong>Address:</strong> ' . $address_link . '</p>';
        }
    }

    $rsvp_body .= events_signup_summary_html($event_days, $role_days, 'confirm')
        . events_signup_waitlist_html($event_days, $outcomes, 'confirm')
        . events_rsvp_guest_summary($selected_guests,
            events_rsvp_guest_outcomes($event, $role_days, $selected_guests, $existing_guests, $queues, $mybb->user['uid']),
            'confirm_guests');

    if(!empty($signup_costumes))
    {
        $rsvp_body .= '<p><strong>Costumes:</strong> <span id="confirm_costumes">' . htmlspecialchars_uni(implode(', ', $signup_costumes)) . '</span></p>'
            . $costumes_from_api_notice;
    }

    // Said again where it matters most, right above the button: confirming here does not
    // sign anybody up with the unit that runs the event.
    $rsvp_body .= events_unit_notice_html($event, 'rsvp_unit_notice');

    // Signing up to another board's event sends that board what its coordinators need on
    // the day, which a member is told before they agree to it.
    $rsvp_unit = events_event_unit($event);
    if($rsvp_unit !== null && $rsvp_unit['mode'] === 'full')
    {
        $rsvp_body .= '<p class="events_notice" id="rsvp_connect_consent">Signing up shares your contact details with '
            . htmlspecialchars_uni($rsvp_unit['unit']) . '.</p>';
    }
}

$events_print_header = events_print_header($rsvp_page_title, array($event['title']));

eval("\$page = \"" . $templates->get("events_rsvp_form") . "\";");
output_page($page);
