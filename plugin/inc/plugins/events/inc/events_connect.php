<?php
/**
 * Garrison Connect: two boards running this plugin, linked so that each can publish its
 * events on the other.
 *
 * This file is the plumbing every part of it shares - who this board is, how it talks to
 * another one, and how it knows a message really came from the board it says it did. The
 * conversation itself (the handshake and everything after it) is events_connect_api.php,
 * which answers the endpoint at garrison_connect.php; the Admin CP's half is
 * admin/events_admin_connect.php.
 *
 * How a board proves who it is
 *
 * A board is its address: the https URL it is served from, less the scheme
 * ("forum.example.org", or "example.org/forum" for a board in a folder). Nothing is ever
 * trusted for claiming an address; the claim is tested by calling that address back over
 * HTTPS, which curl checks against the operating system's trust store - peer and host -
 * and never with verification turned off. Only the board actually served from that domain
 * can answer the call. That is how a request is checked when it arrives, and how the
 * requester checks the approval it collects (events_connect_api.php).
 *
 * Sending each other certificates would prove nothing: the public half of a certificate
 * is what every visitor to the site is handed, and PHP on shared hosting has no access to
 * the private half. A certificate's fingerprint is recorded and never pinned -
 * certificates renew every few months - and not shown either: nobody can act on one.
 *
 * Once a connection is approved the two boards share a secret, and every message after
 * that is signed with it (events_connect_signature()), stamped and numbered so it cannot
 * be replayed, and still sent over verified HTTPS.
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

/**
 * The conversation this build speaks, and the oldest it still understands. A message
 * carries the version it was written in, and a board that cannot read it says so (426)
 * rather than guessing.
 */
define('EVENTS_CONNECT_PROTOCOL_MIN', 1);
define('EVENTS_CONNECT_PROTOCOL_MAX', 1);

/** The endpoint every board answers on, at its root. */
define('EVENTS_CONNECT_ENDPOINT', 'garrison_connect.php');

/**
 * Seconds a signed message's stamp may be off this board's clock, either way. Wide enough
 * for two hosts whose clocks have drifted, narrow enough that a captured message is no use
 * for long - and the nonce stops it being used twice inside the window anyway.
 */
define('EVENTS_CONNECT_CLOCK_SKEW', 300);

/** How long a nonce is remembered: comfortably longer than the window it guards. */
define('EVENTS_CONNECT_NONCE_TTL', 900);

/** Seconds to wait on another board, to connect and in all. */
define('EVENTS_CONNECT_CONNECT_TIMEOUT', 4);
define('EVENTS_CONNECT_TIMEOUT', 10);

/** The most a board reads from another, either way. */
define('EVENTS_CONNECT_MAX_BODY', 1048576);

/** Requests waiting on an administrator, past which more are refused. */
define('EVENTS_CONNECT_MAX_WAITING', 20);

/** Days a request may wait to be approved, and an approval to be collected. */
define('EVENTS_CONNECT_REQUEST_DAYS', 30);
define('EVENTS_CONNECT_APPROVAL_DAYS', 14);

/**
 * The statuses a connection can be in. Only one connection to an address is ever in a
 * live one (events_connect_live_statuses()); the rest are history.
 *
 *   requested  we asked them, and are waiting on their answer
 *   awaiting   they asked us, and are waiting on ours
 *   approved   we approved their request and are waiting for them to collect it
 *   active     connected
 *   rejected   refused, by whichever side was asked
 *   cancelled  withdrawn by the side that asked
 *   expired    nobody answered in time
 *   severed    ended by either side, after it was active
 *
 * @return array
 */
function events_connect_live_statuses()
{
    return array('requested', 'awaiting', 'approved', 'active');
}

/**
 * What this build can do, as advertised to other boards. Each is turned on by a part of
 * the feature, and a board only sends another what that board says it can take - which is
 * what lets two garrisons run different versions of the plugin.
 *
 * @return array
 */
function events_connect_capabilities()
{
    return array('events', 'signups', 'credits');
}

/**
 * The plugin version this board runs.
 *
 * @return string
 */
function events_connect_plugin_version()
{
    if(!function_exists('events_info'))
    {
        require_once MYBB_ROOT . "inc/plugins/events.php";
    }

    $info = events_info();

    return $info['version'];
}

/**
 * Fill in what MyBB expects a page view to have set up, for the endpoint and the task,
 * which have no session.
 *
 * Another board's event is announced here, and its signups changed, by requests that come
 * from no browser: garrison_connect.php, and the task (from a page's task image, or from
 * cron with no web server at all). MyBB's post and PM handlers still read the usergroup
 * cache global.php loads, the posting user's moderation flags, and the client's IP - on
 * PHP 8 each one missing is a logged warning, on 7.4 a notice nobody saw.
 */
function events_connect_boot_context()
{
    global $mybb, $cache, $groupscache;

    if(empty($groupscache))
    {
        $groupscache = $cache->read('usergroups');
    }

    if(empty($_SERVER['REMOTE_ADDR']))
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    // Nobody is logged in: the board itself, as a guest would be seen.
    $mybb->user = array_merge(array(
        'uid'              => 0,
        'username'         => '',
        'usergroup'        => 1,
        'additionalgroups' => '',
        'displaygroup'     => 1,
        'moderateposts'    => 0,
        'moderationtime'   => 0,
        'suspendposting'   => 0,
        'suspensiontime'   => 0,
        'postnum'          => 0,
        'threadnum'        => 0,
        'lastpost'         => 0,
    ), is_array($mybb->user) ? $mybb->user : array());

    if(empty($mybb->usergroup))
    {
        $mybb->usergroup = usergroup_permissions((int)$mybb->user['usergroup']);
    }
}

// ---------------------------------------------------------------------------
// Addresses
// ---------------------------------------------------------------------------

