<?php
/**
 * Garrison Connect: what another board can say to this one, at garrison_connect.php.
 *
 * Every message is a JSON object - {"action", "protocol", "data"} - POSTed to the
 * endpoint with the action in the query string as well, so a server's logs say what each
 * request was. Every answer is JSON: {"data"} on success, {"error": code} otherwise.
 *
 * Two kinds of action. The handshake (events_connect_handshake.php) happens before the
 * boards share a secret, so it is unsigned, and each step proves itself some other way -
 * by calling back, or by holding the request's nonce. Everything else is signed, and is
 * refused before a word of it is read unless the signature, the time and the nonce all
 * check out (events_connect_verify_signed()). Its answers are signed too.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_handshake.php";
require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_signups.php";

/**
 * The actions that need no signature, and what each takes.
 *
 * @return array action => handler
 */
function events_connect_unsigned_actions()
{
    return array(
        'hello'   => 'events_connect_api_hello',
        'request' => 'events_connect_api_request',
        'verify'  => 'events_connect_api_verify',
        'poke'    => 'events_connect_api_poke',
        'status'  => 'events_connect_api_status',
        'cancel'  => 'events_connect_api_cancel',
    );
}

/**
 * The signed actions, and the statuses the sending connection may be in for each.
 *
 * @return array action => array(handler, statuses)
 */
function events_connect_signed_actions()
{
    $actions = array(
        // Sent while the approval is being collected, before it is active.
        'ack'   => array('events_connect_api_ack', array('approved', 'active')),
        'sever' => array('events_connect_api_sever', array('active', 'approved')),
        'ping'  => array('events_connect_api_ping', array('active')),
    );

    // The publishing and signup halves add theirs.
    if(function_exists('events_connect_publish_signed_actions'))
    {
        $actions += events_connect_publish_signed_actions();
    }

    return $actions;
}

/**
 * Answer the request this page was called with, and stop.
 */
function events_connect_api_handle()
{
    global $mybb, $cache;

    header("Cache-Control: no-store");
    header("X-Robots-Tag: noindex, nofollow");

    $plugins_cache = $cache->read('plugins');
    if(empty($plugins_cache['active']['events']))
    {
        events_connect_respond(503, array('error' => 'plugin_inactive'));
    }

    $action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
    $unsigned = events_connect_unsigned_actions();
    $signed = events_connect_signed_actions();

    // Who this board is can be asked by anybody, from a browser too.
    if($action === 'hello')
    {
        events_connect_api_hello(array());
    }

    if(!isset($unsigned[$action]) && !isset($signed[$action]))
    {
        events_connect_respond(404, array('error' => 'unknown_action'));
    }

    if($_SERVER['REQUEST_METHOD'] !== 'POST')
    {
        header("Allow: POST");
        events_connect_respond(405, array('error' => 'invalid'));
    }

    $body = events_connect_read_body();
    if($body === null)
    {
        events_connect_respond(413, array('error' => 'invalid'));
    }

    $message = json_decode($body, true);
    if(!is_array($message) || !isset($message['action']) || $message['action'] !== $action)
    {
        events_connect_respond(400, array('error' => 'invalid'));
    }

    $protocol = isset($message['protocol']) ? (int)$message['protocol'] : 0;
    if($protocol < EVENTS_CONNECT_PROTOCOL_MIN || $protocol > EVENTS_CONNECT_PROTOCOL_MAX)
    {
        events_connect_respond(426, array('error' => 'protocol', 'protocol' => array('min' => EVENTS_CONNECT_PROTOCOL_MIN, 'max' => EVENTS_CONNECT_PROTOCOL_MAX)));
    }

    $data = isset($message['data']) && is_array($message['data']) ? $message['data'] : array();

    if(isset($unsigned[$action]))
    {
        call_user_func($unsigned[$action], $data);
        // Every handler answers, and answering exits.
        events_connect_respond(500, array('error' => 'invalid'));
    }

    list($handler, $statuses) = $signed[$action];

    $check = events_connect_verify_signed($action, events_connect_request_headers(), $body, $statuses);
    if(!isset($check['peer']) || isset($check['error']))
    {
        $signing = isset($check['peer']) ? array('peer' => $check['peer'], 'action' => $action, 'nonce' => $check['nonce']) : null;
        events_connect_respond($check['status'], array('error' => $check['error']), $signing);
    }

    $peer = $check['peer'];
    events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW));

    $signing = array('peer' => $peer, 'action' => $action, 'nonce' => $check['nonce']);
    $answer = call_user_func($handler, $peer, $data);

    $status = isset($answer['status']) ? (int)$answer['status'] : 200;
    // A refusal can say more than its code - which fields were missing, why signups are
    // closed - and is signed like any other answer.
    $payload = isset($answer['error'])
        ? array('error' => $answer['error'], 'data' => isset($answer['data']) ? $answer['data'] : array())
        : array('data' => isset($answer['data']) ? $answer['data'] : array());

    events_connect_respond($status, $payload, $signing);
}

