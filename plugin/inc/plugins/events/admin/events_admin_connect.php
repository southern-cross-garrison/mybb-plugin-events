<?php
/**
 * MyBB Event Plugin - Garrison Connect in the Admin CP
 *
 * One tab, with its pages picked by connect_action: the overview (who this board is, the
 * requests waiting on it, its connections, the block list), editing who this board is,
 * connecting to a board, reviewing a request, and a connection's own page. Every change is
 * a POST checked against the post key; a button that leads to one opens a page with the
 * form on it, never acts on its own.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_handshake.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_units.php";

/**
 * @return string
 */
function events_admin_connect_url($connect_action = '', array $params = array())
{
    $url = "index.php?module=events&action=connect";
    if($connect_action !== '')
    {
        $params = array('connect_action' => $connect_action) + $params;
    }
    foreach($params as $name => $value)
    {
        $url .= "&" . $name . "=" . rawurlencode((string)$value);
    }

    return $url;
}

/**
 * Send the browser somewhere with a message.
 *
 * @param string $message Escaped
 * @param string $type success or error
 * @param string $connect_action
 * @param array $params
 */
function events_admin_connect_redirect($message, $type = 'success', $connect_action = '', array $params = array())
{
    flash_message($message, $type);
    admin_redirect(events_admin_connect_url($connect_action, $params));
}

function events_admin_connect()
{
    global $mybb, $page;

    if(!events_user_can_admin($mybb->user))
    {
        flash_message("You do not have permission to access this page.", "error");
        admin_redirect("index.php?module=events");
    }

    $connect_action = $mybb->get_input('connect_action');

    if($mybb->request_method == "post")
    {
        if(!verify_post_check($mybb->get_input('my_post_key'), true))
        {
            events_admin_connect_redirect("That form has expired. Please try again.", "error");
        }

        switch($connect_action)
        {
            case 'identity':
                events_admin_connect_save_identity();
                return;
            case 'self_check':
                events_admin_connect_self_check();
                return;
            case 'new':
                events_admin_connect_new_post();
                return;
            case 'approve':
                events_admin_connect_approve();
                return;
            case 'reject':
                events_admin_connect_reject();
                return;
            case 'check':
                events_admin_connect_check();
                return;
            case 'cancel':
                events_admin_connect_cancel();
                return;
            case 'sever':
                events_admin_connect_sever();
                return;
            case 'unblock':
                events_admin_connect_unblock();
                return;
        }

        if(events_admin_connect_publish_post($connect_action))
        {
            return;
        }
    }

    switch($connect_action)
    {
        case 'identity':
            events_admin_connect_identity_page();
            break;
        case 'new':
            events_admin_connect_new_page();
            break;
        case 'review':
        case 'view':
            events_admin_connect_view_page();
            break;
        case 'sever':
            events_admin_connect_sever_page();
            break;
        case 'remove_mirror':
            events_admin_connect_remove_page();
            break;
        default:
            events_admin_connect_overview();
            break;
    }
}

/**
 * An absolute time for the Admin CP, in the viewer's own zone - these are moments, not an
 * event's wall clock.
 *
 * @param int $timestamp
 * @return string
 */
function events_admin_connect_time($timestamp)
{
    global $mybb;

    if(!(int)$timestamp)
    {
        return '-';
    }

    return my_date($mybb->settings['dateformat'], (int)$timestamp) . ", " . my_date($mybb->settings['timeformat'], (int)$timestamp);
}

/**
 * A one-button form that POSTs to this tab.
 *
 * @param string $connect_action
 * @param string $label
 * @param array $fields
 * @param array $attributes On the button: 'class' (in place of MyBB's "submit_button"), 'id', data-*
 * @return string
 */
function events_admin_connect_button($connect_action, $label, array $fields = array(), array $attributes = array())
{
    global $mybb;

    $html = '<form action="' . events_admin_connect_url($connect_action) . '" method="post" class="events_inline_form">'
        . '<input type="hidden" name="my_post_key" value="' . $mybb->post_code . '" />';
    foreach($fields as $name => $value)
    {
        $html .= '<input type="hidden" name="' . htmlspecialchars_uni($name) . '" value="' . htmlspecialchars_uni((string)$value) . '" />';
    }

    return $html . events_admin_connect_submit($label, $attributes) . '</form>';
}

/**
 * A button that opens one of this tab's pages. A GET form rather than a link dressed as a
 * button, since MyBB styles input.submit_button and not a link.
 *
 * @param string $connect_action
 * @param string $label
 * @param array $params
 * @param array $attributes As events_admin_connect_button()
 * @return string
 */
function events_admin_connect_link_button($connect_action, $label, array $params = array(), array $attributes = array())
{
    $fields = array('module' => 'events', 'action' => 'connect');
    if($connect_action !== '')
    {
        $fields['connect_action'] = $connect_action;
    }

    $html = '<form action="index.php" method="get" class="events_inline_form">';
    foreach($fields + $params as $name => $value)
    {
        $html .= '<input type="hidden" name="' . htmlspecialchars_uni($name) . '" value="' . htmlspecialchars_uni((string)$value) . '" />';
    }

    return $html . events_admin_connect_submit($label, $attributes) . '</form>';
}

/**
 * @param string $label
 * @param array $attributes
 * @return string
 */
function events_admin_connect_submit($label, array $attributes)
{
    if(!isset($attributes['class']))
    {
        $attributes['class'] = 'submit_button';
    }

    $html = '<input type="submit" value="' . htmlspecialchars_uni($label) . '"';
    foreach($attributes as $name => $value)
    {
        $html .= ' ' . htmlspecialchars_uni($name) . '="' . htmlspecialchars_uni((string)$value) . '"';
    }

    return $html . ' />';
}

/**
 * The words for a connection's status, from this board's side.
 *
 * @param array $peer
 * @return string Unescaped
 */
function events_admin_connect_status_label(array $peer)
{
    switch($peer['status'])
    {
        case 'requested':
            return "Waiting for them";
        case 'awaiting':
            return "Waiting for you";
        case 'approved':
            return "Approved, connecting";
        case 'active':
            return "Connected";
        case 'rejected':
            return $peer['ended_by'] === 'us'
                ? ($peer['reject_permanent'] ? "Rejected and blocked" : "Rejected")
                : "Rejected by them";
        case 'cancelled':
            return $peer['ended_by'] === 'us' ? "Withdrawn" : "Withdrawn by them";
        case 'expired':
            return "Expired";
        case 'severed':
            return $peer['ended_by'] === 'us' ? "Disconnected" : "Disconnected by them";
    }

    return ucfirst($peer['status']);
}

/**
 * The connection named by the request's id, or back to the overview.
 *
 * @return array
 */
function events_admin_connect_peer_from_input()
{
    global $mybb;

    $peer = events_connect_peer($mybb->get_input('id', MyBB::INPUT_INT));
    if(!$peer)
    {
        events_admin_connect_redirect("That connection no longer exists.", "error");
    }

    return $peer;
}