/**
 * A board's address in canonical form, from whatever an administrator typed.
 *
 * Accepts a bare domain, a domain with a folder, or a full URL to the board (its index
 * page included), and gives back "https://host[:port][/path]": the host in lower case and
 * ASCII (an internationalised name is converted the way DNS spells it), no default port,
 * no trailing slash, no query and no file name. The folder keeps its case, since the web
 * server matches it case and all. https only - a board that cannot be
 * reached over verified HTTPS cannot be connected to at all.
 *
 * @param string $url
 * @return string|false false when it is not a usable address
 */
function events_connect_normalise_url($url)
{
    $url = trim((string)$url);
    if($url === '' || strlen($url) > 255 || preg_match('/\s/', $url))
    {
        return false;
    }

    if(!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url))
    {
        $url = 'https://' . $url;
    }

    $parts = @parse_url($url);
    if(!$parts || empty($parts['host']) || strtolower($parts['scheme']) !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']))
    {
        return false;
    }

    $host = strtolower($parts['host']);
    if(preg_match('/[^\x20-\x7e]/', $host))
    {
        if(!function_exists('idn_to_ascii'))
        {
            return false;
        }
        $host = defined('INTL_IDNA_VARIANT_UTS46')
            ? idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46)
            : idn_to_ascii($host);
        if($host === false)
        {
            return false;
        }
    }

    // A name with at least one dot. Bare IP addresses are refused: no public certificate
    // authority issues for them, so nothing served at one could pass verification.
    if(!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host)
        || preg_match('/^[0-9.]+$/', $host))
    {
        return false;
    }

    $port = isset($parts['port']) ? (int)$parts['port'] : 443;
    if($port < 1 || $port > 65535)
    {
        return false;
    }

    // The board's folder, without the page somebody copied it from.
    $path = isset($parts['path']) ? $parts['path'] : '';
    $path = preg_replace('#/[^/]*\.php$#i', '', $path);
    $path = rtrim($path, '/');
    if($path !== '' && !preg_match('#^(?:/[A-Za-z0-9._~-]+)+$#', $path))
    {
        return false;
    }

    $normal = 'https://' . $host . ($port !== 443 ? ':' . $port : '') . $path;

    return strlen($normal) <= 191 + 8 ? $normal : false;
}

/**
 * A board's address: its canonical URL without the scheme. What a board is known by on
 * every other board, in every row that names it and in every signed message.
 *
 * @param string $base_url Canonical, from events_connect_normalise_url()
 * @return string
 */
function events_connect_address($base_url)
{
    return (string)preg_replace('#^https://#', '', (string)$base_url);
}

/**
 * The domain a board's address is registered under - "501st.co" for scg.501st.co, and
 * "redback.com.au" for forum.redback.com.au - which is what one party controls, and so what
 * at most one waiting request is allowed per (events_connect_request_refusal()).
 *
 * A heuristic rather than the public suffix list: a two-letter country domain whose second
 * level is three letters or fewer (com.au, co.uk, org.nz, ne.jp) is taken to be the
 * country's, so the name under it is the registered one. Where it guesses wrong it keeps
 * two boards apart rather than putting them together, which is the side to be wrong on.
 *
 * @param string $address events_connect_address()
 * @return string
 */
function events_connect_registered_domain($address)
{
    $host = strtolower((string)preg_replace('#[:/].*$#', '', (string)$address));
    $labels = explode('.', $host);
    $count = count($labels);

    $take = $count > 2 && strlen($labels[$count - 1]) === 2 && strlen($labels[$count - 2]) <= 3 ? 3 : 2;

    return implode('.', array_slice($labels, -min($take, $count)));
}

/**
 * The URL this board is reached at by other boards.
 *
 * The board URL, unless config.php names another - which only a board reached by a
 * different name inside its own network needs (the test boards do; see
 * scripts/connect-env.sh). There is deliberately no Admin CP setting for it: a board
 * that got it wrong would be telling every board it connected to to call somebody else.
 *
 * @return string Canonical, or '' when the board is not served over https
 */
function events_connect_base_url()
{
    global $mybb;

    $url = !empty($mybb->config['events_connect_url'])
        ? $mybb->config['events_connect_url']
        : $mybb->settings['bburl'];

    $normal = events_connect_normalise_url($url);

    return $normal === false ? '' : $normal;
}

/**
 * @return string This board's address, '' when it has none
 */
function events_connect_self_address()
{
    $base = events_connect_base_url();

    return $base === '' ? '' : events_connect_address($base);
}

/**
 * The name this board's garrison goes by on every board it connects to: what members
 * from here are shown under there ("Southern Cross Garrison: kevin_kevin").
 *
 * @return string
 */
function events_connect_unit_name()
{
    return trim((string)events_get_setting('unit_name'));
}

/**
 * This garrison's logo, as the Garrison Connect tab stored it.
 *
 * @return string A path from the board root, '' for none
 */
function events_connect_unit_logo()
{
    return trim((string)events_get_setting('unit_logo'));
}

/**
 * The logo as other boards are told about it: where to fetch it, at this board's own
 * address (the only one they will fetch from), and its hash, so they fetch it again only
 * when it changes.
 *
 * @return array 'logo_url' and 'logo_hash', both '' for none
 */
function events_connect_self_logo()
{
    $path = events_connect_unit_logo();
    $base_url = events_connect_base_url();
    $hash = $path !== '' && $base_url !== '' && is_file(MYBB_ROOT . $path) ? hash_file('sha256', MYBB_ROOT . $path) : false;

    if(!$hash)
    {
        return array('logo_url' => '', 'logo_hash' => '');
    }

    return array('logo_url' => rtrim($base_url, '/') . '/' . ltrim($path, '/'), 'logo_hash' => $hash);
}

/**
 * Keep a copy of the logo a connected board says it has, when it is new to this board.
 *
 * Fetched only from an https address on the board's own base URL, through the same
 * verified call as everything else, and kept only if it passes the checks an uploaded
 * logo does. Anything that goes wrong leaves the copy there was: a logo is never a reason
 * for a message to fail.
 *
 * Only for a live connection, which a request is from the moment its board has proved its
 * address (the verify call) - so the request can show who is asking. A request that ends
 * without ever connecting has its copy deleted by housekeeping.
 *
 * @param array $peer
 * @param array $info What they said about themselves; a board that says nothing about a
 *                    logo (an older plugin) is left as it is
 */
