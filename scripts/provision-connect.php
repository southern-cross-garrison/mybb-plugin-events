<?php
/**
 * Gives a board its identity for the Garrison Connect suite.
 *
 * Board A is the main suite's board; B and C start as copies of its database (see
 * scripts/connect-restore.sh), so on those this also makes the copy a board of its own:
 * its address, its name, and a cookie prefix so a browser holding sessions on two boards
 * at once (both on localhost) keeps them apart.
 *
 * The copies' fixture users keep A's uids but not A's names - b_trooper1 rather than
 * trooper1. A member on one board and a member on another who share a uid must never be
 * taken for one another, and with identical names a test could not see it if they were.
 *
 * Run inside a board's container, with CONNECT_BOARD (and for B and C, CONNECT_BASE_URL)
 * set in its environment. Idempotent.
 */

define('IN_MYBB', 1);
define('MYBB_ROOT', '/var/www/html/');
define('THIS_SCRIPT', 'provision-connect.php');
define('NO_ONLINE', 1);

require_once MYBB_ROOT . 'inc/init.php';

$mybb->dev_mode = 1;

function fail($msg) { fwrite(STDERR, "PROVISION ERROR: " . $msg . "\n"); exit(1); }

$board = getenv('CONNECT_BOARD');
$units = array(
    'a' => 'Southern Cross Garrison',
    'b' => 'Redback Garrison',
    'c' => 'Bayside Squad',
);
if(!isset($units[$board]))
{
    fail("CONNECT_BOARD must be one of " . implode(', ', array_keys($units)));
}

$settings = array('events_unit_name' => $units[$board]);

if($board !== 'a')
{
    $base_url = getenv('CONNECT_BASE_URL');
    if(!$base_url)
    {
        fail("CONNECT_BASE_URL is required for board {$board}");
    }

    $settings += array(
        'bburl'        => $base_url,
        'homeurl'      => $base_url,
        'bbname'       => $units[$board] . ' Test Forum',
        'cookieprefix' => $board . '_',
    );

    // The fixture users, renamed. Skipped for a name that already has the prefix, so a
    // second run renames nothing twice.
    $fixtures_file = MYBB_ROOT . 'events-fixtures.json';
    $fixtures = json_decode((string)file_get_contents($fixtures_file), true);
    if(!is_array($fixtures) || empty($fixtures['users']))
    {
        fail("no fixture map at {$fixtures_file}");
    }

    $prefix = $board . '_';
    $renamed = array();
    $users = array('admin' => 1) + $fixtures['users'];
    foreach($users as $username => $uid)
    {
        $name = strpos($username, $prefix) === 0 ? $username : $prefix . $username;
        $db->update_query('users', array('username' => $db->escape_string($name)), 'uid = ' . (int)$uid);
        if($username !== 'admin')
        {
            $renamed[$name] = (int)$uid;
        }
    }
    $fixtures['users'] = $renamed;
    file_put_contents($fixtures_file, json_encode($fixtures, JSON_PRETTY_PRINT));
}

// Inserted if the board's plugin is older than the setting, which a fresh copy of a
// snapshot taken before the setting existed would be.
foreach($settings as $name => $value)
{
    if($db->num_rows($db->simple_select('settings', 'sid', "name = '" . $db->escape_string($name) . "'")) == 0)
    {
        fail("setting {$name} is missing - re-provision board A (scripts/provision.php) and snapshot it");
    }
    $db->update_query('settings', array('value' => $db->escape_string($value)), "name = '" . $db->escape_string($name) . "'");
}
rebuild_settings();

if($board !== 'a')
{
    // What db-restore.sh does for board A after loading the snapshot: regenerate the
    // theme's cached stylesheets from the restored rows (or the board renders in stock
    // MyBB CSS), and bring every member's activity stamps to the clock (or the first page
    // view dies with "BIGINT UNSIGNED value is out of range").
    require_once MYBB_ROOT . 'admin/inc/functions_themes.php';
    $query = $db->simple_select('themestylesheets', 'tid, name, stylesheet');
    while($sheet = $db->fetch_array($query))
    {
        cache_stylesheet((int)$sheet['tid'], $sheet['name'], $sheet['stylesheet']);
    }
    $roots = $db->simple_select('themes', 'tid', 'pid = 0');
    while($theme = $db->fetch_array($roots))
    {
        update_theme_stylesheet_list((int)$theme['tid'], false, true);
    }

    $now = (int)time();
    $db->write_query("UPDATE " . TABLE_PREFIX . "users SET lastactive = {$now}, lastvisit = {$now}, timeonline = 0");
    $db->write_query("UPDATE " . TABLE_PREFIX . "sessions SET time = {$now}");
}

echo "PROVISION OK\n";