// ---------------------------------------------------------------------------
// The overview
// ---------------------------------------------------------------------------

function events_admin_connect_overview()
{
    global $db;

    $problems = events_connect_setup_problems();

    if($problems)
    {
        echo '<div class="alert">' . implode('<br />', array_map('htmlspecialchars_uni', $problems)) . '</div>';
    }

    events_admin_connect_garrison_summary($problems);
    events_admin_connect_requests_table();
    events_admin_connect_connections_table($problems);

    $query = $db->simple_select("event_plugin_connect_peers", "*", "status IN ('rejected', 'cancelled', 'expired', 'severed')",
        array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 50));
    if($db->num_rows($query))
    {
        $table = new Table;
        $table->construct_header("Garrison");
        $table->construct_header("Address");
        $table->construct_header("Status", array("width" => "20%"));
        $table->construct_header("Ended", array("width" => "18%"));
        while($peer = $db->fetch_array($query))
        {
            $table->construct_cell(events_admin_connect_peer_link($peer));
            $table->construct_cell(htmlspecialchars_uni($peer['address']));
            $table->construct_cell(htmlspecialchars_uni(events_admin_connect_status_label($peer)));
            $table->construct_cell(events_admin_connect_time($peer['ended_at']));
            $table->construct_row();
        }
        echo '<div id="connect_history">';
        $table->output("History");
        echo '</div>';
    }

    $query = $db->simple_select("event_plugin_connect_blocks", "*", "", array('order_by' => 'blocked_at', 'order_dir' => 'DESC'));
    if($db->num_rows($query))
    {
        $table = new Table;
        $table->construct_header("Garrison");
        $table->construct_header("Address");
        $table->construct_header("Blocked", array("width" => "18%"));
        $table->construct_header("", array("width" => "22%", "class" => "align_center"));
        while($block = $db->fetch_array($query))
        {
            $table->construct_cell(htmlspecialchars_uni($block['unit_name']));
            $table->construct_cell(htmlspecialchars_uni($block['address']));
            $table->construct_cell(events_admin_connect_time($block['blocked_at']));
            $table->construct_cell(events_admin_connect_button('unblock', "Unblock", array('address' => $block['address'])), array("class" => "align_center"));
            $table->construct_row();
        }
        echo '<div id="connect_blocked">';
        $table->output("Blocked Boards");
        echo '</div>';
    }
}

/**
 * A connection's name, linking to its page - or, for a request waiting on this board, to
 * the page that answers it.
 *
 * @param array $peer
 * @return string
 */
function events_admin_connect_peer_link(array $peer)
{
    $name = htmlspecialchars_uni($peer['unit_name'] !== '' ? $peer['unit_name'] : $peer['address']);
    $view = events_admin_connect_url($peer['status'] === 'awaiting' ? 'review' : 'view', array('id' => $peer['id']));

    return '<a href="' . htmlspecialchars_uni($view) . '">' . $name . '</a>';
}

/**
 * This board's copy of a connection's logo, or nothing.
 *
 * @param array $peer
 * @return string
 */
function events_admin_connect_peer_logo(array $peer)
{
    if(empty($peer['logo']))
    {
        return '';
    }

    return '<img src="' . htmlspecialchars_uni(events_unit_logo_url($peer['logo'])) . '" class="events_connect_peer_logo"'
        . ' id="connect_peer_logo_' . (int)$peer['id'] . '" alt="" />';
}

/**
 * What this board is known by elsewhere, to read rather than to change: it is set once and
 * rarely touched, so the form is a page of its own behind Edit.
 *
 * @param array $problems From events_connect_setup_problems()
 */
function events_admin_connect_garrison_summary(array $problems)
{
    $actions = '';
    // Not while something stops this board connecting at all: the answer is already above.
    if(!$problems)
    {
        $actions .= events_admin_connect_button('self_check', "Test this board's address", array(),
            array('class' => 'events_link_button', 'id' => 'connect_self_check'));
    }
    $actions .= events_admin_connect_link_button('identity', "Edit", array(), array('id' => 'connect_edit_identity'));

    $logo = events_connect_unit_logo();
    $logo_html = $logo !== ''
        ? '<img src="' . htmlspecialchars_uni(events_unit_logo_url($logo)) . '" class="events_connect_logo" id="connect_logo" alt="" />'
        : '<span class="events_connect_logo events_connect_logo_none" id="connect_logo_none">No logo</span>';

    $name = events_connect_unit_name();
    $address = events_connect_self_address();
    $cells = array(
        'Garrison Name'   => $name !== '' ? htmlspecialchars_uni($name) : '<em>None</em>',
        'Address'         => $address !== '' ? htmlspecialchars_uni($address) : '<em>None: your board URL is not https.</em>',
        'Accept Requests' => events_connect_accepting() ? 'Yes' : 'No',
    );

    $facts = '';
    foreach($cells as $label => $value)
    {
        $facts .= '<div class="events_connect_fact"><span class="events_connect_fact_label">' . $label . '</span>'
            . '<span class="events_connect_fact_value">' . $value . '</span></div>';
    }

    echo '<div id="connect_garrison" class="events_connect_section events_connect_garrison">'
        . '<div class="border_wrapper">'
        . '<div class="title"><span>This Garrison</span><span class="events_connect_title_actions">' . $actions . '</span></div>'
        . '<div class="events_connect_summary">'
        . '<div class="events_connect_logo_cell">' . $logo_html . '<span class="events_connect_muted">Shown on events you share with other boards.</span></div>'
        . $facts
        . '</div></div></div>';
}

/**
 * Requests other boards have made of this one, answered from here.
 */
function events_admin_connect_requests_table()
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_peers", "*", "status = 'awaiting'",
        array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 50));
    $count = $db->num_rows($query);
    if(!$count)
    {
        return;
    }

    $table = new Table;
    $table->construct_header("Garrison");
    $table->construct_header("Address");
    $table->construct_header("Requested", array("width" => "18%"));
    $table->construct_header("", array("width" => "30%", "class" => "align_center"));

    while($peer = $db->fetch_array($query))
    {
        $review = array('id' => $peer['id']);
        $actions = events_admin_connect_button('approve', "Approve", $review, array('class' => 'submit_button button_yes'))
            . ' ' . events_admin_connect_link_button('review', "Reject…", $review, array(
                'class'        => 'submit_button button_no events_connect_reject_open',
                'data-id'      => (int)$peer['id'],
                'data-name'    => $peer['unit_name'] !== '' ? $peer['unit_name'] : $peer['address'],
                'data-address' => $peer['address'],
            ))
            . ' ' . events_admin_connect_link_button('review', "Details", $review);

        $table->construct_cell('<span class="events_connect_peer">' . events_admin_connect_peer_logo($peer) . events_admin_connect_peer_link($peer) . '</span>');
        $table->construct_cell(htmlspecialchars_uni($peer['address']));
        $table->construct_cell(events_admin_connect_time($peer['requested_at']));
        $table->construct_cell($actions, array("class" => "align_center"));
        $table->construct_row(array('id' => 'connect_request_' . (int)$peer['id'], 'class' => 'events_connect_waiting'));
    }

    echo '<div id="connect_requests" class="events_connect_section">';
    $table->output('<span>Requests waiting for you <span class="events_connect_count">' . (int)$count . '</span></span>');
    echo '</div>';

    events_admin_connect_reject_modal();
}