function events_connect_receive_logo(array $peer, array $info)
{
    if(!array_key_exists('logo_url', $info) || !isset($peer['logo']) || !in_array($peer['status'], events_connect_live_statuses(), true))
    {
        return;
    }

    $url = is_string($info['logo_url']) ? trim($info['logo_url']) : '';
    $hash = isset($info['logo_hash']) && is_string($info['logo_hash']) ? strtolower(trim($info['logo_hash'])) : '';

    if($url === '')
    {
        if($peer['logo'] !== '' || $peer['logo_hash'] !== '')
        {
            events_connect_delete_peer_logo($peer);
        }
        return;
    }

    if(!preg_match('/^[a-f0-9]{64}$/', $hash) || ($hash === $peer['logo_hash'] && $peer['logo'] !== ''))
    {
        return;
    }

    $base = rtrim((string)$peer['base_url'], '/') . '/';
    if(strpos($url, $base) !== 0 || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https'
        || strpos($url, '..') !== false || strpbrk($url, "?#\\") !== false)
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_units.php";

    $response = events_connect_http($url, null, array(), 5);
    if($response['error'] !== '' || $response['status'] !== 200 || !hash_equals($hash, hash('sha256', $response['body'])))
    {
        return;
    }

    $path = events_store_unit_logo_contents($response['body'], events_unit_logo_extension(parse_url($url, PHP_URL_PATH)));
    if($path === '')
    {
        return;
    }

    events_connect_update_peer($peer['id'], array('logo' => $path, 'logo_hash' => $hash));
    events_delete_unit_logo($peer['logo']);
}

/**
 * Forget a connected board's logo, and delete this board's copy of it.
 *
 * @param array $peer
 */
function events_connect_delete_peer_logo(array $peer)
{
    if(empty($peer['logo']) && empty($peer['logo_hash']))
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_units.php";

    events_connect_update_peer($peer['id'], array('logo' => '', 'logo_hash' => ''));
    events_delete_unit_logo((string)$peer['logo']);
}

/**
 * What this board says about itself in a ping, its answer, and its config.
 *
 * @return array
 */
function events_connect_self_info()
{
    return array(
        'unit_name'    => events_connect_unit_name(),
        'version'      => events_connect_plugin_version(),
        'protocol_min' => EVENTS_CONNECT_PROTOCOL_MIN,
        'protocol_max' => EVENTS_CONNECT_PROTOCOL_MAX,
        'capabilities' => events_connect_capabilities(),
    ) + events_connect_self_logo();
}

/**
 * Keep what a connected board says about itself.
 *
 * @param array $peer
 * @param array $info
 */
function events_connect_record_peer_info(array $peer, array $info)
{
    $update = array();

    $name = isset($info['unit_name']) ? events_connect_clean_text($info['unit_name'], 120) : '';
    if($name !== '')
    {
        $update['unit_name'] = $name;
    }

    if(isset($info['version']))
    {
        $update['peer_version'] = events_connect_clean_text($info['version'], 20);
    }

    if(isset($info['protocol_min'], $info['protocol_max']))
    {
        $update['peer_protocol'] = events_connect_common_protocol((int)$info['protocol_min'], (int)$info['protocol_max']);
    }

    if(isset($info['capabilities']))
    {
        $update['peer_capabilities'] = implode(',', events_connect_clean_capabilities($info['capabilities']));
    }

    if($update)
    {
        events_connect_update_peer($peer['id'], $update);
    }

    events_connect_receive_logo($peer, $info);
}

/**
 * Whether other boards may ask to connect to this one.
 *
 * @return bool
 */
function events_connect_accepting()
{
    return (string)events_get_setting('connect_accept') !== '0';
}

/**
 * What stops this board connecting to anything, in the order an administrator has to
 * deal with it. Empty when nothing does.
 *
 * @return array Unescaped sentences
 */
function events_connect_setup_problems()
{
    $problems = array();

    if(events_connect_unit_name() === '')
    {
        $problems[] = "Name your garrison.";
    }

    if(events_connect_base_url() === '')
    {
        $problems[] = "Your board URL must start with https://.";
    }

    if(!function_exists('curl_init'))
    {
        $problems[] = "PHP's cURL extension is missing.";
    }

    return $problems;
}

/**
 * @return bool
 */
function events_connect_ready()
{
    return !events_connect_setup_problems();
}

// ---------------------------------------------------------------------------
// Talking to another board
// ---------------------------------------------------------------------------

/**
 * Whether an IP address is one a board may call: not private, loopback, link-local or
 * otherwise reserved, by MyBB's own list in config.php. Another board is somebody else's
 * server on the internet, and an address that names this one's own network is somebody
 * trying to use the board to reach what it can see and they cannot.
 *
 * @param string $ip
 * @return bool
 */
function events_connect_address_allowed($ip)
{
    global $mybb;

    // The test boards all live on a Docker network, which is private by definition.
    if(!empty($mybb->config['events_connect_allow_private']))
    {
        return true;
    }

    $packed = my_inet_pton($ip);
    if($packed === false)
    {
        return false;
    }

    $disallowed = isset($mybb->config['disallowed_remote_addresses']) ? (array)$mybb->config['disallowed_remote_addresses'] : array();
    // MyBB's list, with the ranges every board should refuse whatever config.php says.
    // The IPv6 ones that carry an IPv4 address inside them (::/96, NAT64, 6to4) are refused
    // whole rather than unpacked, since none of them is how a board is reached.
    $disallowed = array_merge($disallowed, array('0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
        '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/4',
        '240.0.0.0/4', '::/96', '::1', '::ffff:0:0/96', '64:ff9b::/96', '2002::/16', 'fc00::/7', 'fe80::/10'));

    foreach(array_unique($disallowed) as $range)
    {
        $bounds = fetch_ip_range($range);
        if(is_array($bounds))
        {
            if(strcmp($bounds[0], $packed) <= 0 && strcmp($bounds[1], $packed) >= 0)
            {
                return false;
            }
        }
        elseif($bounds === $packed || $range === $ip)
        {
            return false;
        }
    }

    return true;
}

