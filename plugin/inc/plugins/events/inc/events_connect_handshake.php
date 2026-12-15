<?php
/**
 * Garrison Connect: asking to connect, answering, and ending a connection.
 *
 * Both halves of each step live here, because the Admin CP starts them and the endpoint
 * finishes them, and the two have to agree on every state a connection can be in.
 *
 * A asks B:
 *
 *   1. A's administrator gives B's address. A asks B who it is (hello) and shows the
 *      answer for them to confirm.
 *   2. A records the request (requested) and sends it to B with a one-time nonce. Before
 *      B believes a word of it, B calls A back at the address the request claims to come
 *      from (verify), over verified HTTPS: only the board served from that domain can
 *      confirm it holds that nonce. B records the request (awaiting), keeping only a hash
 *      of the nonce, and tells its administrators.
 *   3. B's administrator approves or rejects. Approving makes the secret the two will
 *      share, stored before anything is sent so a retry sends the same one; rejecting may
 *      carry a note, and may put A on the block list. Either way B nudges A (poke), which
 *      carries nothing - A has to come and ask.
 *   4. A asks B for its answer (status), at the address A's administrator gave, with the
 *      nonce as proof it is the board that asked. That B answers there is A's proof that
 *      the approval came from the board it asked. The secret travels in that answer, and
 *      only while the approval is uncollected.
 *   5. A acknowledges, signed with the new secret (ack). Both sides are now active.
 *
 * Every step after the first can be repeated safely, and step 4 is how anything that went
 * missing is recovered: the task asks again on its own, and the Admin CP has a button for
 * it. A board that was down when its request was approved collects the approval when it
 * is back.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_publish.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_mirror.php";

/**
 * Seconds to wait on a step that makes the other board call back before it answers: a
 * request waits on B calling A, and a poke on A collecting the approval from B.
 */
define('EVENTS_CONNECT_CALLBACK_TIMEOUT', 30);

/**
 * Find the board at an address and say who it is, for an administrator to confirm.
 *
 * A board that names a different address for itself - the admin typed the domain, the
 * board lives in a folder of it - is asked again at the address it gave, and that is the
 * one used: it is the address it will sign its messages from.
 *
 * @param string $input What the administrator typed
 * @return array 'ok', 'error' (unescaped), and on success 'base_url' and 'info'
 */
function events_connect_lookup($input)
{
    $base_url = events_connect_normalise_url($input);
    if($base_url === false)
    {
        return array('ok' => false, 'error' => "Enter the web address of the other board, starting with https:// or with its domain name.");
    }

    $hello = events_connect_hello($base_url);
    if($hello['ok'] && $hello['info']['base_url'] && $hello['info']['base_url'] !== $base_url)
    {
        $base_url = $hello['info']['base_url'];
        $hello = events_connect_hello($base_url);
    }

    if(!$hello['ok'])
    {
        return array('ok' => false, 'error' => "Could not connect to " . events_connect_address($base_url) . ": " . $hello['error'] . ".");
    }

    $info = $hello['info'];

    if($info['base_url'] !== $base_url)
    {
        return array('ok' => false, 'error' => "The board at " . events_connect_address($base_url) . " gives a different address for itself each time it is asked, so it cannot be connected to.");
    }

    if(events_connect_address($base_url) === events_connect_self_address())
    {
        return array('ok' => false, 'error' => "That is this board.");
    }

    if(!events_connect_common_protocol($info['protocol_min'], $info['protocol_max']))
    {
        return array('ok' => false, 'error' => "That board runs version " . $info['version'] . " of the plugin, which cannot talk to this one. One of you needs to update.");
    }

    if(!$info['ready'] || $info['unit_name'] === '')
    {
        return array('ok' => false, 'error' => "That board has not been set up for Garrison Connect yet.");
    }

    if(!$info['accepting'])
    {
        return array('ok' => false, 'error' => $info['unit_name'] . " is not accepting connection requests.");
    }

    $live = events_connect_live_peer(events_connect_address($base_url));
    if($live)
    {
        return array('ok' => false, 'error' => events_connect_live_conflict($live));
    }

    return array('ok' => true, 'error' => '', 'base_url' => $base_url, 'info' => $info);
}

