<?php
/**
 * MyBB Event Plugin - Event management (CRUD) in the Admin CP
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
// Reading, validating and writing an event is shared with manage_event.php on the front
// end, so the two forms cannot disagree about what is valid. This module only renders.
require_once MYBB_ROOT . "inc/plugins/events/inc/events_form.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_attendance.php";

function events_admin_list_events()
{
    global $mybb, $db, $page;

    if(!events_is_gec())
    {
        flash_message("You do not have permission to access this page.", "error");
        admin_redirect("index.php");
    }

    $per_page = 20;
    $page_num = max(1, $mybb->get_input('page', MyBB::INPUT_INT));
    $start = ($page_num - 1) * $per_page;

    $where = "1=1";
    $status_filter = $mybb->get_input('status');
    if(in_array($status_filter, array('pending', 'live', 'archived'), true))
    {
        $where .= " AND status = '" . $db->escape_string($status_filter) . "'";
    }

    if(!events_user_can_admin($mybb->user))
    {
        $where .= " AND (gec_user_id = " . (int)$mybb->user['uid'] . " OR created_by = " . (int)$mybb->user['uid'] . ")";
    }

    $total = (int)$db->fetch_field($db->simple_select("event_plugin_events", "COUNT(*) AS total", $where), "total");

    $query = $db->query("
        SELECT e.*, u.username AS gec_username,
               (SELECT COUNT(*) FROM " . TABLE_PREFIX . "event_plugin_rsvps r WHERE r.event_id = e.id AND r.role = 'trooper' AND r.status = 'attending') AS rsvp_count,
           (SELECT COUNT(*) FROM " . TABLE_PREFIX . "event_plugin_rsvps r WHERE r.event_id = e.id AND r.role = 'wrangler' AND r.status = 'attending') AS wrangler_count,
           (SELECT COUNT(*) FROM " . TABLE_PREFIX . "event_plugin_rsvps r WHERE r.event_id = e.id AND r.role = 'attendee' AND r.status = 'attending') AS attendee_count
        FROM " . TABLE_PREFIX . "event_plugin_events e
        LEFT JOIN " . TABLE_PREFIX . "users u ON e.gec_user_id = u.uid
        WHERE {$where}
        ORDER BY e.start_date DESC
        LIMIT {$start}, {$per_page}
    ");

    $has_regions = events_has_regions();

    $table = new Table;
    $table->construct_header("Title", array("width" => "24%"));
    $table->construct_header("Status", array("width" => "8%"));
    $table->construct_header("Type", array("width" => "7%"));
    if($has_regions)
    {
        $table->construct_header("Region", array("width" => "9%"));
    }
    $table->construct_header("Starts", array("width" => "13%"));
    $table->construct_header("Troopers", array("width" => "7%"));
    $table->construct_header("Wranglers", array("width" => "7%"));
    $table->construct_header("Attendees", array("width" => "7%"));
    $table->construct_header("Coordinator", array("width" => "10%"));
    $table->construct_header("Actions", array("width" => "8%", "class" => "align_center"));

    $types = events_event_types();

    while($event = $db->fetch_array($query))
    {
        // Another board's event, published here: it says whose.
        $unit = events_connect_is_mirror($event) ? events_connect_mirror_unit($event) : null;
        $table->construct_cell("<a href=\"" . $mybb->settings['bburl'] . "/event.php?id=" . (int)$event['id'] . "\">" . htmlspecialchars_uni($event['title']) . "</a>"
            . ($unit ? "<br /><small class=\"connect_mirror_unit\">Run by " . htmlspecialchars_uni($unit['unit']) . "</small>" : ""));
        $table->construct_cell("<span class=\"event_status_" . htmlspecialchars_uni($event['status']) . "\">" . ucfirst($event['status']) . "</span>");
        $table->construct_cell($types[events_event_type($event)]);
        if($has_regions)
        {
            $table->construct_cell(htmlspecialchars_uni($event['region']));
        }
        $table->construct_cell(events_format_date($event['start_date']));

        // A count for a role the event does not take would read as nobody having signed up
        // to it, rather than as a role it does not have.
        $roles = events_event_roles($event);
        foreach(array('trooper' => 'rsvp_count', 'wrangler' => 'wrangler_count', 'attendee' => 'attendee_count') as $role => $column)
        {
            $table->construct_cell(in_array($role, $roles, true) ? (int)$event[$column] : '-');
        }
        $table->construct_cell(htmlspecialchars_uni((string)$event['gec_username']));

        $popup = new PopupMenu("event_" . $event['id'], "Actions");

        // Only the board that runs it can change it; this one can take it off.
        if(events_connect_is_mirror($event))
        {
            $popup->add_item("View RSVPs", "index.php?module=events&amp;action=rsvps&amp;event_id=" . $event['id']);
            $popup->add_item("Remove from This Board", "index.php?module=events&amp;action=connect&amp;connect_action=remove_mirror&amp;mirror=" . (int)$event['connect_mirror_id']);
            $table->construct_cell($popup->fetch(), array("class" => "align_center"));
            $table->construct_row();
            continue;
        }

        $popup->add_item("Edit", "index.php?module=events&amp;action=edit&amp;id=" . $event['id']);
        $popup->add_item("View RSVPs", "index.php?module=events&amp;action=rsvps&amp;event_id=" . $event['id']);

        if($event['status'] === 'pending')
        {
            $popup->add_item("Make Live", "index.php?module=events&amp;action=status&amp;id=" . $event['id'] . "&amp;status=live&amp;my_post_key=" . $mybb->post_code);
        }
        elseif($event['status'] === 'live')
        {
            $popup->add_item("Archive", "index.php?module=events&amp;action=status&amp;id=" . $event['id'] . "&amp;status=archived&amp;my_post_key=" . $mybb->post_code);
        }
        else
        {
            $popup->add_item("Make Live", "index.php?module=events&amp;action=status&amp;id=" . $event['id'] . "&amp;status=live&amp;my_post_key=" . $mybb->post_code);
        }

        $popup->add_item("Delete", "index.php?module=events&amp;action=delete&amp;id=" . $event['id'] . "&amp;my_post_key=" . $mybb->post_code, "return confirm('Are you sure you want to delete this event? Its announcement thread and every reply in it will be deleted too.');");

        $table->construct_cell($popup->fetch(), array("class" => "align_center"));
        $table->construct_row();
    }

    if($table->num_rows() == 0)
    {
        $table->construct_cell("No events found.", array("colspan" => 10));
        $table->construct_row();
    }

    $table->output("Events");

    echo draw_admin_pagination($page_num, $per_page, $total, "index.php?module=events&amp;page=");
    echo "<br /><a href=\"index.php?module=events&amp;action=add\" class=\"button\" id=\"events_add_button\">Add New Event</a>";
}

function events_admin_edit_event()
{
    global $mybb, $db, $page;

    $event_id = $mybb->get_input('id', MyBB::INPUT_INT);
    $is_edit = $event_id > 0;
    $event = array();

    if($is_edit)
    {
        $event = events_get_event($event_id);
        if(!$event)
        {
            flash_message("Event not found.", "error");
            admin_redirect("index.php?module=events");
        }

        if(!events_is_event_gec($event_id))
        {
            flash_message("You do not have permission to edit this event.", "error");
            admin_redirect("index.php?module=events");
        }

        events_admin_refuse_mirror($event);
    }
    elseif(!events_is_gec())
    {
        flash_message("You do not have permission to create events.", "error");
        admin_redirect("index.php?module=events");
    }

    $errors = array();
    $values = events_event_form_values($event);
    $preview = '';
    $day_change = null;

    if($mybb->request_method === "post")
    {
        // Re-rendering from the submitted values rather than from the database is what
        // puts a failed submit back on screen as it was typed.
        $values = events_event_form_input();

        // Preview comes straight back with the form, the way MyBB's own Preview Post
        // does, and validates nothing: nothing is being saved, and a form half filled in
        // is the normal state to preview a description from.
        if(events_is_description_preview())
        {
            $preview = events_description_preview($values['description']);
        }
        else
        {
            $errors = events_validate_event_input($values, $event);

            // Removing days that members are signed up for cancels their signups, so the
            // form comes back once to say who, and saves only when that is confirmed.
            $day_change = empty($errors) ? events_day_change_to_confirm($is_edit ? $event_id : 0, $values) : null;

            if(empty($errors) && $day_change === null)
            {
                $thread_error = null;
                $cancelled = 0;
                $withdrawn = 0;
                $promoted = 0;
                $demoted = 0;
                $log_before = $is_edit ? events_event_log_state($event_id) : array();
                $saved_id = events_save_event($is_edit ? $event_id : 0, $values, $mybb->user['uid'], $thread_error, $cancelled, $withdrawn, $promoted, $demoted);
                events_log_event_save($saved_id, $log_before, false);

                $message = $is_edit ? "Event updated successfully." : "Event created successfully.";
                if($cancelled > 0)
                {
                    $message .= " " . $cancelled . ($cancelled === 1 ? " signup was" : " signups were")
                        . " cancelled and the members sent a PM.";
                }
                if($withdrawn > 0)
                {
                    $message .= " " . $withdrawn . ($withdrawn === 1 ? " excluded member's signup was" : " excluded members' signups were")
                        . " withdrawn.";
                }
                $message .= events_waitlist_save_message($promoted, $demoted);
                if($thread_error !== null)
                {
                    // The event saved; only its announcement did not.
                    flash_message($message . " " . $thread_error, "error");
                }
                else
                {
                    flash_message($message, "success");
                }
                admin_redirect("index.php?module=events");
            }
        }
    }

    echo $preview;

    if(!empty($errors))
    {
        // The validator's messages are plain text and quote what was posted;
        // output_inline_error() prints them as they are.
        $page->output_inline_error(array_map('htmlspecialchars_uni', $errors));
    }

    // The event's stored coordinator rather than the posted one: a forged uid that failed
    // validation should not earn itself a place on the list when the form comes back.
    $coordinators = events_coordinator_choices(array(
        $mybb->user['uid'],
        isset($event['gec_user_id']) ? $event['gec_user_id'] : 0,
    ));

    $form = new Form("index.php?module=events&amp;action=" . ($is_edit ? "edit&amp;id=" . $event_id : "add"), "post");

    // After the form has opened, because its button is a submit of the whole form.
    if($day_change !== null)
    {
        echo '<div class="alert" id="event_day_change_warning">'
            . events_day_change_warning($day_change, 'submit_button') . '</div>';
    }

    $container = new FormContainer($is_edit ? "Edit Event" : "Add Event");
    $container->output_row("Title", "The event's name", $form->generate_text_box("title", $values['title'], array("id" => "title", "maxlength" => EVENTS_TITLE_MAX_LENGTH)), "title");
    // The description is BBCode, so it gets the board's own editor - see
    // events_description_editor(). The markup goes after the box it binds to, which is
    // where MyBB puts it in its own posting templates and in the Admin CP's signature box.
    $container->output_row(
        "Description",
        "Shown on the event page and in the announcement thread. BBCode and smilies work here the same way they do in a post.",
        $form->generate_text_area("description", $values['description'], array(
            "id" => "description",
            "class" => "events_admin_description",
            // The height the editor is built at: sceditor takes the bound box's rendered
            // size, so the rows are what say how tall it comes up, here and with the
            // editor turned off alike.
            "rows" => 18,
        )) . events_description_editor("description"),
        "description"
    );
    // The maximums below are for one type or the other, and events-admin.css hides the
    // other type's off this select - see the events_type_* row classes.
    $container->output_row("Type", "", $form->generate_select_box("event_type", events_event_types(), $values['event_type'], array("id" => "event_type")), "event_type");
    $container->output_row("Status", "Pending events are only visible to coordinators; setting an event live posts its announcement thread", $form->generate_select_box("status", events_event_statuses(), $values['status'], array("id" => "status")), "status");
    // generate_select_box() interpolates both the value and the label straight into the
    // markup, and a region name is free text. It matches the selected value against the
    // keys as they are, so that is escaped too; the browser decodes it again on submit.
    $region_choices = array();
    foreach(events_regions() as $region)
    {
        $region_choices[htmlspecialchars_uni($region)] = htmlspecialchars_uni($region);
    }
    if($region_choices)
    {
        $container->output_row("Region", "Used by the region filter", $form->generate_select_box("region", $region_choices, htmlspecialchars_uni((string)$values['region']), array("id" => "region")), "region");
    }
    // See manage_event.php.
    if(events_unit_regions())
    {
        // Written by hand: generate_text_box() can set an id and a class and nothing else.
        $container->output_row("Signup Sheet", "The running unit's own signup thread for this event",
            '<input type="text" class="text_input" name="external_signup_url" id="external_signup_url"'
                . ' value="' . htmlspecialchars_uni($values['external_signup_url']) . '"'
                . ' maxlength="' . EVENTS_SIGNUP_URL_MAX_LENGTH . '" inputmode="url" placeholder="https://" />',
            "external_signup_url", array(), array("id" => "row_external_signup_url"));
    }
    $container->output_row("Address", "Optional. Where the event happens; shown as a Google Maps link on the event pages and in the announcement thread", $form->generate_text_box("address", $values['address'], array("id" => "address", "maxlength" => 255)), "address");
    // The date boxes are not generate_text_box(): it can set a class, an id and a style and
    // nothing else, so it cannot produce the time input beside each one. events_datetime_field()
    // renders both halves for the Admin CP and the front end alike, wearing whichever form's
    // class it is handed - MyBB's own .text_input here.
    $date_options = array("input_class" => "text_input");
    $container->output_row("Start Date", "When the event itself begins. Pick a date from the calendar, or type it as YYYY-MM-DD.", events_datetime_field("start_date", "start_date", $values['start_date'], $date_options + array("required" => true, "time_required" => true, "label" => "Start")), "start_date");
    $container->output_row("Arrival Time", "Optional. No later than the start time.", events_arrival_field("arrival_time", $values['arrival_time'], array("input_class" => "text_input")), "arrival_time");
    $container->output_row("End Date", "When it finishes. Signups close here when no cutoff is set below.", events_datetime_field("end_date", "end_date", $values['end_date'], $date_options + array("required" => true, "time_required" => true, "label" => "End")), "end_date");
    $container->output_row("Signup Cutoff", "Optional. RSVPs close at this time; leave blank to keep them open until the event ends.", events_datetime_field("signup_cutoff", "signup_cutoff", $values['signup_cutoff'], $date_options + array("label" => "Signup cutoff")), "signup_cutoff");
    $max_hint = "Optional. Leave empty for no limit. On an event of several days it applies to each day. Once it is reached, new signups join a waitlist and are given places in signup order as they free up.";
    $container->output_row("Maximum Troopers", $max_hint, $form->generate_text_box("max_troopers", $values['max_troopers'], array("id" => "max_troopers")), "max_troopers", array(), array("class" => "events_type_troop"));
    $container->output_row("Maximum Wranglers", $max_hint, $form->generate_text_box("max_wranglers", $values['max_wranglers'], array("id" => "max_wranglers")), "max_wranglers", array(), array("class" => "events_type_troop"));
    $container->output_row("Maximum Attendees", $max_hint, $form->generate_text_box("max_attendees", $values['max_attendees'], array("id" => "max_attendees")), "max_attendees", array(), array("class" => "events_type_social"));
    if(events_wwcc_enabled())
    {
        $wwcc_name = htmlspecialchars_uni(events_wwcc_name());
        $container->output_row("Requires " . $wwcc_name, "Attendees must have a " . $wwcc_name . " on file", $form->generate_check_box("requires_wwcc", 1, "This event requires a " . $wwcc_name, array("id" => "requires_wwcc", "checked" => !empty($values['requires_wwcc']))), "requires_wwcc");
    }
    $container->output_row("Props", "", $form->generate_check_box("props_allowed", 1, "Blasters and other hand-held props (e.g. lightsabers) are allowed", array("id" => "props_allowed", "checked" => !empty($values['props_allowed']))), "props_allowed", array(), array("class" => "events_type_troop"));
    if(events_guests_enabled())
    {
        $container->output_row("Invited Wranglers", "", $form->generate_check_box("guests_allowed", 1, "Members can invite additional wranglers", array("id" => "guests_allowed", "checked" => !empty($values['guests_allowed']))), "guests_allowed", array(), array("class" => "events_type_troop"));
    }
    $container->output_row("Coordinator", "The member who manages this event", $form->generate_select_box("gec_user_id", events_coordinator_select_options($coordinators), $values['gec_user_id'], array("id" => "gec_user_id")), "gec_user_id");
    $container->output_row("Point of Contact", "Optional. Who attendees should contact about the event - yourself, or anybody signed up to it. Shown on the event page, and can open the attendance sheet.", $form->generate_select_box("poc_user_id", events_poc_options($event), $values['poc_user_id'], array("id" => "poc_user_id")), "poc_user_id");

    // Event days: one row per day between the start and end dates, worked out rather than
    // typed, and nothing at all for a single-day event - see events_event_days_grid().
    //
    // It sits in the main container rather than one of its own so that the whole row can
    // be hidden: a FormContainer of its own would leave an empty "Event Days" box behind.
    $days_grid = events_event_days_grid($values, array(
        'container_id' => 'event_days_grid',
        'start_input'  => 'start_date',
        'end_input'    => 'end_date',
        'arrival_input' => 'arrival_time',
        'id_prefix'    => 'event_day_',
        'input_class'  => 'text_input',
    ));

    // The heading goes inside the cell rather than being output_row()'s title, because the
    // whole section has to be hideable and Table::construct_row() will not carry a style
    // onto the <tr> - a row with a heading and nothing under it is worse than no row.
    $container->output_row("", "", '<div data-events-day-section="1"'
        . ($days_grid['rows'] ? '' : ' style="display: none;"') . '>'
        . '<label>Event Days</label>'
        . '<div class="description">The hours the event runs on each of its days (HH:MM:SS).'
        . ' Leave a day blank to run it in full.</div>'
        . $days_grid['html']
        . '</div>');
    $container->end();

    // Not generate_text_box(): the field is a tag input built around the box that posts -
    // see events_exclusions_field() - and the search it types against is reached by a path
    // that differs between here and the board.
    $exclusions_container = new FormContainer("Excluded Members");
    $exclusions_container->output_row(
        "Excluded Members",
        "Start typing a username and pick from the list. These members cannot see the event, and any signup they already have is withdrawn.",
        events_exclusions_field($values['exclusions'], array(
            'id'          => 'exclusions',
            'input_class' => 'text_input',
            'search_url'  => '../xmlhttp.php?action=get_users&search_type=2',
        )),
        "exclusions"
    );
    $exclusions_container->end();

    // Garrison Connect: whether the event goes to each connected board - the same setting
    // as the Send column on that connection's page.
    $connect_peers = events_event_connect_peers();
    if($connect_peers)
    {
        $connect_container = new FormContainer("Garrison Connect");
        foreach($connect_peers as $peer_id => $peer)
        {
            $connect_container->output_row(
                htmlspecialchars_uni($peer['unit_name']),
                htmlspecialchars_uni(events_event_connect_send_note($is_edit ? $event_id : 0, $peer_id)),
                $form->generate_select_box("connect_send[" . (int)$peer_id . "]",
                    array_map('htmlspecialchars_uni', events_event_connect_send_options($peer)),
                    isset($values['connect_send'][$peer_id]) ? $values['connect_send'][$peer_id] : 'auto',
                    array("id" => "connect_send_" . (int)$peer_id)),
                "connect_send_" . (int)$peer_id
            );
        }
        $connect_container->end();
    }

    // Preview is an ordinary submit rather than anything scripted: it posts the form and
    // the page comes back with the rendered description above it, so it works with the
    // editor turned off and with no JavaScript at all.
    //
    // Written out rather than generated because it needs formnovalidate, which
    // generate_submit_button() has no option for - see events_is_description_preview()
    // for why the button must not be held up by the form's required dates. It wears
    // MyBB's own .submit_button so it reads as the button beside it.
    $buttons = array(
        $form->generate_submit_button($is_edit ? "Update Event" : "Create Event"),
        '<input type="submit" class="submit_button" name="preview_description"'
            . ' id="events_preview_button" value="Preview" formnovalidate="formnovalidate" />',
    );
    $form->output_submit_wrapper($buttons);
    $form->end();

    // Keeps the day rows in step with the dates as they are picked, so a three-day event
    // can be created in one pass rather than saved and then reopened, and turns the
    // excluded members box into a tag input.
    echo events_datepicker_assets('../jscripts/events/');
    echo events_tag_field_assets('../jscripts/events/');
    echo events_datepicker_script();
    echo events_event_days_script();
    echo events_tag_field_script();
    echo events_signup_url_script('region', 'row_external_signup_url');
}

/**
 * Move an event between pending / live / archived.
 */