/**
 * Call another board.
 *
 * Over HTTPS only, verified against the system's trust store, never following a redirect
 * (a board that has moved has a new address, and connecting to it is a new connection).
 * The name is resolved once and the connection pinned to that address, so a name that
 * resolves to a public address when checked and a private one when used cannot slip past
 * events_connect_address_allowed().
 *
 * @param string $url An https URL
 * @param string|null $body JSON to POST, or null to GET
 * @param array $headers Extra request headers, "Name: value"
 * @param int $timeout Seconds in all
 * @return array 'status' (0 when no answer came), 'body', 'headers' (lower-case name =>
 *               value), 'json' (decoded body, or null), 'fingerprint' (SHA-256 of the
 *               certificate it presented, colon separated) and 'error' (what went wrong,
 *               unescaped, '' when an answer came)
 */
function events_connect_http($url, $body = null, array $headers = array(), $timeout = EVENTS_CONNECT_TIMEOUT)
{
    global $mybb;

    $result = array('status' => 0, 'body' => '', 'headers' => array(), 'json' => null, 'fingerprint' => '', 'error' => '');

    if(!function_exists('curl_init'))
    {
        $result['error'] = "this server has no cURL extension";
        return $result;
    }

    $parts = @parse_url($url);
    if(!$parts || empty($parts['host']) || strtolower($parts['scheme']) !== 'https')
    {
        $result['error'] = "that is not an https address";
        return $result;
    }

    $host = strtolower($parts['host']);
    $port = isset($parts['port']) ? (int)$parts['port'] : 443;

    $addresses = get_ip_by_hostname($host);
    if(!$addresses)
    {
        $result['error'] = "no server could be found at " . $host;
        return $result;
    }

    $ip = $addresses[0];
    if(!events_connect_address_allowed($ip))
    {
        $result['error'] = $host . " is on a private or reserved network address";
        return $result;
    }

    $received = '';
    $too_big = false;
    $response_headers = array();

    $ch = curl_init($url);
    $options = array(
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => EVENTS_CONNECT_CONNECT_TIMEOUT,
        CURLOPT_TIMEOUT        => (int)$timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CERTINFO       => true,
        CURLOPT_RESOLVE        => array($host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)),
        CURLOPT_USERAGENT      => 'MyBB-Events-GarrisonConnect/' . events_connect_plugin_version(),
        CURLOPT_HTTPHEADER     => array_merge(array('Accept: application/json'), $headers),
        CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$response_headers)
        {
            $pair = explode(':', $line, 2);
            if(count($pair) === 2)
            {
                $response_headers[strtolower(trim($pair[0]))] = trim($pair[1]);
            }
            return strlen($line);
        },
        // Read into a string ourselves, so a board that answers with more than any
        // message could need is cut off rather than read into memory whole.
        CURLOPT_WRITEFUNCTION  => function($ch, $chunk) use (&$received, &$too_big)
        {
            if(strlen($received) + strlen($chunk) > EVENTS_CONNECT_MAX_BODY)
            {
                $too_big = true;
                return 0;
            }
            $received .= $chunk;
            return strlen($chunk);
        },
    );

    // A host whose PHP names its own bundle. Otherwise curl's default, which is the
    // system store. Verification is never turned off for want of one.
    $bundle = get_ca_bundle_path();
    if($bundle)
    {
        $options[CURLOPT_CAINFO] = $bundle;
    }

    if(defined('CURLOPT_DISALLOW_USERNAME_IN_URL'))
    {
        $options[CURLOPT_DISALLOW_USERNAME_IN_URL] = true;
    }

    if($body !== null)
    {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }

    curl_setopt_array($ch, $options);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $certinfo = curl_getinfo($ch, CURLINFO_CERTINFO);
    // A handle closes itself from PHP 8 on, and 8.5 deprecates closing it by hand.
    if(PHP_VERSION_ID < 80000)
    {
        curl_close($ch);
    }
    unset($ch);

    $result['fingerprint'] = events_connect_certinfo_fingerprint($certinfo);

    if($too_big)
    {
        $result['error'] = "it answered with more than any message should hold";
        return $result;
    }

    if($ok === false || $errno)
    {
        $result['error'] = events_connect_curl_error($errno, $host);
        return $result;
    }

    $result['status'] = $status;
    $result['body'] = $received;
    $result['headers'] = $response_headers;

    $json = json_decode($received, true);
    $result['json'] = is_array($json) ? $json : null;

    return $result;
}

/**
 * Say what a failed call ran into, in terms an administrator can act on.
 *
 * @param int $errno
 * @param string $host
 * @return string Unescaped
 */
function events_connect_curl_error($errno, $host)
{
    switch($errno)
    {
        case 6:
            return "no server could be found at " . $host;
        case 7:
            return "nothing answered at " . $host;
        case 28:
            return $host . " took too long to answer";
        case 35:
            return "a secure connection to " . $host . " could not be set up";
        case 51:
        case 60:
        case 58:
        case 77:
        case 83:
            return "the certificate " . $host . " presented is not one this server trusts for that name";
        default:
            return "the connection to " . $host . " failed (cURL error " . (int)$errno . ")";
    }
}

/**
 * The SHA-256 fingerprint of the certificate a server presented, from curl's CERTINFO.
 *
 * @param mixed $certinfo
 * @return string "AB:CD:..." or '' when there is nothing to read it from
 */
function events_connect_certinfo_fingerprint($certinfo)
{
    if(!is_array($certinfo) || empty($certinfo[0]['Cert']) || !function_exists('openssl_x509_fingerprint'))
    {
        return '';
    }

    $hash = @openssl_x509_fingerprint($certinfo[0]['Cert'], 'sha256');
    if(!$hash)
    {
        return '';
    }

    return strtoupper(implode(':', str_split($hash, 2)));
}