/**
 * The request body, or null when it is bigger than any message.
 *
 * @return string|null
 */
function events_connect_read_body()
{
    $stream = fopen('php://input', 'rb');
    $body = stream_get_contents($stream, EVENTS_CONNECT_MAX_BODY + 1);
    fclose($stream);

    if($body === false || strlen($body) > EVENTS_CONNECT_MAX_BODY)
    {
        return null;
    }

    return $body;
}

/**
 * The request's headers, lower-case name => value, for whatever server API PHP runs
 * under.
 *
 * @return array
 */
function events_connect_request_headers()
{
    $headers = array();
    foreach($_SERVER as $name => $value)
    {
        if(strpos($name, 'HTTP_') === 0 && is_string($value))
        {
            $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
        }
    }

    return $headers;
}

/**
 * Answer, and stop.
 *
 * @param int $status
 * @param array $payload
 * @param array|null $signing 'peer', 'action' and 'nonce' to sign the answer for
 */
function events_connect_respond($status, array $payload, $signing = null)
{
    $body = json_encode($payload);

    http_response_code((int)$status);
    header("Content-Type: application/json; charset=utf-8");

    if($signing && !empty($signing['peer']['secret']))
    {
        $timestamp = TIME_NOW;
        header("X-GC-Timestamp: " . $timestamp);
        header("X-GC-Signature: " . events_connect_signature($signing['peer']['secret'], 'response', $signing['action'],
            events_connect_self_address(), $signing['peer']['address'], $timestamp, $signing['nonce'], $body));
    }

    echo $body;
    exit;
}

// ---------------------------------------------------------------------------
// The handshake
// ---------------------------------------------------------------------------

/**
 * Who this board is.
 *
 * @param array $data
 */
function events_connect_api_hello(array $data)
{
    $ready = events_connect_ready();

    events_connect_respond(200, array(
        'app'          => 'mybb-events',
        'protocol'     => array('min' => EVENTS_CONNECT_PROTOCOL_MIN, 'max' => EVENTS_CONNECT_PROTOCOL_MAX),
        'version'      => events_connect_plugin_version(),
        'unit_name'    => events_connect_unit_name(),
        'base_url'     => events_connect_base_url(),
        'ready'        => $ready,
        'accepting'    => $ready && events_connect_accepting(),
        'capabilities' => events_connect_capabilities(),
    ) + events_connect_self_logo());
}

/**
 * Another board asks to connect.
 *
 * @param array $data
 */