/**
 * Why a board cannot be asked again while a connection with it is live.
 *
 * @param array $live
 * @return string Unescaped
 */
function events_connect_live_conflict(array $live)
{
    $name = $live['unit_name'] !== '' ? $live['unit_name'] : $live['address'];

    switch($live['status'])
    {
        case 'active':
            return "You are already connected to " . $name . ".";
        case 'requested':
            return "You have already asked to connect to " . $name . ", and are waiting on their answer.";
        default:
            return $name . " has already asked to connect to you. Approve or reject their request instead.";
    }
}

/**
 * Ask a board to connect.
 *
 * @param string $base_url From events_connect_lookup()
 * @param array $info From events_connect_lookup()
 * @return array 'ok', 'error' (unescaped), 'peer' (the new row, when one was kept)
 */
function events_connect_request($base_url, array $info)
{
    global $db, $mybb;

    $problems = events_connect_setup_problems();
    if($problems)
    {
        return array('ok' => false, 'error' => reset($problems), 'peer' => null);
    }

    $address = events_connect_address($base_url);
    $lock = events_connect_address_lock($address);
    if(!events_acquire_lock($lock, 5))
    {
        return array('ok' => false, 'error' => "Another request to that board is being made right now. Try again in a moment.", 'peer' => null);
    }

    $live = events_connect_live_peer($address);
    if($live)
    {
        events_release_lock($lock);
        return array('ok' => false, 'error' => events_connect_live_conflict($live), 'peer' => null);
    }

    $request_id = events_connect_random_hex();
    $nonce = bin2hex(random_bytes(32));

    $db->insert_query("event_plugin_connect_peers", array(
        'address'           => $db->escape_string($address),
        'base_url'          => $db->escape_string($base_url),
        'unit_name'         => $db->escape_string($info['unit_name']),
        'direction'         => 'outgoing',
        'status'            => 'requested',
        'request_id'        => $request_id,
        'request_nonce'     => $nonce,
        'peer_protocol'     => events_connect_common_protocol($info['protocol_min'], $info['protocol_max']),
        'peer_version'      => $db->escape_string($info['version']),
        'peer_capabilities' => $db->escape_string(implode(',', $info['capabilities'])),
        'peer_fingerprint'  => $db->escape_string($info['fingerprint']),
        'requested_by'      => (int)$mybb->user['uid'],
        'requested_at'      => TIME_NOW,
    ));
    $peer = events_connect_peer($db->insert_id());

    // Not held across the call: they call this board back before they answer, and the
    // verify that answers them takes no lock, but nothing outbound ever holds one.
    events_release_lock($lock);

    $response = events_connect_send_unsigned($base_url, 'request', array(
        'base_url'     => events_connect_base_url(),
        'unit_name'    => events_connect_unit_name(),
        'request_id'   => $request_id,
        'nonce'        => $nonce,
        'protocol_min' => EVENTS_CONNECT_PROTOCOL_MIN,
        'protocol_max' => EVENTS_CONNECT_PROTOCOL_MAX,
        'version'      => events_connect_plugin_version(),
        'capabilities' => events_connect_capabilities(),
    ) + events_connect_self_logo(), EVENTS_CONNECT_CALLBACK_TIMEOUT);

    $json = $response['json'];
    $error = $json && isset($json['error']) && is_string($json['error']) ? $json['error'] : '';

    if($response['error'] === '' && $response['status'] === 202)
    {
        events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW));
        $peer = events_connect_peer($peer['id']);
        events_connect_log('connect_request', $peer);

        return array('ok' => true, 'error' => '', 'peer' => $peer);
    }

    if($error === 'blocked')
    {
        // Kept, so the administrator can see why, and so the list says they asked.
        events_connect_update_peer($peer['id'], array(
            'status'           => 'rejected',
            'reject_permanent' => 1,
            'ended_by'         => 'them',
            'ended_at'         => TIME_NOW,
        ));
        return array('ok' => false, 'error' => $info['unit_name'] . " does not accept connection requests from this board.", 'peer' => events_connect_peer($peer['id']));
    }

    // Nothing for them to have kept: a request they refused, or one that never arrived.
    // One that arrived without its answer making it back is replaced by asking again,
    // since a second request from the same board takes the place of the first.
    $db->delete_query("event_plugin_connect_peers", "id = " . (int)$peer['id']);

    $reason = $response['error'] !== '' ? $response['error'] : events_connect_error_text($error, $json);

    return array('ok' => false, 'error' => "The request was not sent: " . $reason . ".", 'peer' => null);
}