/**
 * A board's endpoint URL.
 *
 * @param string $base_url
 * @param string $action
 * @return string
 */
function events_connect_endpoint($base_url, $action)
{
    return rtrim($base_url, '/') . '/' . EVENTS_CONNECT_ENDPOINT . '?action=' . rawurlencode($action);
}

/**
 * Send a message that needs no signature: the handshake, before there is a secret.
 *
 * @param string $base_url
 * @param string $action
 * @param array $data
 * @param int $timeout
 * @return array As events_connect_http()
 */
function events_connect_send_unsigned($base_url, $action, array $data, $timeout = EVENTS_CONNECT_TIMEOUT)
{
    $body = json_encode(array('action' => $action, 'protocol' => EVENTS_CONNECT_PROTOCOL_MAX, 'data' => $data));

    return events_connect_http(events_connect_endpoint($base_url, $action), $body, array(), $timeout);
}

/**
 * Ask a board who it is.
 *
 * @param string $base_url
 * @return array 'ok', 'error' (unescaped), and on success 'info': what it says about
 *               itself, cleaned, plus 'fingerprint'
 */
function events_connect_hello($base_url)
{
    $response = events_connect_http(events_connect_endpoint($base_url, 'hello'));

    if($response['error'] !== '')
    {
        return array('ok' => false, 'error' => $response['error']);
    }

    $json = $response['json'];
    if($response['status'] !== 200 || !$json || !isset($json['app']) || $json['app'] !== 'mybb-events')
    {
        return array('ok' => false, 'error' => "there is no board running the Event Management plugin at that address, or its plugin is too old for Garrison Connect");
    }

    $info = array(
        'unit_name'    => isset($json['unit_name']) && is_string($json['unit_name']) ? events_connect_clean_text($json['unit_name'], 120) : '',
        'base_url'     => isset($json['base_url']) && is_string($json['base_url']) ? events_connect_normalise_url($json['base_url']) : false,
        'version'      => isset($json['version']) && is_string($json['version']) ? events_connect_clean_text($json['version'], 20) : '',
        'protocol_min' => isset($json['protocol']['min']) ? (int)$json['protocol']['min'] : 0,
        'protocol_max' => isset($json['protocol']['max']) ? (int)$json['protocol']['max'] : 0,
        'accepting'    => !empty($json['accepting']),
        'ready'        => !empty($json['ready']),
        'capabilities' => events_connect_clean_capabilities(isset($json['capabilities']) ? $json['capabilities'] : array()),
        'fingerprint'  => $response['fingerprint'],
    );

    return array('ok' => true, 'error' => '', 'info' => $info);
}

/**
 * The protocol two boards would speak, or 0 when their ranges do not overlap.
 *
 * @param int $their_min
 * @param int $their_max
 * @return int
 */
function events_connect_common_protocol($their_min, $their_max)
{
    $protocol = min(EVENTS_CONNECT_PROTOCOL_MAX, (int)$their_max);

    return $protocol >= max(EVENTS_CONNECT_PROTOCOL_MIN, (int)$their_min) ? $protocol : 0;
}

/**
 * Text another board sent, made safe to keep: a string, single line, control characters
 * gone, cut to length. Escaping for output is still the renderer's job.
 *
 * @param mixed $value
 * @param int $length
 * @return string
 */
function events_connect_clean_text($value, $length)
{
    if(!is_string($value) && !is_int($value) && !is_float($value))
    {
        return '';
    }

    $value = (string)$value;
    if(function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8'))
    {
        return '';
    }

    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

    return trim(my_substr(trim(preg_replace('/\s+/u', ' ', $value)), 0, $length));
}

/**
 * @param mixed $capabilities
 * @return array Known-looking capability names
 */
function events_connect_clean_capabilities($capabilities)
{
    $clean = array();
    foreach(is_array($capabilities) ? $capabilities : array() as $capability)
    {
        if(is_string($capability) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $capability))
        {
            $clean[] = $capability;
        }
    }

    return array_values(array_unique($clean));
}

// ---------------------------------------------------------------------------
// Signed messages
// ---------------------------------------------------------------------------

/**
 * The signature on a message between two connected boards.
 *
 * Covers which way it is going and between whom, so a message from A to B cannot be
 * reflected back at A or passed on to C; when, and its nonce, so it cannot be replayed;
 * and a hash of the body, so not a byte of it can change. A response is signed as well,
 * bound to the nonce of the request it answers, so an answer cannot be swapped for
 * another.
 *
 * @param string $secret Hex
 * @param string $kind 'request' or 'response'
 * @param string $action
 * @param string $from Address of the board that wrote it
 * @param string $to Address of the board it is for
 * @param int $timestamp
 * @param string $nonce
 * @param string $body
 * @return string Hex
 */
function events_connect_signature($secret, $kind, $action, $from, $to, $timestamp, $nonce, $body)
{
    $message = "GC1\n" . $kind . "\n" . $action . "\n" . $from . "\n" . $to . "\n" . (int)$timestamp . "\n" . $nonce . "\n" . hash('sha256', (string)$body);

    return hash_hmac('sha256', $message, (string)$secret);
}

/**
 * @return string 32 hex characters
 */
function events_connect_random_hex()
{
    return bin2hex(random_bytes(16));
}

/**
 * Send a signed message to a connected board and check the answer is signed by it too.
 *
 * @param array $peer The connection's row
 * @param string $action
 * @param array $data
 * @param int $timeout
 * @return array 'ok' (a signed 2xx came back), 'status', 'data' (the answer's data),
 *               'error' (unescaped), 'code' (the error code they sent, '' for none, for
 *               a caller that acts on which refusal it was), 'severed' (they say, signed,
 *               that they have ended the connection)
 */