/**
 * The boards this one is connected to, or has asked to be.
 *
 * @param array $problems From events_connect_setup_problems()
 */
function events_admin_connect_connections_table(array $problems)
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_peers", "*",
        "status IN ('active', 'approved') OR (status = 'requested' AND direction = 'outgoing')",
        array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 50));

    $table = new Table;
    $table->construct_header("Garrison");
    $table->construct_header("Address");
    $table->construct_header("Status", array("width" => "20%"));
    $table->construct_header("Since", array("width" => "18%"));
    $table->construct_header("", array("width" => "22%", "class" => "align_center"));

    while($peer = $db->fetch_array($query))
    {
        $table->construct_cell(events_admin_connect_peer_link($peer));
        $table->construct_cell(htmlspecialchars_uni($peer['address']));

        $status = htmlspecialchars_uni(events_admin_connect_status_label($peer));
        if($peer['last_error'] !== '')
        {
            $status .= '<br /><small>' . htmlspecialchars_uni($peer['last_error']) . '</small>';
        }
        $table->construct_cell($status);
        $table->construct_cell(events_admin_connect_time($peer['status'] === 'active' ? $peer['activated_at'] : $peer['requested_at']));

        $actions = '';
        if($peer['status'] === 'requested')
        {
            $actions = events_admin_connect_button('check', "Check now", array('id' => $peer['id']))
                . ' ' . events_admin_connect_button('cancel', "Withdraw", array('id' => $peer['id']));
        }
        elseif($peer['status'] === 'approved')
        {
            $actions = events_admin_connect_button('approve', "Retry", array('id' => $peer['id']));
        }
        $table->construct_cell($actions, array("class" => "align_center"));
        $table->construct_row(array('id' => 'connect_peer_' . (int)$peer['id']));
    }

    if($table->num_rows() == 0)
    {
        $table->construct_cell("Not connected to any boards yet. Connect to a board or approve a request above.", array("colspan" => 5));
        $table->construct_row();
    }

    $heading = '<span>Connections</span>';
    if(!$problems)
    {
        $heading .= '<span class="events_connect_title_actions">'
            . events_admin_connect_link_button('new', "+ Connect to a Board", array(), array('id' => 'connect_new'))
            . '</span>';
    }

    echo '<div id="connect_connections" class="events_connect_section">';
    $table->output($heading);
    echo '</div>';
}

/**
 * The dialog Reject… opens, over the overview. Without a script it never opens: the
 * button is a plain GET to the request's page, whose own form asks the same questions and
 * posts the same fields.
 */
function events_admin_connect_reject_modal()
{
    global $mybb;

    $post_key = htmlspecialchars_uni($mybb->post_code);
    $action = htmlspecialchars_uni(events_admin_connect_url('reject'));

    echo <<<HTML
<div class="events_modal" id="events_connect_reject_modal" hidden>
<div class="events_modal_backdrop" data-events-modal-dismiss="1"></div>
<form class="events_modal_card" method="post" action="{$action}" id="events_connect_reject_form"
      role="dialog" aria-modal="true" aria-labelledby="events_connect_reject_title">
<input type="hidden" name="my_post_key" value="{$post_key}" />
<input type="hidden" name="id" value="" id="events_connect_reject_id" />
<h3 class="events_modal_title" id="events_connect_reject_title">Reject request</h3>
<div class="events_modal_field">
<label for="events_connect_reject_note">Reason</label>
<textarea name="note" id="events_connect_reject_note" rows="4"></textarea>
<span class="events_modal_hint">Optional. Shown to them.</span>
</div>
<fieldset class="events_modal_field events_modal_choices">
<legend>Reject</legend>
<label><input type="radio" name="permanent" value="0" id="events_connect_reject_once" checked="checked" /> Just this request</label>
<label><input type="radio" name="permanent" value="1" id="events_connect_reject_permanent" /> <span id="events_connect_reject_permanent_label">Permanently: block further requests</span></label>
</fieldset>
<div class="events_modal_actions">
<button type="button" class="button events_modal_cancel" data-events-modal-dismiss="1">Cancel</button>
<button type="submit" class="button events_modal_submit button_no" id="events_connect_reject_submit">Reject Request</button>
</div>
</form>
</div>
<script type="text/javascript">
(function () {
    var modal = document.getElementById('events_connect_reject_modal');
    var form = document.getElementById('events_connect_reject_form');
    if (!modal || !form) { return; }

    var title = document.getElementById('events_connect_reject_title');
    var id = document.getElementById('events_connect_reject_id');
    var note = document.getElementById('events_connect_reject_note');
    var once = document.getElementById('events_connect_reject_once');
    var permanentLabel = document.getElementById('events_connect_reject_permanent_label');
    var opener = null;

    function close() {
        modal.hidden = true;
        if (opener) { opener.focus(); }
        opener = null;
    }

    document.addEventListener('click', function (event) {
        var target = event.target;

        if (!modal.hidden && modal.contains(target) && target.closest('[data-events-modal-dismiss]')) {
            event.preventDefault();
            close();
            return;
        }

        var open = target.closest('.events_connect_reject_open');
        if (open) {
            event.preventDefault();
            opener = open;
            id.value = open.getAttribute('data-id');
            title.textContent = 'Reject ' + open.getAttribute('data-name') + "'s request";
            permanentLabel.textContent = 'Permanently: block further requests from ' + open.getAttribute('data-address');
            note.value = '';
            once.checked = true;
            modal.hidden = false;
            note.focus();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !modal.hidden) {
            close();
        }
    });
})();
</script>

HTML;
}

/**
 * The form behind Edit: this board's name, whether it takes requests, and its logo.
 *
 * @param array $errors Escaped; when set, the form shows what was posted
 */