function events_connect_api_request(array $data)
{
    global $db;

    if(!events_connect_ready())
    {
        events_connect_respond(503, array('error' => 'not_ready'));
    }

    if(!events_connect_accepting())
    {
        events_connect_respond(403, array('error' => 'not_accepting'));
    }

    $base_url = isset($data['base_url']) && is_string($data['base_url']) ? events_connect_normalise_url($data['base_url']) : false;
    $request_id = isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : '';
    $nonce = isset($data['nonce']) && is_string($data['nonce']) ? $data['nonce'] : '';
    $unit_name = isset($data['unit_name']) ? events_connect_clean_text($data['unit_name'], 120) : '';

    if($base_url === false || $unit_name === '' || !preg_match('/^[a-f0-9]{32}$/', $request_id) || !preg_match('/^[a-f0-9]{64}$/', $nonce))
    {
        events_connect_respond(400, array('error' => 'invalid'));
    }

    $address = events_connect_address($base_url);
    if($address === events_connect_self_address())
    {
        events_connect_respond(400, array('error' => 'self'));
    }

    $protocol = events_connect_common_protocol(
        isset($data['protocol_min']) ? (int)$data['protocol_min'] : 0,
        isset($data['protocol_max']) ? (int)$data['protocol_max'] : 0
    );
    if(!$protocol)
    {
        events_connect_respond(426, array('error' => 'protocol', 'protocol' => array('min' => EVENTS_CONNECT_PROTOCOL_MIN, 'max' => EVENTS_CONNECT_PROTOCOL_MAX)));
    }

    if(events_connect_is_blocked($address))
    {
        events_connect_respond(403, array('error' => 'blocked'));
    }

    // Checked before calling them back, then again after, under the lock: a request that
    // would be refused is refused without making a call, and two arriving at once from
    // the same board make one row between them.
    $refusal = events_connect_request_refusal($address, $request_id);
    if($refusal === 'duplicate')
    {
        events_connect_respond(202, array('data' => array('state' => 'awaiting')));
    }
    if($refusal)
    {
        events_connect_respond($refusal === 'too_many_requests' ? 429 : 409, array('error' => $refusal));
    }

    // Only the board actually served from that address can confirm it made this request.
    // Which board it asked goes as a hash: a host in front of a firewall that refuses
    // posts carrying its own address would refuse the call (and it never needs more than
    // a comparison).
    $verify = events_connect_send_unsigned($base_url, 'verify', array(
        'request_id' => $request_id,
        'nonce'      => $nonce,
        'to_hash'    => hash('sha256', events_connect_self_address()),
    ));
    if($verify['error'] !== '' || $verify['status'] !== 200 || empty($verify['json']['data']['ok']))
    {
        events_connect_respond(403, array('error' => 'unverified'));
    }

    // The domain's lock as well as the address's, so two subdomains asking at the same
    // moment cannot both find nothing waiting from their domain.
    $domain_lock = 'connect_domain:' . events_connect_registered_domain($address);
    if(!events_acquire_lock($domain_lock, 5))
    {
        events_connect_respond(503, array('error' => 'busy'));
    }
    $lock = events_connect_address_lock($address);
    if(!events_acquire_lock($lock, 5))
    {
        events_release_lock($domain_lock);
        events_connect_respond(503, array('error' => 'busy'));
    }

    $refusal = events_connect_request_refusal($address, $request_id);
    if($refusal)
    {
        events_release_lock($lock);
        events_release_lock($domain_lock);
        if($refusal === 'duplicate')
        {
            events_connect_respond(202, array('data' => array('state' => 'awaiting')));
        }
        events_connect_respond($refusal === 'too_many_requests' ? 429 : 409, array('error' => $refusal));
    }

    $row = array(
        'address'           => $db->escape_string($address),
        'base_url'          => $db->escape_string($base_url),
        'unit_name'         => $db->escape_string($unit_name),
        'direction'         => 'incoming',
        'status'            => 'awaiting',
        'request_id'        => $db->escape_string($request_id),
        'request_nonce'     => hash('sha256', $nonce),
        'peer_protocol'     => $protocol,
        'peer_version'      => $db->escape_string(isset($data['version']) ? events_connect_clean_text($data['version'], 20) : ''),
        'peer_capabilities' => $db->escape_string(implode(',', events_connect_clean_capabilities(isset($data['capabilities']) ? $data['capabilities'] : array()))),
        'peer_fingerprint'  => $db->escape_string($verify['fingerprint']),
        'requested_at'      => TIME_NOW,
        'last_contact_at'   => TIME_NOW,
    );

    // A second request from a board already waiting takes the first one's place: the
    // first one's answer never reached them, or they would not be asking again.
    $waiting = events_connect_live_peer($address);
    if($waiting && $waiting['status'] === 'awaiting')
    {
        $db->update_query("event_plugin_connect_peers", $row, "id = " . (int)$waiting['id']);
        $peer_id = (int)$waiting['id'];
        $new = false;
    }
    // An approval they never collected is answered again: the secret it carried was for a
    // request they have abandoned, and the administrators here are asked afresh.
    elseif($waiting && $waiting['status'] === 'approved')
    {
        $db->update_query("event_plugin_connect_peers", $row + array('secret' => ''), "id = " . (int)$waiting['id']);
        $peer_id = (int)$waiting['id'];
        $new = true;
    }
    else
    {
        $db->insert_query("event_plugin_connect_peers", $row);
        $peer_id = (int)$db->insert_id();
        $new = true;
    }

    events_release_lock($lock);
    events_release_lock($domain_lock);

    // Their address is proven by now, so their logo can be fetched for the request to show.
    // Not under the locks: nothing outbound ever holds one.
    events_connect_receive_logo(events_connect_peer($peer_id), $data);

    if($new)
    {
        $peer = events_connect_peer($peer_id);
        // Their name is whatever they say it is, and the message is MyCode.
        require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
        events_connect_notify_admins(
            "Garrison Connect request from " . $peer['unit_name'],
            events_escape_bbcode($peer['unit_name']) . " (" . events_escape_bbcode($peer['address']) . ") asked to connect.\n\n"
            . "[url=" . events_connect_admin_url($peer) . "]Review the request[/url]"
        );
    }

    events_connect_respond(202, array('data' => array('state' => 'awaiting')));
}