function events_connect_send($peer, $action, array $data, $timeout = EVENTS_CONNECT_TIMEOUT)
{
    $result = array('ok' => false, 'status' => 0, 'data' => array(), 'error' => '', 'code' => '', 'severed' => false);

    $from = events_connect_self_address();
    if($from === '' || empty($peer['secret']))
    {
        $result['error'] = "this board is not set up to connect";
        return $result;
    }

    $to = $peer['address'];
    $timestamp = TIME_NOW;
    $nonce = events_connect_random_hex();
    $body = json_encode(array('action' => $action, 'protocol' => EVENTS_CONNECT_PROTOCOL_MAX, 'data' => $data));

    $headers = array(
        'X-GC-From: ' . $from,
        'X-GC-Timestamp: ' . $timestamp,
        'X-GC-Nonce: ' . $nonce,
        'X-GC-Signature: ' . events_connect_signature($peer['secret'], 'request', $action, $from, $to, $timestamp, $nonce, $body),
    );

    $response = events_connect_http(events_connect_endpoint($peer['base_url'], $action), $body, $headers, $timeout);
    $result['status'] = $response['status'];

    if($response['error'] !== '')
    {
        $result['error'] = $response['error'];
        return $result;
    }

    // An unsigned answer is only ever an error, and is reported as one - never acted on.
    $signature = isset($response['headers']['x-gc-signature']) ? $response['headers']['x-gc-signature'] : '';
    $response_timestamp = isset($response['headers']['x-gc-timestamp']) ? (int)$response['headers']['x-gc-timestamp'] : 0;
    $expected = events_connect_signature($peer['secret'], 'response', $action, $to, $from, $response_timestamp, $nonce, $response['body']);
    $signed = $signature !== '' && hash_equals($expected, $signature)
        && abs(TIME_NOW - $response_timestamp) <= EVENTS_CONNECT_CLOCK_SKEW;

    $json = $response['json'];
    $error = $json && isset($json['error']) && is_string($json['error']) ? $json['error'] : '';
    $result['code'] = $error;

    if(!$signed)
    {
        $result['error'] = $error !== ''
            ? events_connect_error_text($error, $json)
            : "its answer was not signed by the board it is connected to (HTTP " . $response['status'] . ")";
        return $result;
    }

    $result['data'] = $json && isset($json['data']) && is_array($json['data']) ? $json['data'] : array();

    if($response['status'] === 410)
    {
        $result['severed'] = true;
        $result['error'] = "they have ended the connection";
        return $result;
    }

    if($response['status'] < 200 || $response['status'] >= 300)
    {
        $result['error'] = events_connect_error_text($error, $json);
        return $result;
    }

    $result['ok'] = true;

    return $result;
}

/**
 * Words for an error code another board sent back.
 *
 * @param string $code
 * @param array|null $json
 * @return string Unescaped
 */
function events_connect_error_text($code, $json = null)
{
    $messages = array(
        'not_accepting'      => "they are not accepting connection requests",
        'not_ready'          => "their board is not set up for Garrison Connect yet",
        'blocked'            => "they do not accept connection requests from this board",
        'self'               => "that is this board",
        'already_connected'  => "you are already connected",
        'pending_request'    => "they have already asked to connect to this board; approve their request instead",
        'busy'               => "they were busy; try again in a moment",
        'too_many_requests'  => "they have too many requests waiting already; try again later",
        'domain_waiting'     => "a request from another board on your domain is already waiting on an answer there; try again once it has been answered",
        'unverified'         => "they could not confirm the request came from this board",
        'protocol'           => "your two versions of the plugin cannot talk to each other; one of you needs to update",
        'unknown_request'    => "they have no record of that request",
        'unknown_board'      => "they have no connection with this board",
        'bad_signature'      => "they did not accept this board's signature",
        'stale'              => "the clocks on your two servers disagree by more than five minutes",
        'replay'             => "they had already received that message",
        'unknown_action'     => "their version of the plugin does not understand that yet",
        'invalid'            => "they did not understand the message",
        'not_active'         => "the connection is not active",
        'plugin_inactive'    => "the Event Management plugin is not active on their board",
    );

    if(isset($messages[$code]))
    {
        return $messages[$code];
    }

    return $code !== '' ? "they refused it (" . events_connect_clean_text($code, 40) . ")" : "they gave no usable answer";
}

/**
 * Check a signed message arriving from another board, before anything in it is read.
 *
 * @param string $action
 * @param array $headers Lower-case name => value
 * @param string $body
 * @param array $statuses Which statuses the sending connection may be in
 * @return array 'peer' (the connection row) when it checks out, otherwise 'status' and
 *               'error' (a code), with 'peer' set when the sender is known but the
 *               connection has ended - which is answered, signed, with 410
 */