/**
 * Collect the answer to a request this board made, and finish connecting if it was yes.
 *
 * @param array $peer An outgoing connection
 * @return array 'ok' (an answer came), 'error' (unescaped), 'peer' (the row afterwards)
 */
function events_connect_collect(array $peer)
{
    if($peer['direction'] !== 'outgoing' || !in_array($peer['status'], array('requested', 'active'), true))
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => $peer);
    }

    if($peer['status'] === 'active')
    {
        return array('ok' => true, 'error' => '', 'peer' => $peer);
    }

    $response = events_connect_send_unsigned($peer['base_url'], 'status', array(
        'request_id' => $peer['request_id'],
        'nonce'      => $peer['request_nonce'],
    ));

    $json = $response['json'];
    $error = $json && isset($json['error']) && is_string($json['error']) ? $json['error'] : '';

    if($response['error'] !== '' || ($response['status'] !== 200 && $error !== 'unknown_request'))
    {
        $reason = $response['error'] !== '' ? $response['error'] : events_connect_error_text($error, $json);
        events_connect_update_peer($peer['id'], array('last_error' => my_substr($reason, 0, 255)));
        return array('ok' => false, 'error' => $reason, 'peer' => events_connect_peer($peer['id']));
    }

    $data = $json && isset($json['data']) && is_array($json['data']) ? $json['data'] : array();
    $state = $error === 'unknown_request' ? 'unknown' : (isset($data['state']) ? (string)$data['state'] : '');

    $update = array('last_contact_at' => TIME_NOW, 'last_error' => '');
    if(isset($data['unit_name']))
    {
        $name = events_connect_clean_text($data['unit_name'], 120);
        if($name !== '')
        {
            $update['unit_name'] = $name;
        }
    }

    switch($state)
    {
        case 'awaiting':
            events_connect_update_peer($peer['id'], $update);
            break;

        case 'approved':
            $secret = isset($data['secret']) ? (string)$data['secret'] : '';
            if(!preg_match('/^[a-f0-9]{64}$/', $secret))
            {
                events_connect_update_peer($peer['id'], array('last_error' => 'Their approval came without a usable secret.'));
                return array('ok' => false, 'error' => "Their approval came without a usable secret.", 'peer' => events_connect_peer($peer['id']));
            }

            // Kept before it is acknowledged, so an acknowledgement that goes missing is
            // simply sent again, with the same secret, next time this runs.
            $update['secret'] = $secret;
            $update['decided_at'] = TIME_NOW;
            events_connect_update_peer($peer['id'], $update);
            $peer = events_connect_peer($peer['id']);

            $ack = events_connect_send($peer, 'ack', array());
            if(!$ack['ok'])
            {
                events_connect_update_peer($peer['id'], array('last_error' => my_substr($ack['error'], 0, 255)));
                return array('ok' => false, 'error' => $ack['error'], 'peer' => events_connect_peer($peer['id']));
            }

            events_connect_activate($peer);
            break;

        case 'active':
            // They have our acknowledgement; ours went missing on the way back.
            if($peer['secret'] !== '')
            {
                events_connect_update_peer($peer['id'], $update);
                events_connect_activate($peer);
            }
            break;

        case 'rejected':
            $update['status'] = 'rejected';
            $update['reject_note'] = isset($data['note']) ? my_substr(trim((string)$data['note']), 0, 2000) : '';
            $update['reject_permanent'] = !empty($data['permanent']) ? 1 : 0;
            $update['ended_by'] = 'them';
            $update['ended_at'] = TIME_NOW;
            events_connect_update_peer($peer['id'], $update);
            $peer = events_connect_peer($peer['id']);

            require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
            events_connect_notify_admins(
                "Garrison Connect: " . $peer['unit_name'] . " rejected your request",
                events_escape_bbcode($peer['unit_name']) . " rejected your Garrison Connect request."
                . ($peer['reject_note'] !== '' ? "\n\n[quote]" . events_escape_bbcode($peer['reject_note']) . "[/quote]" : '')
                . "\n\n[url=" . events_connect_admin_url($peer) . "]View the request[/url]"
            );
            break;

        default:
            // Withdrawn on their side, or never seen there at all.
            $update['status'] = 'expired';
            $update['ended_by'] = 'them';
            $update['ended_at'] = TIME_NOW;
            events_connect_update_peer($peer['id'], $update);
            break;
    }

    return array('ok' => true, 'error' => '', 'peer' => events_connect_peer($peer['id']));
}