function events_admin_set_status()
{
    global $mybb, $db, $lang;

    // In the Admin CP verify_post_check() *returns* false rather than erroring, so the
    // result has to be acted on - calling it bare checks nothing at all. Status and
    // delete are both GET links carrying the key, which is exactly the shape somebody
    // can be sent as a link, so this is the whole guard on either of them.
    if(!verify_post_check($mybb->get_input('my_post_key')))
    {
        flash_message($lang->invalid_post_verify_key2, 'error');
        admin_redirect("index.php?module=events");
    }

    $event_id = $mybb->get_input('id', MyBB::INPUT_INT);
    $status = $mybb->get_input('status');

    if(!in_array($status, array('pending', 'live', 'archived'), true))
    {
        flash_message("Invalid status.", "error");
        admin_redirect("index.php?module=events");
    }

    $event = events_get_event($event_id);
    if(!$event)
    {
        flash_message("Event not found.", "error");
        admin_redirect("index.php?module=events");
    }

    if(!events_is_event_gec($event_id))
    {
        flash_message("You do not have permission to change this event.", "error");
        admin_redirect("index.php?module=events");
    }

    events_admin_refuse_mirror($event);

    $db->update_query("event_plugin_events", array(
        'status'     => $db->escape_string($status),
        'updated_at' => $db->escape_string(events_date('Y-m-d H:i:s')),
    ), "id = " . $event_id);

    events_log_action('status', array($event_id, $event['title'], $status));

    // An event reaches "live" from here as often as it does from the form, and that is
    // the point at which it is announced.
    $thread_error = null;
    events_sync_event_thread($event_id, $thread_error);
    events_connect_event_changed($event_id);

    if($thread_error !== null)
    {
        flash_message("Event is now " . $status . ". " . $thread_error, "error");
        admin_redirect("index.php?module=events");
    }

    flash_message("Event is now " . $status . ".", "success");
    admin_redirect("index.php?module=events");
}