function events_connect_verify_signed($action, array $headers, $body, array $statuses = array('active'))
{
    global $db;

    // As the sender wrote it: its host is lower case already, and its folder is a path the
    // web server matches case and all.
    $from = isset($headers['x-gc-from']) ? trim($headers['x-gc-from']) : '';
    $timestamp = isset($headers['x-gc-timestamp']) ? $headers['x-gc-timestamp'] : '';
    $nonce = isset($headers['x-gc-nonce']) ? $headers['x-gc-nonce'] : '';
    $signature = isset($headers['x-gc-signature']) ? $headers['x-gc-signature'] : '';

    if($from === '' || !preg_match('/^\d{1,12}$/', $timestamp) || !preg_match('/^[a-f0-9]{32}$/', $nonce)
        || !preg_match('/^[a-f0-9]{64}$/', $signature))
    {
        return array('status' => 401, 'error' => 'bad_signature');
    }

    $self = events_connect_self_address();

    // The most recent connection with that address - live, or the last one to end.
    $query = $db->simple_select("event_plugin_connect_peers", "*",
        "address = '" . $db->escape_string($from) . "' AND secret != ''",
        array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 1));
    $peer = $db->fetch_array($query);
    if(!$peer)
    {
        return array('status' => 401, 'error' => 'unknown_board');
    }

    $expected = events_connect_signature($peer['secret'], 'request', $action, $from, $self, (int)$timestamp, $nonce, $body);
    if(!hash_equals($expected, $signature))
    {
        return array('status' => 401, 'error' => 'bad_signature');
    }

    if(abs(TIME_NOW - (int)$timestamp) > EVENTS_CONNECT_CLOCK_SKEW)
    {
        return array('status' => 401, 'error' => 'stale');
    }

    // Recorded before anything is acted on, so the same message arriving twice at once
    // is acted on once: the second insert is the one that finds the row there.
    $db->write_query("INSERT IGNORE INTO " . TABLE_PREFIX . "event_plugin_connect_nonces (peer_id, nonce, seen_at)
        VALUES (" . (int)$peer['id'] . ", '" . $db->escape_string($nonce) . "', " . TIME_NOW . ")");
    if($db->affected_rows() < 1)
    {
        return array('status' => 409, 'error' => 'replay');
    }

    if(!in_array($peer['status'], $statuses, true))
    {
        // They signed it with a secret we issued, so they are owed a signed answer: an
        // ended connection is ended on their side too, even if the message saying so was
        // never delivered.
        if(in_array($peer['status'], array('severed', 'rejected', 'cancelled', 'expired'), true))
        {
            return array('status' => 410, 'error' => 'not_active', 'peer' => $peer, 'nonce' => $nonce);
        }

        return array('status' => 409, 'error' => 'not_active', 'peer' => $peer, 'nonce' => $nonce);
    }

    return array('peer' => $peer, 'nonce' => $nonce);
}

/**
 * Forget nonces too old to matter.
 */
function events_connect_prune_nonces()
{
    global $db;

    $db->delete_query("event_plugin_connect_nonces", "seen_at < " . (int)(TIME_NOW - EVENTS_CONNECT_NONCE_TTL));
}

// ---------------------------------------------------------------------------
// Connections
// ---------------------------------------------------------------------------

/**
 * @param int $id
 * @return array|null
 */
function events_connect_peer($id)
{
    global $db;

    $peer = $db->fetch_array($db->simple_select("event_plugin_connect_peers", "*", "id = " . (int)$id));

    return $peer ? $peer : null;
}

/**
 * The live connection with an address, if there is one.
 *
 * @param string $address
 * @return array|null
 */
function events_connect_live_peer($address)
{
    global $db;

    $query = $db->simple_select("event_plugin_connect_peers", "*",
        "address = '" . $db->escape_string($address) . "' AND status IN ('" . implode("','", events_connect_live_statuses()) . "')",
        array('order_by' => 'id', 'order_dir' => 'DESC', 'limit' => 1));
    $peer = $db->fetch_array($query);

    return $peer ? $peer : null;
}

/**
 * Every active connection.
 *
 * @return array id => row
 */
function events_connect_active_peers()
{
    global $db;

    $peers = array();
    $query = $db->simple_select("event_plugin_connect_peers", "*", "status = 'active'", array('order_by' => 'unit_name'));
    while($peer = $db->fetch_array($query))
    {
        $peers[(int)$peer['id']] = $peer;
    }

    return $peers;
}

/**
 * Change a connection's row.
 *
 * @param int $id
 * @param array $values Unescaped
 * @param string|null $only_from Only if its status is still this, for a decision two
 *                               administrators could make at once
 * @return bool Whether the row was changed
 */
function events_connect_update_peer($id, array $values, $only_from = null)
{
    global $db;

    $row = array();
    foreach($values as $name => $value)
    {
        $row[$name] = is_int($value) ? $value : $db->escape_string((string)$value);
    }

    $where = "id = " . (int)$id;
    if($only_from !== null)
    {
        $where .= " AND status = '" . $db->escape_string($only_from) . "'";
    }
    $db->update_query("event_plugin_connect_peers", $row, $where);

    return $only_from === null || $db->affected_rows() > 0;
}

/**
 * The name a connection's lock is held under: one per address, so two requests to or from
 * the same board cannot both decide there is no connection yet and make one each.
 *
 * @param string $address
 * @return string
 */
function events_connect_address_lock($address)
{
    return 'connect_address:' . $address;
}

/**
 * Whether a board is on the block list.
 *
 * @param string $address
 * @return bool
 */
function events_connect_is_blocked($address)
{
    global $db;

    return $db->num_rows($db->simple_select("event_plugin_connect_blocks", "address",
        "address = '" . $db->escape_string($address) . "'")) > 0;
}

/**
 * Write a change to a connection to the Administrator Log.
 *
 * @param string $action connect_request, connect_approve, connect_reject, connect_sever...
 * @param array $peer
 * @param array $extra Further values for the log line, after the connection's id and name
 */
function events_connect_log($action, array $peer, array $extra = array())
{
    events_log_action($action, array_merge(array((int)$peer['id'], $peer['unit_name'] !== '' ? $peer['unit_name'] : $peer['address']), $extra));
}

/**
 * Members who can reach the Admin CP, who are told about anything another board does to a
 * connection: a request arriving, a connection ended, an event taken off their board.
 *
 * @return array uid => users row
 */
function events_connect_admins()
{
    global $db, $cache;

    $gids = array();
    foreach((array)$cache->read('usergroups') as $gid => $group)
    {
        if(!empty($group['cancp']))
        {
            $gids[] = (int)$gid;
        }
    }

    if(!$gids)
    {
        return array();
    }

    $conditions = array("usergroup IN (" . implode(',', $gids) . ")");
    foreach($gids as $gid)
    {
        $conditions[] = "CONCAT(',', additionalgroups, ',') LIKE '%," . $gid . ",%'";
    }

    $admins = array();
    $query = $db->simple_select("users", "*", implode(' OR ', $conditions), array('order_by' => 'uid'));
    while($user = $db->fetch_array($query))
    {
        $admins[(int)$user['uid']] = $user;
    }

    return $admins;
}