function events_admin_connect_identity_page(array $errors = array())
{
    global $mybb, $page;

    if($errors)
    {
        $page->output_inline_error($errors);
        $name = $mybb->get_input('unit_name');
        $accept = $mybb->get_input('connect_accept', MyBB::INPUT_INT) ? 1 : 0;
    }
    else
    {
        $name = events_connect_unit_name();
        $accept = events_connect_accepting() ? 1 : 0;
    }

    $form = new Form(events_admin_connect_url('identity'), "post", "connect_identity", true);
    $container = new FormContainer("This Garrison");
    $container->output_row("Garrison Name", "Shown with your members' names on connected boards.",
        $form->generate_text_box("unit_name", $name, array("id" => "unit_name", "maxlength" => 120)), "unit_name");
    $container->output_row("Accept Requests", "",
        $form->generate_yes_no_radio("connect_accept", $accept));

    $logo = events_connect_unit_logo();
    $control = '';
    if($logo !== '')
    {
        $control .= '<img src="' . htmlspecialchars_uni(events_unit_logo_url($logo)) . '" class="events_connect_logo" id="connect_logo" alt="" /><br />';
    }
    $control .= '<input type="file" name="unit_logo" id="unit_logo" accept=".png,.jpg,.jpeg,.gif,.webp,.svg" />';
    if($logo !== '')
    {
        $control .= '<br />' . $form->generate_check_box("remove_logo", 1, "Remove logo", array("id" => "remove_logo"));
    }
    $container->output_row("Logo", "Shown on events you share with other boards.", $control, "unit_logo");
    $container->end();

    // A link like every other form's Cancel here: a form of its own would be nested in
    // this one, which browsers flatten, and it would save instead.
    $form->output_submit_wrapper(array(
        $form->generate_submit_button("Save"),
        '<a href="' . events_admin_connect_url() . '" class="button">Cancel</a>',
    ));
    $form->end();
}

function events_admin_connect_save_identity()
{
    global $mybb, $db;

    $errors = array();

    $name = trim(preg_replace('/\s+/u', ' ', $mybb->get_input('unit_name')));
    if(my_strlen($name) > 120)
    {
        $errors[] = "The garrison name can be at most 120 characters.";
    }

    // Stored only once everything else has passed, so a refused form leaves no file behind.
    $uploaded = '';
    if(!$errors && isset($_FILES['unit_logo']) && is_array($_FILES['unit_logo']))
    {
        $uploaded = events_store_unit_logo($_FILES['unit_logo'], "The logo", $errors);
    }

    if($errors)
    {
        events_admin_connect_identity_page($errors);
        return;
    }

    $old_name = events_connect_unit_name();
    $old_logo = events_connect_unit_logo();
    $logo = $uploaded !== '' ? $uploaded : ($mybb->get_input('remove_logo', MyBB::INPUT_INT) ? '' : $old_logo);

    $settings = array(
        'events_unit_name'      => $name,
        'events_connect_accept' => $mybb->get_input('connect_accept', MyBB::INPUT_INT) ? '1' : '0',
        'events_unit_logo'      => $logo,
    );
    foreach($settings as $setting => $value)
    {
        $db->update_query("settings", array('value' => $db->escape_string($value)), "name = '" . $db->escape_string($setting) . "'");
    }
    events_rebuild_settings();

    if($logo !== $old_logo)
    {
        events_delete_unit_logo($old_logo);
    }

    // Connected boards show both, so they are told now rather than at the next check-in.
    if($name !== $old_name || $logo !== $old_logo)
    {
        foreach(events_connect_active_peers() as $peer)
        {
            events_connect_queue_config($peer['id']);
        }
    }

    events_log_action('connect_settings', array());

    events_admin_connect_redirect("Saved.");
}