/**
 * Why a request from a board cannot be taken right now.
 *
 * @param string $address
 * @param string $request_id
 * @return string '' when it can; 'duplicate' when it is the request already waiting;
 *                otherwise an error code
 */
function events_connect_request_refusal($address, $request_id)
{
    global $db;

    $live = events_connect_live_peer($address);
    if($live)
    {
        if($live['direction'] === 'incoming' && $live['status'] === 'awaiting')
        {
            return $live['request_id'] === $request_id ? 'duplicate' : '';
        }

        // Approved, but never collected: the answer to their first request went missing,
        // so they gave up on it and know nothing of the approval. A new one replaces it.
        if($live['direction'] === 'incoming' && $live['status'] === 'approved' && $live['request_id'] !== $request_id)
        {
            return '';
        }

        // Asked by this board already - approving that is the way to connect.
        return $live['status'] === 'requested' ? 'pending_request' : 'already_connected';
    }

    // One waiting request per domain, so whoever holds a wildcard certificate cannot fill
    // every place with subdomains and lock genuine garrisons out until they expire. The
    // second is refused rather than taking the first one's place: two units on one shared
    // domain must not silently knock each other's requests out.
    $domain = events_connect_registered_domain($address);
    $waiting = 0;
    $query = $db->simple_select("event_plugin_connect_peers", "address", "status = 'awaiting'");
    while($row = $db->fetch_array($query))
    {
        if($row['address'] !== $address && events_connect_registered_domain($row['address']) === $domain)
        {
            return 'domain_waiting';
        }
        $waiting++;
    }

    return $waiting >= EVENTS_CONNECT_MAX_WAITING ? 'too_many_requests' : '';
}

/**
 * The board this one asked confirms the request came from here.
 *
 * @param array $data
 */
function events_connect_api_verify(array $data)
{
    $peer = events_connect_outgoing_request($data, array('requested'));

    // The board calling must be the one this board asked, or a board that was asked
    // could pass the request on to a third and have this board vouch for it there.
    $to_hash = isset($data['to_hash']) && is_string($data['to_hash']) ? $data['to_hash'] : '';
    if(!$peer || !hash_equals(hash('sha256', $peer['address']), $to_hash))
    {
        events_connect_respond(404, array('error' => 'unknown_request'));
    }

    events_connect_respond(200, array('data' => array('ok' => true)));
}

/**
 * The board this one asked has an answer: go and collect it.
 *
 * @param array $data
 */
function events_connect_api_poke(array $data)
{
    global $db;

    $request_id = isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : '';
    if(!preg_match('/^[a-f0-9]{32}$/', $request_id))
    {
        events_connect_respond(400, array('error' => 'invalid'));
    }

    $peer = $db->fetch_array($db->simple_select("event_plugin_connect_peers", "*",
        "request_id = '" . $db->escape_string($request_id) . "' AND direction = 'outgoing'"));
    if(!$peer)
    {
        events_connect_respond(404, array('error' => 'unknown_request'));
    }

    $result = events_connect_collect($peer);

    events_connect_respond(200, array('data' => array('state' => $result['peer']['status'])));
}

/**
 * The board that asked collects the answer to its request.
 *
 * @param array $data
 */
function events_connect_api_status(array $data)
{
    $peer = events_connect_incoming_request($data);
    if(!$peer)
    {
        events_connect_respond(404, array('error' => 'unknown_request'));
    }

    events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW));

    $answer = array('state' => $peer['status'], 'unit_name' => events_connect_unit_name()) + events_connect_self_logo();

    switch($peer['status'])
    {
        case 'approved':
            // Only while uncollected: once they have acknowledged it, it is never sent
            // again.
            $answer['secret'] = $peer['secret'];
            break;

        case 'rejected':
            $answer['note'] = (string)$peer['reject_note'];
            $answer['permanent'] = (bool)$peer['reject_permanent'];
            break;
    }

    events_connect_respond(200, array('data' => $answer));
}