/**
 * Mark a connection active and tell this board's administrators.
 *
 * @param array $peer
 */
function events_connect_activate(array $peer)
{
    events_connect_update_peer($peer['id'], array(
        'status'          => 'active',
        'activated_at'    => TIME_NOW,
        'last_contact_at' => TIME_NOW,
        'last_error'      => '',
    ));
    $peer = events_connect_peer($peer['id']);

    // Each side tells the other its regions, which the other's map of where our events
    // land is keyed by.
    events_connect_queue_config($peer['id']);

    if($peer['direction'] === 'outgoing')
    {
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
        events_connect_notify_admins(
            "Garrison Connect: connected to " . $peer['unit_name'],
            events_escape_bbcode($peer['unit_name']) . " approved your Garrison Connect request.\n\n"
            . "[url=" . events_connect_admin_url($peer) . "]Set up the connection[/url]"
        );
    }
}

/**
 * Approve a request another board made.
 *
 * @param array $peer An incoming request
 * @return array 'ok', 'error' (unescaped), 'peer'
 */
function events_connect_approve(array $peer)
{
    global $mybb;

    if($peer['direction'] !== 'incoming' || !in_array($peer['status'], array('awaiting', 'approved'), true))
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => $peer);
    }

    // Only from awaiting, in one statement: a second click, or a second administrator,
    // must neither hand out a second secret nor approve what was just rejected.
    if($peer['status'] === 'awaiting' && events_connect_update_peer($peer['id'], array(
            'status'     => 'approved',
            'secret'     => bin2hex(random_bytes(32)),
            'decided_by' => (int)$mybb->user['uid'],
            'decided_at' => TIME_NOW,
        ), 'awaiting'))
    {
        events_connect_log('connect_approve', events_connect_peer($peer['id']));
    }

    $peer = events_connect_peer($peer['id']);
    if(!$peer || !in_array($peer['status'], array('approved', 'active'), true))
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => $peer ? $peer : array());
    }
    if($peer['status'] === 'active')
    {
        return array('ok' => true, 'error' => '', 'peer' => $peer);
    }

    // They come and collect it straight away, and acknowledge it, before this answers.
    // If they cannot, the approval waits for them: they ask again on their own.
    events_connect_poke($peer);

    return array('ok' => true, 'error' => '', 'peer' => events_connect_peer($peer['id']));
}

/**
 * Reject a request another board made.
 *
 * @param array $peer An incoming request
 * @param string $note Shown to them, may be empty
 * @param bool $permanent Block them from asking again
 * @return array 'ok', 'error' (unescaped), 'peer'
 */