function events_admin_delete_event()
{
    global $mybb, $db, $lang;

    // See events_admin_set_status(): the return value is the check.
    if(!verify_post_check($mybb->get_input('my_post_key')))
    {
        flash_message($lang->invalid_post_verify_key2, 'error');
        admin_redirect("index.php?module=events");
    }

    $event_id = $mybb->get_input('id', MyBB::INPUT_INT);
    $event = events_get_event($event_id);

    if(!$event)
    {
        flash_message("Event not found.", "error");
        admin_redirect("index.php?module=events");
    }

    if(!events_is_event_gec($event_id))
    {
        flash_message("You do not have permission to delete this event.", "error");
        admin_redirect("index.php?module=events");
    }

    events_admin_refuse_mirror($event);

    events_delete_event($event_id);

    events_log_action('delete', array($event_id, $event['title']));

    // Every board it was published to takes it down.
    events_connect_event_changed($event_id);

    flash_message("Event deleted successfully.", "success");
    admin_redirect("index.php?module=events");
}

/**
 * Turn away a change to an event another board publishes here: it is theirs, and changing
 * it is done on their board. Taking it off this one is the Garrison Connect tab's Remove.
 *
 * @param array $event
 */
function events_admin_refuse_mirror(array $event)
{
    if(events_connect_is_mirror($event))
    {
        flash_message(htmlspecialchars_uni(events_connect_mirror_refusal($event)), "error");
        admin_redirect("index.php?module=events");
    }
}