/**
 * The board that asked withdraws its request.
 *
 * @param array $data
 */
function events_connect_api_cancel(array $data)
{
    $peer = events_connect_incoming_request($data);
    if(!$peer)
    {
        events_connect_respond(404, array('error' => 'unknown_request'));
    }

    if(in_array($peer['status'], array('awaiting', 'approved'), true))
    {
        events_connect_update_peer($peer['id'], array(
            'status'   => 'cancelled',
            'ended_by' => 'them',
            'ended_at' => TIME_NOW,
        ));
    }

    events_connect_respond(200, array('data' => array('state' => 'cancelled')));
}

/**
 * The request another board made of this one, if the nonce in $data is its nonce.
 *
 * @param array $data
 * @return array|null
 */
function events_connect_incoming_request(array $data)
{
    global $db;

    $request_id = isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : '';
    $nonce = isset($data['nonce']) && is_string($data['nonce']) ? $data['nonce'] : '';
    if(!preg_match('/^[a-f0-9]{32}$/', $request_id) || !preg_match('/^[a-f0-9]{64}$/', $nonce))
    {
        return null;
    }

    $peer = $db->fetch_array($db->simple_select("event_plugin_connect_peers", "*",
        "request_id = '" . $db->escape_string($request_id) . "' AND direction = 'incoming'"));

    if(!$peer || !hash_equals($peer['request_nonce'], hash('sha256', $nonce)))
    {
        return null;
    }

    return $peer;
}

/**
 * The request this board made, if the nonce in $data is its nonce.
 *
 * @param array $data
 * @param array $statuses
 * @return array|null
 */
function events_connect_outgoing_request(array $data, array $statuses)
{
    global $db;

    $request_id = isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : '';
    $nonce = isset($data['nonce']) && is_string($data['nonce']) ? $data['nonce'] : '';
    if(!preg_match('/^[a-f0-9]{32}$/', $request_id) || !preg_match('/^[a-f0-9]{64}$/', $nonce))
    {
        return null;
    }

    $peer = $db->fetch_array($db->simple_select("event_plugin_connect_peers", "*",
        "request_id = '" . $db->escape_string($request_id) . "' AND direction = 'outgoing'"));

    if(!$peer || !in_array($peer['status'], $statuses, true) || !hash_equals($peer['request_nonce'], $nonce))
    {
        return null;
    }

    return $peer;
}

// ---------------------------------------------------------------------------
// Signed messages
// ---------------------------------------------------------------------------

/**
 * The board this one approved has collected the approval.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_ack(array $peer, array $data)
{
    if($peer['status'] === 'approved')
    {
        events_connect_activate($peer);
    }

    return array('data' => array('state' => 'active'));
}

/**
 * The other board has ended the connection.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_sever(array $peer, array $data)
{
    events_connect_severed_by_them($peer);

    return array('data' => array('state' => 'severed'));
}

/**
 * The other board checks in, and says what it now runs.
 *
 * @param array $peer
 * @param array $data
 * @return array
 */
function events_connect_api_ping(array $peer, array $data)
{
    events_connect_record_peer_info($peer, $data);

    return array('data' => events_connect_self_info());
}

/**
 * Check in with every active connection: refresh what each runs, and find out about any
 * that ended without this board hearing.
 *
 * @return array Lines for the task log
 */
function events_connect_ping_all()
{
    $log = array();

    foreach(events_connect_active_peers() as $peer)
    {
        $response = events_connect_send($peer, 'ping', events_connect_self_info());
        if($response['ok'])
        {
            events_connect_record_peer_info($peer, $response['data']);
            events_connect_update_peer($peer['id'], array('last_contact_at' => TIME_NOW, 'last_error' => ''));
        }
        elseif($response['severed'])
        {
            events_connect_severed_by_them($peer);
            $log[] = $peer['unit_name'] . " has ended the connection.";
        }
        else
        {
            events_connect_update_peer($peer['id'], array('last_error' => my_substr($response['error'], 0, 255)));
            $log[] = "Could not reach " . $peer['unit_name'] . ": " . $response['error'];
        }
    }

    return $log;
}