function events_connect_reject(array $peer, $note, $permanent)
{
    global $db, $mybb;

    if($peer['direction'] !== 'incoming' || $peer['status'] !== 'awaiting')
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => $peer);
    }

    // Only from awaiting: an approval made a moment ago may already have connected them.
    if(!events_connect_update_peer($peer['id'], array(
        'status'           => 'rejected',
        'reject_note'      => my_substr(trim((string)$note), 0, 2000),
        'reject_permanent' => $permanent ? 1 : 0,
        'decided_by'       => (int)$mybb->user['uid'],
        'decided_at'       => TIME_NOW,
        'ended_by'         => 'us',
        'ended_at'         => TIME_NOW,
    ), 'awaiting'))
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => events_connect_peer($peer['id']));
    }

    if($permanent)
    {
        events_connect_block($peer['address'], $peer['unit_name'], $note);
    }

    $peer = events_connect_peer($peer['id']);
    events_connect_log('connect_reject', $peer, array($permanent ? 'permanently' : 'this time'));

    events_connect_poke($peer);

    return array('ok' => true, 'error' => '', 'peer' => $peer);
}

/**
 * Put a board on the block list.
 *
 * @param string $address
 * @param string $unit_name
 * @param string $note
 */
function events_connect_block($address, $unit_name, $note)
{
    global $db, $mybb;

    $db->replace_query("event_plugin_connect_blocks", array(
        'address'    => $db->escape_string($address),
        'unit_name'  => $db->escape_string($unit_name),
        'note'       => $db->escape_string(my_substr(trim((string)$note), 0, 2000)),
        'blocked_by' => (int)$mybb->user['uid'],
        'blocked_at' => TIME_NOW,
    ));
}

/**
 * Take a board off the block list.
 *
 * @param string $address
 */
function events_connect_unblock($address)
{
    global $db;

    $db->delete_query("event_plugin_connect_blocks", "address = '" . $db->escape_string($address) . "'");
}

/**
 * Tell the board that asked that its request has an answer. Carries nothing but which
 * request; they come and collect the answer themselves, which is how they know it is
 * really from this board.
 *
 * @param array $peer
 * @return bool Whether they took it
 */
function events_connect_poke(array $peer)
{
    $response = events_connect_send_unsigned($peer['base_url'], 'poke', array('request_id' => $peer['request_id']), EVENTS_CONNECT_CALLBACK_TIMEOUT);

    if($response['error'] === '' && $response['status'] === 200)
    {
        events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW, 'last_error' => ''));
        return true;
    }

    $reason = $response['error'] !== '' ? $response['error'] : "they gave no usable answer (HTTP " . $response['status'] . ")";
    events_connect_update_peer($peer['id'], array('last_error' => my_substr("Could not tell them: " . $reason, 0, 255)));

    return false;
}

/**
 * Withdraw a request this board made.
 *
 * @param array $peer An outgoing request
 * @return array 'ok', 'error' (unescaped), 'peer'
 */
function events_connect_cancel(array $peer)
{
    if($peer['direction'] !== 'outgoing' || $peer['status'] !== 'requested')
    {
        return array('ok' => false, 'error' => "That request is no longer waiting on an answer.", 'peer' => $peer);
    }

    events_connect_update_peer($peer['id'], array(
        'status'   => 'cancelled',
        'ended_by' => 'us',
        'ended_at' => TIME_NOW,
    ));

    // Best effort: a request they never hear is withdrawn expires on their side anyway.
    events_connect_send_unsigned($peer['base_url'], 'cancel', array(
        'request_id' => $peer['request_id'],
        'nonce'      => $peer['request_nonce'],
    ));

    $peer = events_connect_peer($peer['id']);
    events_connect_log('connect_cancel', $peer);

    return array('ok' => true, 'error' => '', 'peer' => $peer);
}

/**
 * End an active connection from this side.
 *
 * Finished here whether or not they hear about it: the connection is over the moment
 * this board says so. If the message does not reach them, their next signed message is
 * answered with "ended" (410), which ends it on their side too.
 *
 * @param array $peer
 * @return array 'ok', 'error' (unescaped), 'peer', 'told' (whether they heard)
 */
