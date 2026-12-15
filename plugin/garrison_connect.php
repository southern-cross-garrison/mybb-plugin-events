<?php
/**
 * MyBB Event Plugin - Garrison Connect endpoint
 *
 * Where other boards running the plugin talk to this one: asking to connect, and once
 * connected, publishing events and signing members up. Nothing here is for a browser.
 * See events_connect.php for how a board proves who it is, and events_connect_api.php
 * for what it can say.
 *
 * Booted the way MyBB's own task.php is - init.php, the board's plugins, its language -
 * rather than through global.php: there is no session to load, no page to theme, and a
 * board closed for maintenance still has to answer the boards it is connected to.
 */

define("IN_MYBB", 1);
define("THIS_SCRIPT", "garrison_connect.php");
define("NO_ONLINE", 1);

require_once dirname(__FILE__) . "/inc/init.php";

$lang->set_language($mybb->settings['bblanguage']);
$lang->load("global");
$lang->load("messages");

require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect_api.php";

// Nobody is logged in, and MyBB's post and PM handlers expect somebody to be.
$mybb->user = array('uid' => 0);
events_connect_boot_context();

events_connect_api_handle();