function events_admin_connect_self_check()
{
    $base_url = events_connect_base_url();
    if($base_url === '')
    {
        events_admin_connect_redirect("Your board URL is not https.", "error");
    }

    $hello = events_connect_hello($base_url);
    if(!$hello['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni("Other boards cannot reach this one at " . events_connect_address($base_url) . ": " . $hello['error'] . "."), "error");
    }

    if($hello['info']['base_url'] !== $base_url)
    {
        events_admin_connect_redirect(htmlspecialchars_uni(events_connect_address($base_url) . " answers as a different board."), "error");
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Other boards can reach this one at " . events_connect_address($base_url) . "."));
}

function events_admin_connect_unblock()
{
    global $mybb;

    $address = $mybb->get_input('address');
    events_connect_unblock($address);
    events_log_action('connect_unblock', array(0, $address));

    events_admin_connect_redirect(htmlspecialchars_uni($address . " unblocked."));
}

// ---------------------------------------------------------------------------
// Connecting to a board
// ---------------------------------------------------------------------------

/**
 * The address form, and - once it has been looked up - the board's details to confirm.
 *
 * @param array|null $lookup From events_connect_lookup()
 * @param array $errors
 */
function events_admin_connect_new_page($lookup = null, array $errors = array())
{
    global $mybb, $page;

    if(!events_connect_ready())
    {
        events_admin_connect_redirect("Finish setting up this board first.", "error");
    }

    if($errors)
    {
        $page->output_inline_error($errors);
    }

    $form = new Form(events_admin_connect_url('new'), "post");

    if($lookup && $lookup['ok'])
    {
        $info = $lookup['info'];
        echo $form->generate_hidden_field("url", $lookup['base_url']);
        echo $form->generate_hidden_field("confirm", "1");

        $container = new FormContainer("Connect to " . htmlspecialchars_uni($info['unit_name']));
        $container->output_row("Garrison", "", htmlspecialchars_uni($info['unit_name']));
        $container->output_row("Address", "", htmlspecialchars_uni(events_connect_address($lookup['base_url'])));
        $container->output_row("Plugin Version", "", htmlspecialchars_uni($info['version']));
        $container->end();

        $form->output_submit_wrapper(array(
            $form->generate_submit_button("Send Request"),
            '<a href="' . events_admin_connect_url() . '" class="button">Cancel</a>',
        ));
    }
    else
    {
        $container = new FormContainer("Connect to a Board");
        $container->output_row("Board Address", "The other garrison's forum, e.g. forum.example.org",
            $form->generate_text_box("url", $mybb->get_input('url'), array("id" => "connect_url")), "connect_url");
        $container->end();

        $form->output_submit_wrapper(array(
            $form->generate_submit_button("Look Up"),
            '<a href="' . events_admin_connect_url() . '" class="button">Cancel</a>',
        ));
    }

    $form->end();
}

function events_admin_connect_new_post()
{
    global $mybb;

    $lookup = events_connect_lookup($mybb->get_input('url'));

    if(!$lookup['ok'])
    {
        events_admin_connect_new_page(null, array(htmlspecialchars_uni($lookup['error'])));
        return;
    }

    if(!$mybb->get_input('confirm', MyBB::INPUT_INT))
    {
        events_admin_connect_new_page($lookup);
        return;
    }

    $result = events_connect_request($lookup['base_url'], $lookup['info']);
    if(!$result['ok'])
    {
        events_admin_connect_new_page(null, array(htmlspecialchars_uni($result['error'])));
        return;
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Request sent to " . $lookup['info']['unit_name'] . "."));
}

// ---------------------------------------------------------------------------
// A connection's page
// ---------------------------------------------------------------------------

function events_admin_connect_view_page()
{
    global $mybb;

    $peer = events_admin_connect_peer_from_input();
    $name = htmlspecialchars_uni($peer['unit_name'] !== '' ? $peer['unit_name'] : $peer['address']);

    $table = new Table;
    $table->construct_cell("Garrison", array("width" => "25%"));
    $table->construct_cell('<span class="events_connect_peer">' . events_admin_connect_peer_logo($peer) . $name . '</span>');
    $table->construct_row();
    $table->construct_cell("Address");
    $table->construct_cell(htmlspecialchars_uni($peer['address']));
    $table->construct_row();
    $table->construct_cell("Status");
    $table->construct_cell(htmlspecialchars_uni(events_admin_connect_status_label($peer)));
    $table->construct_row();
    if($peer['reject_note'])
    {
        $table->construct_cell("Note");
        $table->construct_cell(nl2br(htmlspecialchars_uni($peer['reject_note'])));
        $table->construct_row();
    }
    $table->construct_cell("Requested");
    $table->construct_cell(events_admin_connect_time($peer['requested_at']) . ($peer['direction'] === 'outgoing' ? " by this board" : " by them"));
    $table->construct_row();
    if($peer['activated_at'])
    {
        $table->construct_cell("Connected");
        $table->construct_cell(events_admin_connect_time($peer['activated_at']));
        $table->construct_row();
    }
    if($peer['ended_at'])
    {
        $table->construct_cell("Ended");
        $table->construct_cell(events_admin_connect_time($peer['ended_at']));
        $table->construct_row();
    }
    $table->construct_cell("Plugin Version");
    $table->construct_cell(htmlspecialchars_uni($peer['peer_version'] !== '' ? $peer['peer_version'] : 'Unknown'));
    $table->construct_row();
    if($peer['last_contact_at'])
    {
        $table->construct_cell("Last Contact");
        $table->construct_cell(events_admin_connect_time($peer['last_contact_at']));
        $table->construct_row();
    }
    if($peer['last_error'] !== '' && in_array($peer['status'], events_connect_live_statuses(), true))
    {
        $table->construct_cell("Last Error");
        $table->construct_cell(htmlspecialchars_uni($peer['last_error']));
        $table->construct_row();
    }
    $table->output($name);

    if($peer['status'] === 'awaiting')
    {
        events_admin_connect_review_forms($peer);
        return;
    }

    if($peer['status'] === 'active' && function_exists('events_admin_connect_publish_sections'))
    {
        events_admin_connect_publish_sections($peer);
    }

    $buttons = array();
    if($peer['status'] === 'requested')
    {
        $buttons[] = events_admin_connect_button('check', "Check now", array('id' => $peer['id']));
        $buttons[] = events_admin_connect_button('cancel', "Withdraw", array('id' => $peer['id']));
    }
    if($peer['status'] === 'active' || $peer['status'] === 'approved')
    {
        $buttons[] = '<a href="' . htmlspecialchars_uni(events_admin_connect_url('sever', array('id' => $peer['id']))) . '" class="button" id="connect_sever">Disconnect</a>';
    }
    $buttons[] = '<a href="' . events_admin_connect_url() . '" class="button">Back</a>';

    echo '<p>' . implode(' ', $buttons) . '</p>';
}

/**
 * Approve and reject, for a request waiting on this board.
 *
 * @param array $peer
 */
function events_admin_connect_review_forms(array $peer)
{
    echo '<p>' . events_admin_connect_button('approve', "Approve", array('id' => $peer['id']), array('class' => 'submit_button button_yes')) . '</p>';

    $form = new Form(events_admin_connect_url('reject'), "post");
    echo $form->generate_hidden_field("id", (int)$peer['id']);
    $container = new FormContainer("Reject");
    $container->output_row("Reason", "Optional. Shown to them.",
        $form->generate_text_area("note", "", array("id" => "reject_note", "rows" => 4)), "reject_note");
    $container->output_row("Reject", "",
        $form->generate_radio_button("permanent", "0", "Just this request", array("id" => "reject_once", "checked" => true))
        . "<br />" . $form->generate_radio_button("permanent", "1", "Permanently: block further requests from " . htmlspecialchars_uni($peer['address']), array("id" => "reject_permanent")));
    $container->end();
    $form->output_submit_wrapper(array($form->generate_submit_button("Reject Request", array("class" => "button_no"))));
    $form->end();
}

function events_admin_connect_approve()
{
    $peer = events_admin_connect_peer_from_input();
    $result = events_connect_approve($peer);

    if(!$result['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni($result['error']), "error");
    }

    $peer = $result['peer'];
    if($peer['status'] === 'active')
    {
        events_admin_connect_redirect(htmlspecialchars_uni("Connected to " . $peer['unit_name'] . "."), 'success', 'view', array('id' => $peer['id']));
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Approved. " . $peer['unit_name'] . " could not be reached to finish connecting, and will finish when they next check in."), 'success', 'view', array('id' => $peer['id']));
}

function events_admin_connect_reject()
{
    global $mybb;

    $peer = events_admin_connect_peer_from_input();
    $result = events_connect_reject($peer, $mybb->get_input('note'), $mybb->get_input('permanent', MyBB::INPUT_INT) === 1);

    if(!$result['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni($result['error']), "error");
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Rejected " . $peer['unit_name'] . "'s request."));
}

function events_admin_connect_check()
{
    $peer = events_admin_connect_peer_from_input();
    $result = events_connect_collect($peer);

    if(!$result['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni("Could not check with " . $peer['unit_name'] . ": " . $result['error'] . "."), "error");
    }

    events_admin_connect_redirect(htmlspecialchars_uni($peer['unit_name'] . ": " . events_admin_connect_status_label($result['peer']) . "."));
}

function events_admin_connect_cancel()
{
    $peer = events_admin_connect_peer_from_input();
    $result = events_connect_cancel($peer);

    if(!$result['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni($result['error']), "error");
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Request to " . $peer['unit_name'] . " withdrawn."));
}

// ---------------------------------------------------------------------------
// Disconnecting
// ---------------------------------------------------------------------------

function events_admin_connect_sever_page()
{
    $peer = events_admin_connect_peer_from_input();

    if($peer['status'] !== 'active' && $peer['status'] !== 'approved')
    {
        events_admin_connect_redirect("That connection is not active.", "error");
    }

    $form = new Form(events_admin_connect_url('sever'), "post");
    echo $form->generate_hidden_field("id", (int)$peer['id']);

    $container = new FormContainer("Disconnect from " . htmlspecialchars_uni($peer['unit_name']));
    $lines = function_exists('events_connect_sever_summary') ? events_connect_sever_summary($peer) : array();
    $container->output_row("Are you sure?", "",
        $lines ? '<ul><li>' . implode('</li><li>', array_map('htmlspecialchars_uni', $lines)) . '</li></ul>' : '');
    $container->end();

    $form->output_submit_wrapper(array(
        $form->generate_submit_button("Disconnect"),
        '<a href="' . htmlspecialchars_uni(events_admin_connect_url('view', array('id' => $peer['id']))) . '" class="button">Cancel</a>',
    ));
    $form->end();
}

function events_admin_connect_sever()
{
    $peer = events_admin_connect_peer_from_input();
    $result = events_connect_sever($peer);

    if(!$result['ok'])
    {
        events_admin_connect_redirect(htmlspecialchars_uni($result['error']), "error");
    }

    events_admin_connect_redirect(htmlspecialchars_uni("Disconnected from " . $peer['unit_name'] . "."), 'success', 'view', array('id' => $peer['id']));
}

// ---------------------------------------------------------------------------
// Publishing: what a connection is sent, and where its events land here
// ---------------------------------------------------------------------------

/**
 * A region select for the region map: Don't show, then this board's regions (or Show, on
 * a board with none).
 *
 * @param string $name
 * @param string $selected 'hide', 'default' or a region name
 * @param bool $with_default Offer "Default"
 * @param string $id
 * @return string
 */
function events_admin_connect_region_select($name, $selected, $with_default, $id)
{
    $options = array();
    if($with_default)
    {
        $options['default'] = 'Default';
    }
    $options['hide'] = "Don't show";

    if(events_has_regions())
    {
        foreach(events_regions() as $region)
        {
            $options['region:' . $region] = $region;
        }
    }
    else
    {
        $options['region:'] = 'Show';
    }

    $html = '<select name="' . htmlspecialchars_uni($name) . '" id="' . htmlspecialchars_uni($id) . '">';
    foreach($options as $value => $label)
    {
        $html .= '<option value="' . htmlspecialchars_uni($value) . '"' . ($value === $selected ? ' selected="selected"' : '') . '>'
            . htmlspecialchars_uni($label) . '</option>';
    }

    return $html . '</select>';
}

/**
 * Read one of those selects back.
 *
 * @param string $value
 * @return array|null array(shown, local region), or null for "Default"
 */
function events_admin_connect_region_choice($value)
{
    $value = (string)$value;

    if($value === 'default')
    {
        return null;
    }

    if(strpos($value, 'region:') === 0)
    {
        $region = substr($value, 7);
        $valid = events_has_regions() ? in_array($region, events_regions(), true) : $region === '';

        return $valid ? array(1, $region) : array(0, '');
    }

    return array(0, '');
}

/**
 * The connection page's publishing sections, for an active connection.
 *
 * @param array $peer
 */
function events_admin_connect_publish_sections(array $peer)
{
    global $db, $mybb;

    $peer_id = (int)$peer['id'];
    $name = htmlspecialchars_uni($peer['unit_name']);

    // One form with one Save: as two, the Save under each half posted only that half, and
    // whatever was changed in the other was silently dropped.
    $form = new Form(events_admin_connect_url('publishing'), "post", "connect_publishing");
    echo $form->generate_hidden_field("id", $peer_id);

    // ----- Sent to them -----

    $container = new FormContainer("Sent to " . $name);

    $full_allowed = events_connect_peer_can($peer, 'signups');
    $container->output_row("Signups", "",
        $form->generate_radio_button("mode", "oot", "Out of territory: they link to the event here",
            array("id" => "connect_mode_oot", "checked" => $peer['mode'] !== 'full'))
        . "<br />" . $form->generate_radio_button("mode", "full", "Full: their members sign up from their board",
            array("id" => "connect_mode_full", "checked" => $peer['mode'] === 'full', "disabled" => !$full_allowed && $peer['mode'] !== 'full')));

    $sent_regions = events_connect_regions_out($peer_id);
    $boxes = array();
    $regions = events_has_regions() ? events_regions() : array('');
    foreach($regions as $index => $region)
    {
        $boxes[] = $form->generate_check_box("regions_out[]", $region, $region === '' ? 'All events' : $region,
            array("id" => "regions_out_" . $index, "checked" => in_array($region, $sent_regions, true)));
    }
    $container->output_row("Send Automatically", "", implode("<br />", $boxes));
    $container->end();

    // This board's events still to come, and anything they have that has not been taken
    // back yet.
    $now = $db->escape_string(events_date('Y-m-d H:i:s', TIME_NOW - 86400));
    $query = $db->simple_select("event_plugin_events", "*",
        "connect_mirror_id = 0 AND (end_date >= '{$now}' OR id IN (SELECT event_id FROM " . TABLE_PREFIX . "event_plugin_connect_links
            WHERE peer_id = {$peer_id} AND state = 'sent'))",
        array('order_by' => 'start_date', 'limit' => 200));

    $table = new Table;
    $table->construct_header("Event");
    if(events_has_regions())
    {
        $table->construct_header("Region", array("width" => "15%"));
    }
    $table->construct_header("Starts", array("width" => "18%"));
    $table->construct_header("With Them", array("width" => "18%"));
    $table->construct_header("Send", array("width" => "15%"));

    $states = array('sent' => 'Sent', 'withdrawn' => 'Not sent', 'none' => 'Not sent', 'declined' => 'Removed by them');
    while($event = $db->fetch_array($query))
    {
        $link = events_connect_link($event['id'], $peer_id);
        $state = $states[$link['state']];
        if(events_connect_is_target($event, $peer, $link) && $link['state'] !== 'sent')
        {
            $state = 'Sending';
        }
        elseif(!events_connect_is_target($event, $peer, $link) && $link['state'] === 'sent')
        {
            $state = 'Taking back';
        }

        $table->construct_cell(htmlspecialchars_uni($event['title']) . ($event['status'] === 'pending' ? ' <small>(pending)</small>' : ''));
        if(events_has_regions())
        {
            $table->construct_cell(htmlspecialchars_uni($event['region']));
        }
        $table->construct_cell(events_format_date($event['start_date']));
        $table->construct_cell(htmlspecialchars_uni($state), array("class" => "connect_event_state", "id" => "connect_event_state_" . (int)$event['id']));

        $select = $form->generate_select_box("override[" . (int)$event['id'] . "]",
            array('auto' => 'Automatic', 'on' => 'Always', 'off' => 'Never'), $link['override'],
            array("id" => "override_" . (int)$event['id']));
        $table->construct_cell($select);
        $table->construct_row();
    }

    if($table->num_rows() == 0)
    {
        $table->construct_cell("No upcoming events.", array("colspan" => 5));
        $table->construct_row();
    }

    echo '<div id="connect_sent_events">';
    $table->output("Your Upcoming Events");
    echo '</div>';

    // ----- From them -----
    // Laid out as a map, their region on the left and ours on the right: as a list of
    // settings it did not say which board's regions were which.
    $own_name = events_connect_unit_name() !== '' ? htmlspecialchars_uni(events_connect_unit_name()) : 'This Board';
    $table = new Table;
    $table->construct_header($name, array("width" => "40%"));
    $table->construct_header("", array("width" => "40", "class" => "align_center"));
    $table->construct_header($own_name);

    $default = (int)$peer['regions_in_show'] === 1 ? 'region:' . $peer['regions_in_default'] : 'hide';
    $table->construct_cell('<label for="regions_in_default">Default</label>', array("class" => "events_connect_map_default"));
    $table->construct_cell("&rarr;", array("class" => "align_center events_connect_map_arrow"));
    $table->construct_cell(events_admin_connect_region_select("regions_in_default", $default, false, "regions_in_default"));
    $table->construct_row();

    $rules = events_connect_region_rules($peer_id);
    $remote_regions = events_connect_remote_regions($peer);
    foreach(array_keys($rules) as $region)
    {
        if(!in_array($region, $remote_regions, true))
        {
            $remote_regions[] = $region;
        }
    }

    foreach($remote_regions as $index => $region)
    {
        $selected = isset($rules[$region])
            ? ($rules[$region]['shown'] ? 'region:' . $rules[$region]['local_region'] : 'hide')
            : 'default';
        $table->construct_cell('<label for="regions_in_' . (int)$index . '">' . htmlspecialchars_uni($region) . '</label>');
        $table->construct_cell("&rarr;", array("class" => "align_center events_connect_map_arrow"));
        $table->construct_cell($form->generate_hidden_field("regions_in_name[" . $index . "]", $region)
            . events_admin_connect_region_select("regions_in[" . $index . "]", $selected, true, "regions_in_" . $index));
        $table->construct_row();
    }

    echo '<div id="connect_regions_in">';
    $table->output("From " . $name);
    echo '</div>';
    $form->output_submit_wrapper(array($form->generate_submit_button("Save", array("id" => "connect_save"))));
    $form->end();

    events_admin_connect_mirror_table($peer);
    events_admin_connect_outbox_table($peer);
}

/**
 * The events a connection has sent this board.
 *
 * @param array $peer
 */
function events_admin_connect_mirror_table(array $peer)
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_mirrors", "*",
        "peer_id = " . (int)$peer['id'] . " AND state IN ('active', 'removed')", array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 200));

    $table = new Table;
    $table->construct_header("Event");
    $table->construct_header("Their Region", array("width" => "15%"));
    $table->construct_header("Starts", array("width" => "18%"));
    $table->construct_header("Here", array("width" => "18%"));
    $table->construct_header("", array("width" => "15%", "class" => "align_center"));

    while($mirror = $db->fetch_array($query))
    {
        $snapshot = json_decode((string)$mirror['snapshot'], true);
        if(!is_array($snapshot))
        {
            continue;
        }

        $event = (int)$mirror['local_event_id'] > 0 ? events_get_event($mirror['local_event_id']) : null;

        if($mirror['state'] === 'removed')
        {
            $here = 'Removed';
            $action = events_admin_connect_button('restore_mirror', "Restore", array('mirror' => $mirror['id']));
        }
        else
        {
            $here = $event ? ($event['region'] !== '' ? $event['region'] : 'Shown') : 'Not shown';
            $action = events_admin_connect_button('remove_mirror', "Remove", array('mirror' => $mirror['id']));
        }

        $title = htmlspecialchars_uni($snapshot['title']);
        if($event)
        {
            $title = '<a href="../' . htmlspecialchars_uni(events_event_url($event)) . '">' . $title . '</a>';
        }

        $table->construct_cell($title);
        $table->construct_cell(htmlspecialchars_uni($snapshot['region']));
        $table->construct_cell(events_in_event_timezone(array('timezone' => $snapshot['timezone']), function() use ($snapshot)
        {
            return events_format_date($snapshot['start_date']);
        }) . ($event ? ' <small>' . htmlspecialchars_uni(events_event_timezone_label($event)) . '</small>' : ''));
        $table->construct_cell(htmlspecialchars_uni($here), array("class" => "connect_mirror_here"));
        $table->construct_cell($action, array("class" => "align_center"));
        $table->construct_row();
    }

    if($table->num_rows() == 0)
    {
        $table->construct_cell("They have not sent any events.", array("colspan" => 5));
        $table->construct_row();
    }

    echo '<div id="connect_mirrors">';
    $table->output("Their Events");
    echo '</div>';
}

/**
 * What is waiting to go to a connection.
 *
 * @param array $peer
 */
function events_admin_connect_outbox_table(array $peer)
{
    global $db;

    $waiting = (int)$db->fetch_field($db->simple_select("event_plugin_connect_outbox", "COUNT(*) AS n",
        "peer_id = " . (int)$peer['id'] . " AND failed = 0"), 'n');
    $failed = (int)$db->fetch_field($db->simple_select("event_plugin_connect_outbox", "COUNT(*) AS n",
        "peer_id = " . (int)$peer['id'] . " AND failed = 1"), 'n');

    if(!$waiting && !$failed)
    {
        return;
    }

    $lines = array();
    if($waiting)
    {
        $lines[] = $waiting . " " . ($waiting === 1 ? "update" : "updates") . " waiting to send.";
    }
    if($failed)
    {
        $lines[] = $failed . " " . ($failed === 1 ? "update" : "updates") . " could not be sent.";
    }

    $buttons = events_admin_connect_button('deliver', "Send now", array('id' => $peer['id']));
    if($failed)
    {
        $buttons .= ' ' . events_admin_connect_button('retry', "Retry", array('id' => $peer['id']));
    }

    echo '<div id="connect_outbox" class="notice"><p>' . htmlspecialchars_uni(implode(' ', $lines)) . '</p><p>' . $buttons . '</p></div>';
}

/**
 * The publishing actions on the Garrison Connect tab.
 *
 * @param string $connect_action
 * @return bool Whether it was one of them
 */
function events_admin_connect_publish_post($connect_action)
{
    switch($connect_action)
    {
        case 'publishing':
            events_admin_connect_save_publishing();
            return true;
        case 'deliver':
            $peer = events_admin_connect_peer_from_input();
            events_connect_send_now($peer['id']);
            $log = events_connect_deliver($peer['id']);
            events_admin_connect_redirect($log ? htmlspecialchars_uni(implode(' ', $log)) : "Sent.", $log ? "error" : "success", 'view', array('id' => $peer['id']));
            return true;
        case 'retry':
            $peer = events_admin_connect_peer_from_input();
            events_connect_retry_failed($peer['id']);
            $log = events_connect_deliver($peer['id']);
            events_admin_connect_redirect($log ? htmlspecialchars_uni(implode(' ', $log)) : "Sent.", $log ? "error" : "success", 'view', array('id' => $peer['id']));
            return true;
        case 'remove_mirror':
        case 'restore_mirror':
            events_admin_connect_mirror_action($connect_action);
            return true;
    }

    return false;
}

function events_admin_connect_save_publishing()
{
    $peer = events_admin_connect_peer_from_input();
    if($peer['status'] !== 'active')
    {
        events_admin_connect_redirect("That connection is not active.", "error");
    }

    // Logged per half, and only when that half changed, so one Save reads in the log as
    // what it did.
    if(events_admin_connect_save_sending($peer))
    {
        events_connect_log('connect_sending', $peer);
    }
    if(events_admin_connect_save_receiving($peer))
    {
        events_connect_log('connect_receiving', $peer);
    }

    events_admin_connect_redirect("Saved.", 'success', 'view', array('id' => $peer['id']));
}

/**
 * What this board sends a connection: the signup mode, the regions sent automatically and
 * the events sent or held back by hand.
 *
 * @param array $peer
 * @return bool Whether anything changed
 */
function events_admin_connect_save_sending(array $peer)
{
    global $db, $mybb;

    $changed = false;

    $mode = $mybb->get_input('mode') === 'full' && events_connect_peer_can($peer, 'signups') ? 'full' : 'oot';
    if($mode !== $peer['mode'])
    {
        events_connect_update_peer($peer['id'], array('mode' => $mode));
        $changed = true;
    }

    $regions = events_has_regions() ? events_regions() : array('');
    $before = events_connect_regions_out($peer['id']);
    $after = array();
    foreach((array)$mybb->get_input('regions_out', MyBB::INPUT_ARRAY) as $region)
    {
        if(in_array((string)$region, $regions, true) && !in_array((string)$region, $after, true))
        {
            $after[] = (string)$region;
        }
    }

    if(array_diff($before, $after) || array_diff($after, $before))
    {
        $db->delete_query("event_plugin_connect_regions_out", "peer_id = " . (int)$peer['id']);
        foreach($after as $region)
        {
            $db->insert_query("event_plugin_connect_regions_out", array(
                'peer_id' => (int)$peer['id'],
                'region'  => $db->escape_string($region),
            ));
        }
        $changed = true;
    }

    foreach((array)$mybb->get_input('override', MyBB::INPUT_ARRAY) as $event_id => $override)
    {
        $event = events_get_event((int)$event_id);
        if(!$event || events_connect_is_mirror($event) || !in_array($override, array('auto', 'on', 'off'), true))
        {
            continue;
        }

        $link = events_connect_link($event['id'], $peer['id']);
        if($link['override'] !== $override)
        {
            events_connect_save_link($event['id'], $peer['id'], array('override' => $override));
            $changed = true;
        }
    }

    events_connect_requeue_events(events_connect_peer($peer['id']));

    return $changed;
}

/**
 * Where a connection's events go on this board.
 *
 * @param array $peer
 * @return bool Whether anything changed
 */
function events_admin_connect_save_receiving(array $peer)
{
    global $db, $mybb;

    $before = array((int)$peer['regions_in_show'], (string)$peer['regions_in_default'], events_connect_region_rules($peer['id']));

    $default = events_admin_connect_region_choice($mybb->get_input('regions_in_default'));
    if($default === null)
    {
        $default = array(0, '');
    }
    events_connect_update_peer($peer['id'], array('regions_in_show' => (int)$default[0], 'regions_in_default' => $default[1]));

    $names = (array)$mybb->get_input('regions_in_name', MyBB::INPUT_ARRAY);
    $choices = (array)$mybb->get_input('regions_in', MyBB::INPUT_ARRAY);

    $db->delete_query("event_plugin_connect_regions_in", "peer_id = " . (int)$peer['id']);
    foreach($names as $index => $region)
    {
        $region = events_connect_clean_text($region, 64);
        $choice = isset($choices[$index]) ? events_admin_connect_region_choice($choices[$index]) : null;
        if($region === '' || $choice === null)
        {
            continue;
        }

        $db->replace_query("event_plugin_connect_regions_in", array(
            'peer_id'       => (int)$peer['id'],
            'remote_region' => $db->escape_string($region),
            'shown'         => (int)$choice[0],
            'local_region'  => $db->escape_string($choice[1]),
        ));
    }

    events_connect_refile_mirrors(events_connect_peer($peer['id']));

    $rules = events_connect_region_rules($peer['id']);
    ksort($before[2]);
    ksort($rules);

    return $before !== array((int)$default[0], (string)$default[1], $rules);
}

/**
 * Remove or restore one of another board's events.
 *
 * @param string $connect_action
 */
function events_admin_connect_mirror_action($connect_action)
{
    global $mybb;

    $mirror = events_connect_load_mirror($mybb->get_input('mirror', MyBB::INPUT_INT));
    if(!$mirror)
    {
        events_admin_connect_redirect("That event no longer exists.", "error");
    }

    $snapshot = json_decode((string)$mirror['snapshot'], true);
    $title = is_array($snapshot) ? $snapshot['title'] : '';

    if($connect_action === 'remove_mirror' && $mirror['state'] === 'active')
    {
        events_connect_remove_mirror($mirror);
        $message = '"' . $title . '" removed from this board.';
    }
    elseif($connect_action === 'restore_mirror' && $mirror['state'] === 'removed')
    {
        events_connect_restore_mirror($mirror);
        events_connect_deliver($mirror['peer_id']);
        $message = '"' . $title . '" restored.';
    }
    else
    {
        events_admin_connect_redirect("Nothing to do.", "error", 'view', array('id' => $mirror['peer_id']));
    }

    $return = $mybb->get_input('return') === 'events' ? "index.php?module=events" : null;
    flash_message(htmlspecialchars_uni($message), 'success');
    admin_redirect($return ? $return : events_admin_connect_url('view', array('id' => $mirror['peer_id'])));
}

/**
 * The page a Remove link from the events list opens: the same POST as the connection
 * page's button, asked first.
 */
function events_admin_connect_remove_page()
{
    global $mybb;

    $mirror = events_connect_load_mirror($mybb->get_input('mirror', MyBB::INPUT_INT));
    if(!$mirror || $mirror['state'] !== 'active')
    {
        events_admin_connect_redirect("That event is not on this board.", "error");
    }

    $snapshot = json_decode((string)$mirror['snapshot'], true);
    $peer = events_connect_peer($mirror['peer_id']);

    $form = new Form(events_admin_connect_url('remove_mirror'), "post");
    echo $form->generate_hidden_field("mirror", (int)$mirror['id']);
    echo $form->generate_hidden_field("return", "events");

    $container = new FormContainer("Remove " . htmlspecialchars_uni($snapshot['title']));
    $container->output_row("Are you sure?", "",
        htmlspecialchars_uni(($peer ? $peer['unit_name'] : 'They') . " will be told it was removed."));
    $container->end();

    $form->output_submit_wrapper(array(
        $form->generate_submit_button("Remove"),
        '<a href="index.php?module=events" class="button">Cancel</a>',
    ));
    $form->end();
}