function events_connect_sever(array $peer)
{
    if($peer['status'] !== 'active' && $peer['status'] !== 'approved')
    {
        return array('ok' => false, 'error' => "That connection is not active.", 'peer' => $peer, 'told' => false);
    }

    events_connect_update_peer($peer['id'], array(
        'status'   => 'severed',
        'ended_by' => 'us',
        'ended_at' => TIME_NOW,
    ));
    $peer = events_connect_peer($peer['id']);

    events_connect_after_sever($peer);
    events_connect_log('connect_sever', $peer);

    $told = false;
    if($peer['secret'] !== '')
    {
        $response = events_connect_send($peer, 'sever', array());
        $told = $response['ok'] || $response['severed'];
    }

    return array('ok' => true, 'error' => '', 'peer' => $peer, 'told' => $told);
}

/**
 * Severed by them: record it and tell this board's administrators.
 *
 * @param array $peer
 */
function events_connect_severed_by_them(array $peer)
{
    if($peer['status'] === 'severed')
    {
        return;
    }

    events_connect_update_peer($peer['id'], array(
        'status'   => 'severed',
        'ended_by' => 'them',
        'ended_at' => TIME_NOW,
    ));
    $peer = events_connect_peer($peer['id']);

    events_connect_after_sever($peer);

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
    events_connect_notify_admins(
        "Garrison Connect: " . $peer['unit_name'] . " disconnected",
        events_escape_bbcode($peer['unit_name']) . " ended your Garrison Connect connection.\n\n"
        . "[url=" . events_connect_admin_url($peer) . "]View the connection[/url]"
    );
}

/**
 * Clean up after a connection ends, whichever side ended it: what each side had of the
 * other's comes off.
 *
 * @param array $peer
 */
function events_connect_after_sever(array $peer)
{
    global $plugins;

    // The publishing and signup halves hang their cleanup here.
    if(function_exists('events_connect_publish_after_sever'))
    {
        events_connect_publish_after_sever($peer);
    }
}

/**
 * The scheduled housekeeping for connections: collect answers to this board's requests,
 * expire the ones nobody answered, and forget old nonces.
 *
 * @return array Lines for the task log
 */
function events_connect_housekeeping()
{
    global $db;

    $log = array();

    events_connect_prune_nonces();

    // The notices already acted on, kept long past the fortnight a delivery is retried for,
    // since one set aside can still be retried by hand.
    $db->delete_query("event_plugin_connect_received", "received_at < " . (int)(TIME_NOW - 90 * 86400));

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";
    events_connect_scrub_expired_members();

    // The logo of a board whose request ended without ever connecting: no event of theirs
    // can be on this board to show it.
    $query = $db->simple_select("event_plugin_connect_peers", "*",
        "status IN ('rejected', 'cancelled', 'expired') AND activated_at = 0 AND logo != ''");
    while($peer = $db->fetch_array($query))
    {
        events_connect_delete_peer_logo($peer);
    }

    $request_cutoff = TIME_NOW - EVENTS_CONNECT_REQUEST_DAYS * 86400;
    $approval_cutoff = TIME_NOW - EVENTS_CONNECT_APPROVAL_DAYS * 86400;

    $db->update_query("event_plugin_connect_peers",
        array('status' => 'expired', 'ended_at' => TIME_NOW),
        "status IN ('requested', 'awaiting') AND requested_at < " . (int)$request_cutoff);
    $db->update_query("event_plugin_connect_peers",
        array('status' => 'expired', 'ended_at' => TIME_NOW),
        "status = 'approved' AND decided_at < " . (int)$approval_cutoff);

    $query = $db->simple_select("event_plugin_connect_peers", "*", "direction = 'outgoing' AND status = 'requested'");
    while($peer = $db->fetch_array($query))
    {
        $result = events_connect_collect($peer);
        if(!$result['ok'])
        {
            $log[] = "Could not collect the answer from " . $peer['address'] . ": " . $result['error'];
        }
    }

    return $log;
}