/**
 * Tell this board's administrators something, one PM each.
 *
 * One each rather than one PM to them all: MyBB refuses a PM whole if any one recipient
 * cannot take it, and one administrator with PMs turned off would otherwise silence the
 * notice for every other. Sent as a notice from the board itself (no sender), the way the
 * reminder task's are.
 *
 * @param string $subject
 * @param string $message MyCode
 * @return int How many were sent
 */
function events_connect_notify_admins($subject, $message)
{
    global $mybb;

    require_once MYBB_ROOT . "inc/datahandlers/pm.php";

    // Called from the endpoint and the task, neither of which loads a user. MyBB's PM
    // handler compares every recipient against the sender's uid.
    if(!isset($mybb->user['uid']))
    {
        $mybb->user['uid'] = 0;
    }

    $sent = 0;
    foreach(events_connect_admins() as $admin)
    {
        $pmhandler = new PMDataHandler();
        $pmhandler->admin_override = true;
        $pmhandler->set_data(array(
            'subject'   => my_substr($subject, 0, 85),
            'message'   => $message,
            'fromid'    => 0,
            'toid'      => array((int)$admin['uid']),
            'ipaddress' => my_inet_pton('127.0.0.1'),
            'options'   => array('savecopy' => 0, 'signature' => 0, 'disablesmilies' => 0, 'readreceipt' => 0),
        ));

        if($pmhandler->validate_pm())
        {
            $pmhandler->insert_pm();
            $sent++;
        }
    }

    return $sent;
}

/**
 * The link to a connection's page in the Admin CP, for a PM to an administrator.
 *
 * @param array $peer
 * @return string
 */
function events_connect_admin_url(array $peer)
{
    global $mybb, $config;

    $admin_dir = !empty($config['admin_dir']) ? $config['admin_dir'] : 'admin';

    return $mybb->settings['bburl'] . '/' . $admin_dir . '/index.php?module=events&action=connect&connect_action=view&id=' . (int)$peer['id'];
}

// ---------------------------------------------------------------------------
// Events other boards publish here
// ---------------------------------------------------------------------------
//
// The light half - what any page showing an event needs to ask about one. Receiving,
// filing and removing them is events_connect_mirror.php.

/**
 * Whether an event is another board's, published here through Garrison Connect.
 *
 * @param array $event
 * @return bool
 */
function events_connect_is_mirror($event)
{
    return is_array($event) && !empty($event['connect_mirror_id']);
}

/**
 * The record of another board's event, by its id. Read once per request.
 *
 * @param int $mirror_id
 * @return array|null
 */
function events_connect_mirror_row($mirror_id)
{
    global $db;
    static $mirrors = array();

    $mirror_id = (int)$mirror_id;
    if(!array_key_exists($mirror_id, $mirrors))
    {
        $row = $mirror_id ? $db->fetch_array($db->simple_select("event_plugin_connect_mirrors", "*", "id = " . $mirror_id)) : null;
        $mirrors[$mirror_id] = $row ? $row : null;
    }

    return $mirrors[$mirror_id];
}

/**
 * The board an event shown here came from.
 *
 * @param array $event
 * @return array|null The connection's row
 */
function events_connect_mirror_peer(array $event)
{
    static $peers = array();

    $mirror = events_connect_is_mirror($event) ? events_connect_mirror_row($event['connect_mirror_id']) : null;
    if(!$mirror)
    {
        return null;
    }

    $peer_id = (int)$mirror['peer_id'];
    if(!array_key_exists($peer_id, $peers))
    {
        $peers[$peer_id] = events_connect_peer($peer_id);
    }

    return $peers[$peer_id];
}

/**
 * Whether an event is another board's, with signups taken there for members here.
 *
 * @param array $event
 * @return bool
 */
function events_connect_is_full_mirror($event)
{
    if(!events_connect_is_mirror($event))
    {
        return false;
    }

    $mirror = events_connect_mirror_row($event['connect_mirror_id']);

    return $mirror && $mirror['mode'] === 'full';
}

/**
 * Who runs another board's event, for the card, the signup form and the announcement -
 * the same shape events_event_unit() gives for a region another unit runs.
 *
 * @param array $event
 * @return array|null 'unit', 'logo_url', 'signup_url', 'mode' (oot or full)
 */
function events_connect_mirror_unit(array $event)
{
    $mirror = events_connect_mirror_row($event['connect_mirror_id']);
    $peer = events_connect_mirror_peer($event);
    if(!$mirror || !$peer)
    {
        return null;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_units.php";

    return array(
        'unit'       => $peer['unit_name'],
        'logo_url'   => isset($peer['logo']) ? events_unit_logo_url($peer['logo']) : '',
        // Out of territory, the real signup sheet is the event on their board. With full
        // signups, signing up here is signing up there.
        'signup_url' => $mirror['mode'] === 'oot' ? (string)$mirror['remote_url'] : '',
        'mode'       => $mirror['mode'],
    );
}

/**
 * Why another board's event cannot be changed here.
 *
 * @param array $event
 * @return string Unescaped
 */
function events_connect_mirror_refusal(array $event)
{
    $peer = events_connect_mirror_peer($event);
    $name = $peer ? $peer['unit_name'] : 'another garrison';

    return "This event is run by " . $name . ". It can only be changed on their board.";
}

/**
 * Who another board's event is announced as here: the member the connection names, or,
 * with nobody named, the garrison itself - a post with no account behind it, under their
 * name.
 *
 * @param array $event
 * @return array 'uid' and 'username'
 */
function events_connect_mirror_author(array $event)
{
    global $mybb;

    $peer = events_connect_mirror_peer($event);

    if($peer && !empty($peer['announce_uid']))
    {
        $user = get_user((int)$peer['announce_uid']);
        if($user)
        {
            return array('uid' => (int)$user['uid'], 'username' => $user['username']);
        }
    }

    $name = $peer ? $peer['unit_name'] : 'Garrison Connect';
    $max = isset($mybb->settings['maxnamelength']) ? (int)$mybb->settings['maxnamelength'] : 30;

    return array('uid' => 0, 'username' => my_substr($name, 0, max(3, $max)));
}
