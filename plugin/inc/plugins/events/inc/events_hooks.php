<?php
/**
 * MyBB Event Plugin - Hooks
 */

if(!defined("IN_MYBB"))
{
    die("Direct initialization of this file is not allowed.");
}

/**
 * Register the plugin's front-end hooks.
 *
 * Called from inc/plugins/events.php on every request (MyBB includes active plugin
 * files on each page load); registering inside _activate() would only ever run once.
 */
function events_register_hooks()
{
    global $plugins;

    global $templatelist;

    $plugins->add_hook("pre_output_page", "events_nav_menu");

    // A forum events are announced in offers a coordinator Create Event before Post Thread.
    $plugins->add_hook("forumdisplay_threadlist", "events_forum_create_event_button");

    // The calendar subscription page, inside the User CP as well as off the events toolbar.
    $plugins->add_hook("usercp_menu_built", "events_usercp_nav");
    $plugins->add_hook("usercp_start", "events_usercp_calendar_feed");
    $plugins->add_hook("usercp_start", "events_usercp_troops");

    // An event is read in its announcement thread, with the event card standing in for the
    // thread's first post - see events_thread_postbit().
    $plugins->add_hook("showthread_start", "events_thread_display");
    $plugins->add_hook("postbit", "events_thread_postbit");
    $plugins->add_hook("showthread_linear", "events_restore_postbit_templates");
    $plugins->add_hook("showthread_threaded", "events_restore_postbit_templates");

    // This runs while global.php is including plugins, which is before it caches the
    // page's templates - so the card's templates can join showthread's own batch rather
    // than costing a query each on every event thread.
    if(defined('THIS_SCRIPT') && THIS_SCRIPT === 'showthread.php' && isset($templatelist))
    {
        $templatelist .= ',events_postbit,events_event_card,events_rsvp_list';
    }

    // Opening an event thread from a listing goes to the top of it, where the event is,
    // rather than to the first unread reply. Priority 20 so it runs after Smart Thread
    // Link, whose value it overrides.
    $plugins->add_hook("forumdisplay_thread_end", "events_thread_link_to_start", 20);
    $plugins->add_hook("search_results_thread", "events_thread_link_to_start", 20);
    $plugins->add_hook("usercp_thread_subscriptions_thread", "events_thread_link_to_start", 20);
    $plugins->add_hook("usercp_latest_threads_thread", "events_thread_link_to_start", 20);

    // Keeping an event's announcement thread away from a member excluded from that event.
    // MyBB has no per-thread permission, so there is no single place to say "not for you"
    // - every surface that can name a thread has to be told separately. See
    // events_hidden_thread_ids() for what is hidden and why the troop report is not.
    $plugins->add_hook("global_intermediate", "events_block_hidden_thread");
    $plugins->add_hook("xmlhttp", "events_block_hidden_thread");
    $plugins->add_hook("archive_start", "events_block_hidden_thread");
    $plugins->add_hook("forumdisplay_get_threads", "events_hide_threads_in_forum");
    $plugins->add_hook("build_forumbits_forum", "events_hide_thread_in_forumbit");
    $plugins->add_hook("usercp_forumsubscriptions_end", "events_hide_threads_in_forum_subscriptions");
    $plugins->add_hook("showthread_linear", "events_mark_similar_threads");
    $plugins->add_hook("showthread_threaded", "events_mark_similar_threads");
    $plugins->add_hook("showthread_end", "events_hide_similar_threads");
    $plugins->add_hook("search_do_search_process", "events_hide_threads_in_search");
    $plugins->add_hook("search_results_start", "events_hide_threads_in_saved_search");
    $plugins->add_hook("syndication_get_posts", "events_hide_threads_in_feed");
    $plugins->add_hook("archive_forum_start", "events_archive_forum_start");
    $plugins->add_hook("archive_forum_end", "events_hide_threads_in_archive_forum");
    $plugins->add_hook("build_friendly_wol_location_end", "events_hide_thread_in_wol_location");
    $plugins->add_hook("stats_end", "events_hide_threads_in_stats");
    $plugins->add_hook("reputation_vote", "events_hide_thread_in_reputation");
    $plugins->add_hook("class_moderation_copy_thread", "events_refuse_announcement_copy");

    // The signup's prerequisites step shows who a Legion ID belongs to as it is typed.
    $plugins->add_hook("xmlhttp", "events_xmlhttp_legion_lookup");
}

/**
 * xmlhttp.php?action=events_legion_lookup&legion_id=N: who a Legion ID belongs to, from the
 * 501st Legion API, so a member typing theirs in can see what they are linking.
 *
 * Answers {"status": "found", "name", "garrison", "costumes"}, {"status": "classified"} (a
 * member whose details are private on 501st.com, or an ID nobody holds) or
 * {"status": "unavailable"} when the API cannot be asked. For members only, and carrying
 * the post key, so the board is not an open relay to the API.
 *
 * @return void
 */
function events_xmlhttp_legion_lookup()
{
    global $mybb, $lang, $charset;

    if($mybb->get_input('action') !== 'events_legion_lookup')
    {
        return;
    }

    if(empty($mybb->user['uid']) || !verify_post_check($mybb->get_input('my_post_key'), true))
    {
        xmlhttp_error($lang->invalid_post_code);
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_legion_api.php";

    $member = events_legion_api_member(events_legion_id_number($mybb->get_input('legion_id')));
    if($member === null)
    {
        $result = array('status' => 'unavailable');
    }
    elseif(!$member['found'])
    {
        $result = array('status' => 'classified');
    }
    else
    {
        $result = array('status' => 'found') + $member;
        unset($result['found']);
    }

    header("Content-type: application/json; charset={$charset}");
    echo json_encode($result);
    exit;
}

/**
 * The threads this request's member may not read, or an empty list.
 *
 * Every hook below opens with this, so it is written to cost nothing for the member it
 * does not apply to: guests hold no exclusions, and for everybody else the lookup is one
 * query for the whole request.
 *
 * @return array of int thread id
 */
function events_request_hidden_threads()
{
    global $mybb;

    if(empty($mybb->user['uid']))
    {
        return array();
    }

    // Only events_hooks.php is loaded on every request (see inc/plugins/events.php), so
    // the helper has to be pulled in here rather than assumed.
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    return events_hidden_thread_ids();
}

/**
 * The thread, post, attachment and poll ids this request names, each 0 when it names none.
 *
 * pid and aid are not always a post and an attachment. MyBB reuses both names: polls.php
 * calls a poll's id pid, report.php calls a profile's uid and a reputation's rid pid when
 * the report is not about a post, and announcements.php and modcp.php call an
 * announcement's id aid. Read as a post or an attachment, those refuse an unrelated poll or
 * announcement whose id happens to match something in a hidden thread - and let a poll that
 * really is in one through. So pid is a post everywhere but those two pages, and aid is an
 * attachment only on attachment.php, which is the one page that serves attachments.
 *
 * newreply.php names a second post as replyto, the post its Quote button quotes, and
 * fills the reply box with that post's whole message whatever thread the tid names.
 *
 * @return array (int thread id, array of int post ids, int attachment id, int poll id)
 */
function events_request_thread_refs()
{
    global $mybb;

    $script = defined('THIS_SCRIPT') ? THIS_SCRIPT : '';

    $thread_id = $mybb->get_input('tid', MyBB::INPUT_INT);
    $post_id = $mybb->get_input('pid', MyBB::INPUT_INT);
    $attachment_id = 0;
    $poll_id = 0;

    if($script === 'polls.php')
    {
        $poll_id = $post_id;
        $post_id = 0;
    }
    else if($script === 'report.php' && !in_array($mybb->get_input('type'), array('', 'post'), true))
    {
        $post_id = 0;
    }

    $post_ids = $post_id > 0 ? array($post_id) : array();

    if($script === 'newreply.php' && $mybb->get_input('replyto', MyBB::INPUT_INT) > 0)
    {
        $post_ids[] = $mybb->get_input('replyto', MyBB::INPUT_INT);
    }

    // attachment.php takes a thumbnail's id in place of aid, and prefers it when both are sent.
    if($script === 'attachment.php')
    {
        $attachment_id = isset($mybb->input['thumbnail'])
            ? $mybb->get_input('thumbnail', MyBB::INPUT_INT)
            : $mybb->get_input('aid', MyBB::INPUT_INT);
    }

    return array($thread_id, $post_ids, $attachment_id, $poll_id);
}

/**
 * The post ids in the multiquote cookie, which newreply.php, newthread.php and xmlhttp.php's
 * get_multiquoted all quote in full without asking which thread each post is in.
 *
 * @return array of int
 */
function events_multiquote_post_ids()
{
    global $mybb;

    if(empty($mybb->cookies['multiquote']) || !is_string($mybb->cookies['multiquote']))
    {
        return array();
    }

    // MyBB writes the list with '|' and, after a partial quote in newreply.php, with ','.
    $ids = array_map('intval', preg_split('/[|,]/', $mybb->cookies['multiquote']));

    return array_slice(array_values(array_unique(array_filter($ids, function($id) { return $id > 0; }))), 0, 100);
}

/**
 * Take the posts in hidden threads out of the multiquote cookie for this request.
 *
 * Filtered rather than refused: the cookie is built up while browsing, and the other posts
 * in it are the member's own business. Only $mybb->cookies is changed - every page that
 * quotes reads it from there - so the browser's cookie is left as it was.
 */
function events_drop_hidden_quotes(array $post_ids, array $hidden)
{
    global $mybb, $db;

    $hidden_posts = array();
    $query = $db->simple_select("posts", "pid, tid", "pid IN (" . implode(',', $post_ids) . ")");
    while($post = $db->fetch_array($query))
    {
        if(in_array((int)$post['tid'], $hidden, true))
        {
            $hidden_posts[] = (int)$post['pid'];
        }
    }

    if(empty($hidden_posts))
    {
        return;
    }

    $kept = array_diff($post_ids, $hidden_posts);
    if(empty($kept))
    {
        unset($mybb->cookies['multiquote']);
    }
    else
    {
        $mybb->cookies['multiquote'] = implode('|', $kept);
    }
}

/**
 * Turn away any request that names a hidden announcement thread.
 *
 * One gate for every page that renders a thread or one of its posts, rather than a hook
 * per script: showthread, printthread, newreply, editpost, showpost, sendthread,
 * ratethread, polls, report, moderation and attachment all name their thread by a tid, a
 * post's pid or an attachment's aid, and a page added by a later MyBB that does the same
 * is covered the day it ships. See events_request_thread_refs() for the pages where those
 * names mean something else.
 *
 * Every reference a request carries is checked, not just the first one found. Pages do not
 * agree on which they believe: attachment.php never reads tid, polls.php and editpost.php
 * find the thread from the poll or the post, and moderation.php overwrites tid with the
 * post's. Stopping at a tid let a visible one vouch for a hidden aid, pid or poll.
 *
 * Hooks: global_intermediate (every board page, once the theme is up and error_no_permission()
 * can render), xmlhttp and archive_start (neither of which loads global.php's furniture).
 */
function events_block_hidden_thread()
{
    global $mybb, $db, $lang;

    // Read first: most page views carry none of these, and this runs on all of them.
    list($thread_id, $post_ids, $attachment_id, $poll_id) = events_request_thread_refs();
    $quoted_ids = events_multiquote_post_ids();

    // The archive names its thread in the URL *path* - archive/index.php?thread-12.html -
    // and archive/global.php parses that into its own $action and $id before archive_start
    // runs. Nothing ever reaches $mybb->input, so reading tid the way every other entry
    // point is read finds nothing and this hook waves the request through: registering it
    // on archive_start is not enough on its own. $id is a fid when the action is 'forum',
    // so the action has to be checked with it.
    if(defined('IN_ARCHIVE') && $thread_id <= 0)
    {
        global $action, $id;

        if(isset($action) && $action === 'thread')
        {
            $thread_id = (int)$id;
        }
    }

    if($thread_id <= 0 && empty($post_ids) && $attachment_id <= 0 && $poll_id <= 0 && empty($quoted_ids))
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    if(!empty($quoted_ids))
    {
        events_drop_hidden_quotes($quoted_ids, $hidden);
    }

    $thread_ids = $thread_id > 0 ? array($thread_id) : array();

    // A post or an attachment names a thread as surely as a tid does, and a thread handed
    // back one post at a time is not hidden.
    if($attachment_id > 0)
    {
        $attachment = $db->fetch_array($db->simple_select("attachments", "pid", "aid = " . $attachment_id));
        if(!empty($attachment['pid']))
        {
            $post_ids[] = (int)$attachment['pid'];
        }
    }

    if(!empty($post_ids))
    {
        $query = $db->simple_select("posts", "tid", "pid IN (" . implode(',', array_map('intval', $post_ids)) . ")");
        while($post = $db->fetch_array($query))
        {
            $thread_ids[] = (int)$post['tid'];
        }
    }

    // A poll's results, its voters and its edit form are all reached by the poll's id.
    if($poll_id > 0)
    {
        $poll = $db->fetch_array($db->simple_select("polls", "tid", "pid = " . $poll_id));
        if(!empty($poll['tid']))
        {
            $thread_ids[] = (int)$poll['tid'];
        }
    }

    if(!array_intersect($thread_ids, $hidden))
    {
        return;
    }

    // Each entry point says no its own way. The archive renders its own furniture, and
    // xmlhttp.php answers JSON having loaded no theme at all, so neither can be handed
    // the board's error page.
    if(defined('IN_ARCHIVE'))
    {
        archive_error_no_permission();
    }

    if(defined('THIS_SCRIPT') && THIS_SCRIPT === 'xmlhttp.php')
    {
        xmlhttp_error($lang->thread_doesnt_exist);
    }

    error_no_permission();
}

/**
 * Keep hidden threads out of a forum's thread list.
 *
 * Appended to the listing query's own visibility clause, so a hidden thread is gone
 * before the page's LIMIT is applied and the page stays as full as it would have been.
 *
 * MyBB counts the forum's threads further up the page than any hook it offers, so the
 * count behind the page links - and the running totals on the board index, which are
 * cached columns on the forum - still count a thread this member cannot see. That is a
 * number, not a subject, and correcting it would mean re-running the count after the
 * page links had already been built.
 *
 * Hooks: forumdisplay_get_threads
 */
function events_hide_threads_in_forum()
{
    global $tvisibleonly;

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    $tvisibleonly .= " AND t.tid NOT IN (" . implode(',', $hidden) . ")";
}

/**
 * Keep a hidden thread out of the "last post" a forum row advertises.
 *
 * The board index names each forum's newest thread by subject, so an announcement that
 * happens to be the newest one would be published there whatever forumdisplay does. The
 * newest thread this member may actually read takes its place rather than the row being
 * blanked, so a busy forum does not read as an empty one.
 *
 * Hooks: build_forumbits_forum
 *
 * @param array $forum
 * @return array
 */
function events_hide_thread_in_forumbit($forum)
{
    if(empty($forum['lastposttid']))
    {
        return $forum;
    }

    $hidden = events_request_hidden_threads();
    if(empty($hidden) || !in_array((int)$forum['lastposttid'], $hidden, true))
    {
        return $forum;
    }

    return events_forum_visible_lastpost($forum, $hidden);
}

/**
 * A forum row with its "last post" fields pointing at the newest thread in it that is not
 * hidden, or cleared if there is none.
 *
 * @param array $forum
 * @param array $hidden thread ids
 * @return array
 */
function events_forum_visible_lastpost(array $forum, array $hidden)
{
    global $db;

    $thread = $db->fetch_array($db->simple_select(
        "threads",
        "tid, subject, lastpost, lastposter, lastposteruid",
        "fid = " . (int)$forum['fid'] . " AND visible = 1 AND closed NOT LIKE 'moved|%'"
            . " AND tid NOT IN (" . implode(',', array_map('intval', $hidden)) . ")",
        array('order_by' => 'lastpost', 'order_dir' => 'desc', 'limit' => 1)
    ));

    if(empty($thread))
    {
        $forum['lastpost'] = 0;
        $forum['lastposttid'] = 0;
        $forum['lastpostsubject'] = '';
        $forum['lastposter'] = '';
        $forum['lastposteruid'] = 0;

        return $forum;
    }

    $forum['lastpost'] = (int)$thread['lastpost'];
    $forum['lastposttid'] = (int)$thread['tid'];
    $forum['lastpostsubject'] = $thread['subject'];
    $forum['lastposter'] = $thread['lastposter'];
    $forum['lastposteruid'] = (int)$thread['lastposteruid'];

    return $forum;
}

/**
 * Keep a hidden thread out of the User CP's Forum Subscriptions list.
 *
 * That page names each subscribed forum's newest thread the way the board index does, but
 * builds its rows itself rather than through build_forumbits(), and offers no hook between
 * its query and its output. So when one of those rows advertises a hidden thread, the list
 * is rendered again here, with core's own query, checks and templates, and each row's
 * "last post" put through events_forum_visible_lastpost() first - the same way
 * events_hide_threads_in_stats() re-renders its lists.
 *
 * Hooks: usercp_forumsubscriptions_end
 */
function events_hide_threads_in_forum_subscriptions()
{
    global $mybb, $db, $lang, $templates, $theme, $parser, $forums;

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    $uid = (int)$mybb->user['uid'];
    $query = $db->query("
        SELECT fs.*, f.*, t.subject AS lastpostsubject, fr.dateline AS lastread
        FROM " . TABLE_PREFIX . "forumsubscriptions fs
        LEFT JOIN " . TABLE_PREFIX . "forums f ON (f.fid = fs.fid)
        LEFT JOIN " . TABLE_PREFIX . "threads t ON (t.tid = f.lastposttid)
        LEFT JOIN " . TABLE_PREFIX . "forumsread fr ON (fr.fid = f.fid AND fr.uid = " . $uid . ")
        WHERE f.type = 'f' AND fs.uid = " . $uid . "
        ORDER BY f.name ASC
    ");

    $rows = array();
    $affected = false;
    while($forum = $db->fetch_array($query))
    {
        if(!empty($forum['lastposttid']) && in_array((int)$forum['lastposttid'], $hidden, true))
        {
            $forum = events_forum_visible_lastpost($forum, $hidden);
            $affected = true;
        }
        $rows[] = $forum;
    }

    if(!$affected)
    {
        return;
    }

    $fpermissions = forum_permissions();
    $html = '';
    foreach($rows as $forum)
    {
        $forum_url = get_forum_link($forum['fid']);
        $forumpermissions = $fpermissions[$forum['fid']];

        if($forumpermissions['canview'] == 0 || $forumpermissions['canviewthreads'] == 0)
        {
            continue;
        }

        $lightbulb = get_forum_lightbulb(array('open' => $forum['open'], 'lastread' => $forum['lastread']), array('lastpost' => $forum['lastpost']));
        $folder = $lightbulb['folder'];

        if(isset($forumpermissions['canonlyviewownthreads']) && $forumpermissions['canonlyviewownthreads'] != 0)
        {
            $posts = '-';
            $threads = '-';
        }
        else
        {
            $posts = my_number_format($forum['posts']);
            $threads = my_number_format($forum['threads']);
        }

        if($forum['lastpost'] == 0)
        {
            eval("\$lastpost = \"" . $templates->get("forumbit_depth2_forum_lastpost_never") . "\";");
        }
        elseif(isset($forumpermissions['canonlyviewownthreads']) && $forumpermissions['canonlyviewownthreads'] != 0 && $forum['lastposteruid'] != $mybb->user['uid'])
        {
            eval("\$lastpost = \"" . $templates->get("forumbit_depth2_forum_lastpost_hidden") . "\";");
        }
        else
        {
            $forum['lastpostsubject'] = $parser->parse_badwords($forum['lastpostsubject']);
            $lastpost_date = my_date('relative', $forum['lastpost']);
            $lastposttid = $forum['lastposttid'];
            $lastposter = (!$forum['lastposteruid'] && !$forum['lastposter'])
                ? htmlspecialchars_uni($lang->guest)
                : htmlspecialchars_uni($forum['lastposter']);
            $lastpost_profilelink = $forum['lastposteruid'] == 0
                ? $lastposter
                : build_profile_link($lastposter, $forum['lastposteruid']);
            $full_lastpost_subject = $lastpost_subject = htmlspecialchars_uni($forum['lastpostsubject']);
            if(my_strlen($lastpost_subject) > 25)
            {
                $lastpost_subject = my_substr($lastpost_subject, 0, 25) . "...";
            }
            $lastpost_link = get_thread_link($forum['lastposttid'], 0, "lastpost");
            // The avatarep plugin adds {$lastpost_data['lastposteruid']} to this template; core only sets it in build_forumbits().
            $lastpost_data = array('lastposteruid' => $forum['lastposteruid']);
            eval("\$lastpost = \"" . $templates->get("forumbit_depth2_forum_lastpost") . "\";");
        }

        if($mybb->settings['showdescriptions'] == 0)
        {
            $forum['description'] = "";
        }

        eval("\$html .= \"" . $templates->get("usercp_forumsubscriptions_forum") . "\";");
    }

    if($html === '')
    {
        eval("\$html = \"" . $templates->get("usercp_forumsubscriptions_none") . "\";");
    }

    $forums = $html;
}

/**
 * Tag each row of showthread's Similar Threads block with its thread id, so that
 * events_hide_similar_threads() can take the hidden ones back out.
 *
 * The block's query and its rendering sit between showthread_linear/showthread_threaded
 * and showthread_end with no hook of their own, and are rendered from one template per row.
 * Wrapping that template in marker comments is theme-proof where matching its markup is not.
 *
 * Hooks: showthread_linear, showthread_threaded
 */
function events_mark_similar_threads()
{
    global $mybb, $templates;

    if(empty($mybb->settings['showsimilarthreads']) || empty(events_request_hidden_threads()))
    {
        return;
    }

    // get() fills the cache as a side effect, and the cache holds the raw template.
    $templates->get('showthread_similarthreads_bit');
    $templates->cache['showthread_similarthreads_bit'] = '<!--events_similar:{$similar_thread[\'tid\']}-->'
        . $templates->cache['showthread_similarthreads_bit']
        . '<!--/events_similar-->';
}

/**
 * Drop hidden threads from the Similar Threads block, and the block itself if that leaves
 * it empty, as MyBB does when it finds nothing. The block has fewer rows than
 * similarlimit allows rather than being topped up: the query that would find the next one
 * is core's, and has already run.
 *
 * Hooks: showthread_end
 */
function events_hide_similar_threads()
{
    global $similarthreads;

    if(empty($similarthreads) || strpos($similarthreads, '<!--events_similar:') === false)
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    $kept = 0;
    $similarthreads = preg_replace_callback(
        '/<!--events_similar:(\d+)-->(.*?)<!--\/events_similar-->/s',
        function($match) use ($hidden, &$kept)
        {
            if(in_array((int)$match[1], $hidden, true))
            {
                return '';
            }
            $kept++;

            return $match[2];
        },
        $similarthreads
    );

    if($kept === 0)
    {
        $similarthreads = '';
    }
}

/**
 * Keep hidden threads out of a search.
 *
 * The search log is the list of hits the results page then renders, so the thread and its
 * posts are dropped on the way in. Filtering the results page instead would leave the
 * thread in the log for every "search within these results" that followed.
 *
 * Hooks: search_do_search_process
 */
function events_hide_threads_in_search()
{
    global $db, $lang, $searcharray;

    if(empty($searcharray))
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    $before = array(
        'threads' => (string)$searcharray['threads'],
        'posts' => (string)$searcharray['posts'],
    );

    if(!empty($searcharray['threads']))
    {
        $searcharray['threads'] = implode(',', array_diff(events_id_list($searcharray['threads']), $hidden));
    }

    if(!empty($searcharray['posts']))
    {
        $hidden_posts = array();
        $query = $db->simple_select("posts", "pid", "tid IN (" . implode(',', $hidden) . ")");
        while($row = $db->fetch_array($query))
        {
            $hidden_posts[] = (int)$row['pid'];
        }

        $searcharray['posts'] = implode(',', array_diff(events_id_list($searcharray['posts']), $hidden_posts));
    }

    // A search whose only hits were hidden has to be answered the way MyBB answers one that
    // found nothing. Its search functions refuse to file an empty list, and the results page
    // relies on that: it drops the thread list straight into "t.tid IN (...)", so an empty
    // one is an SQL error. A search with a querycache is exempt - its results page re-runs
    // the clause, never reads the list, and handles finding nothing itself.
    $list = $searcharray['resulttype'] == 'posts' ? 'posts' : 'threads';
    if(empty($searcharray['querycache']) && $searcharray[$list] === '' && $before[$list] !== '')
    {
        error($lang->error_nosearchresults);
    }
}

/**
 * Keep hidden threads out of a search that is re-run every time its results are shown.
 *
 * View New Posts, Today's Posts and "Find threads by user" file a WHERE clause in the
 * search log's querycache as well as a list of hits, and the results page runs that
 * clause again and ignores the list - so events_hide_threads_in_search() trims a list
 * nothing reads. The clause is narrowed here, as the page loads it, rather than when it
 * is filed: it is re-run on every page of the results, and an announcement posted after
 * the member clicked the link would match it.
 *
 * Hooks: search_results_start
 */
function events_hide_threads_in_saved_search()
{
    global $search;

    if(empty($search['querycache']) || $search['resulttype'] != 'threads')
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    // The saved clause is written against the threads table unqualified, and the results
    // page runs it as "threads t", so a bare tid reads the same either way.
    $search['querycache'] = "(" . $search['querycache'] . ") AND tid NOT IN (" . implode(',', array_map('intval', $hidden)) . ")";
}

/**
 * Keep hidden threads out of the board's RSS feeds.
 *
 * syndication.php has already built its item list by the time it offers a hook, so the
 * hidden threads are lifted back out of it - along with the posts fetched to fill in each
 * item's body, or the feed would carry the announcement with no title attached to it.
 *
 * Hooks: syndication_get_posts
 */
function events_hide_threads_in_feed()
{
    global $db, $items, $firstposts;

    if(empty($items))
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    $hidden = array_intersect($hidden, array_map('intval', array_keys($items)));
    if(empty($hidden))
    {
        return;
    }

    $hidden_posts = array();
    $query = $db->simple_select("threads", "firstpost", "tid IN (" . implode(',', $hidden) . ")");
    while($row = $db->fetch_array($query))
    {
        $hidden_posts[] = (int)$row['firstpost'];
    }

    foreach($hidden as $thread_id)
    {
        unset($items[$thread_id]);
    }

    if(!empty($firstposts) && !empty($hidden_posts))
    {
        $firstposts = array_values(array_diff(array_map('intval', $firstposts), $hidden_posts));
    }
}

/**
 * Start holding back the archive's forum listing, for events_hide_threads_in_archive_forum().
 *
 * Hooks: archive_forum_start
 */
function events_archive_forum_start()
{
    global $events_archive_buffering;

    $events_archive_buffering = !empty(events_request_hidden_threads());
    if($events_archive_buffering)
    {
        ob_start();
    }
}

/**
 * Take hidden threads out of the archive's forum listing.
 *
 * archive/index.php echoes each thread's line as it reads it, and the hook it offers per
 * thread takes no arguments and runs before the echo, so there is nothing to change and
 * no way to skip one. The listing is held back from archive_forum_start instead, and the
 * lines naming a hidden thread are cut out of it here - along with a sticky or thread list
 * left with nothing in it, so the page does not show a heading over an empty list.
 *
 * The page count above the listing still counts a hidden thread, as forumdisplay's does.
 *
 * Hooks: archive_forum_end
 */
function events_hide_threads_in_archive_forum()
{
    global $events_archive_buffering;

    if(empty($events_archive_buffering))
    {
        return;
    }
    $events_archive_buffering = false;

    $hidden = events_request_hidden_threads();
    $listing = ob_get_clean();

    $listing = preg_replace_callback('#<li><a href="[^"]*thread-(\d+)\.html">.*?</li>\n?#s', function($line) use ($hidden) {
        return in_array((int)$line[1], $hidden, true) ? '' : $line[0];
    }, $listing);

    echo preg_replace('#<div class="threadlist">\s*<h3>[^<]*</h3>\s*<ol>\s*</ol>\s*</div>\n?#', '', $listing);
}

/**
 * Keep a hidden thread's subject out of Who's Online and a profile's "Currently".
 *
 * The locations are built from one lookup of every thread they mention, kept in the
 * global $threads for the rest of the page, and a location whose thread is missing from it
 * reads the way MyBB words one the viewer cannot see - "Reading Thread" with no subject.
 * So hidden threads are taken out of that lookup the first time one turns up, and this
 * row's location is built again from what is left. Every row after it finds them gone.
 *
 * Hooks: build_friendly_wol_location_end
 *
 * @param array $args user_activity and location_name, by reference
 */
function events_hide_thread_in_wol_location(&$args)
{
    global $threads;

    static $rebuilding = false;

    if($rebuilding || empty($threads) || !is_array($threads))
    {
        return;
    }

    $hidden = array_intersect(events_request_hidden_threads(), array_map('intval', array_keys($threads)));
    if(empty($hidden))
    {
        return;
    }

    foreach($hidden as $thread_id)
    {
        unset($threads[$thread_id]);
    }

    $rebuilding = true;
    $args['location_name'] = build_friendly_wol_location($args['user_activity']);
    $rebuilding = false;
}

/**
 * Keep hidden threads out of stats.php's most replied to and most viewed lists.
 *
 * Both lists come from a cache shared by the whole board and are rendered into HTML well
 * before the first hook that could change them, so they are rendered again here, from the
 * same cache and with the same checks, less the hidden threads. That is also why this is
 * not done to the cache on the way in: a list trimmed to nothing reads as a missing cache,
 * and stats.php rebuilds it - hidden threads included.
 *
 * Hooks: stats_end
 */
function events_hide_threads_in_stats()
{
    global $mybb, $lang, $templates, $theme, $parser;
    global $most_replied, $most_viewed, $mostreplies, $mostviews, $unviewableforumsarray, $onlyusfids;

    $hidden = events_request_hidden_threads();
    if(empty($hidden))
    {
        return;
    }

    $lists = array(
        'mostreplies' => array('threads' => $most_replied, 'count' => 'replies', 'label' => $lang->replies),
        'mostviews' => array('threads' => $most_viewed, 'count' => 'views', 'label' => $lang->views),
    );

    foreach($lists as $name => $list)
    {
        if(empty($list['threads']))
        {
            continue;
        }

        $tids = array_map('intval', array_column($list['threads'], 'tid'));
        if(!array_intersect($tids, $hidden))
        {
            continue;
        }

        $html = '';
        foreach($list['threads'] as $thread)
        {
            if(
                in_array((int)$thread['tid'], $hidden, true) ||
                in_array($thread['fid'], (array)$unviewableforumsarray) ||
                (in_array($thread['fid'], (array)$onlyusfids) && (!$mybb->user['uid'] || $thread['uid'] != $mybb->user['uid']))
            )
            {
                continue;
            }

            $thread['subject'] = htmlspecialchars_uni($parser->parse_badwords($thread['subject']));
            $numberbit = my_number_format($thread[$list['count']]);
            $numbertype = $list['label'];
            $thread['threadlink'] = get_thread_link($thread['tid']);
            eval("\$html .= \"" . $templates->get("stats_thread") . "\";");
        }

        if($name === 'mostreplies')
        {
            $mostreplies = $html;
        }
        else
        {
            $mostviews = $html;
        }
    }
}

/**
 * Keep a hidden thread's subject out of a member's reputation page.
 *
 * A rating given for a post says "for <member>'s post in <subject>". For a post in a
 * hidden thread it says what MyBB says for a post the viewer cannot see: whose post it
 * was, with no link and no thread.
 *
 * Hooks: reputation_vote
 */
function events_hide_thread_in_reputation()
{
    global $lang, $reputation_vote, $post_reputation, $postrep_given, $user;

    if(empty($reputation_vote['pid']) || !isset($post_reputation[$reputation_vote['pid']]))
    {
        return;
    }

    $hidden = events_request_hidden_threads();
    if(empty($hidden) || !in_array((int)$post_reputation[$reputation_vote['pid']]['tid'], $hidden, true))
    {
        return;
    }

    $postrep_given = $lang->sprintf($lang->postrep_given_nolink, $user['username']);
}

/**
 * Refuse to copy an event's announcement thread.
 *
 * A copy is a new thread with a tid nothing points at, so the exclusion hooks would not
 * know it for the event's, and anybody excluded from the event would read the copy in
 * full. It would not follow the event either: the announcement is rewritten from the
 * event on every save, and the copy would go on advertising whatever the event said the
 * day it was made. MyBB offers no hook after the copy that says which thread it made, so
 * it is refused before rather than tidied up after. A move - with or without the redirect
 * - is still allowed: the thread keeps its tid, and events_hidden_thread_ids() knows the
 * redirect it leaves behind.
 *
 * Hooks: class_moderation_copy_thread
 *
 * @param array $args tid and new_fid
 */
function events_refuse_announcement_copy($args)
{
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    if(empty($args['tid']) || !in_array((int)$args['tid'], events_announcement_thread_ids(), true))
    {
        return;
    }

    error("This thread is an event's announcement, which is written from the event and cannot be copied."
        . " Move it instead, or link to it.");
}

/**
 * A comma separated list of ids as ints.
 *
 * MyBB keeps a search's hits as "12,48,93" and hands the same string straight back to the
 * query that renders them, so the list has to go out the way it came in.
 *
 * @param string $list
 * @return array of int
 */
function events_id_list($list)
{
    $ids = array();

    foreach(explode(',', (string)$list) as $id)
    {
        $id = (int)trim($id);
        if($id > 0)
        {
            $ids[] = $id;
        }
    }

    return $ids;
}

/**
 * Swap the board's Calendar navigation item for an "Events" one.
 *
 * MyBB's header template has no plugin-facing placeholder, so this works on the rendered
 * page. The board's own calendar is unused - events live in this plugin - so its menu item
 * is taken over rather than sat beside, and the replacement reuses the markup the active
 * theme put there so it stays styled like its neighbours. That matters because themes
 * rewrite the header wholesale - a Bootstrap-based theme, for instance, replaces MyBB's
 * <ul class="menu top_links"> with a navbar.
 *
 * The Calendar item goes whoever is looking; the Events item only appears for users who
 * could actually open events.php.
 *
 * @param string $page
 * @return string
 */
function events_nav_menu(&$page)
{
    global $mybb;

    // Only events_hooks.php is loaded on every request (see inc/plugins/events.php), so the
    // permission helper has to be pulled in here rather than assumed.
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    if(strpos($page, 'id="nav_events"') !== false)
    {
        return $page;
    }

    $show_events = events_can_view_events_page();
    $url = $mybb->settings['bburl'] . '/events.php';

    // Themes that leave MyBB's template HTML comments on wrap the item in them, so those
    // are swallowed too - otherwise removing the item would leave an empty pair behind.
    $calendar_item = '#(?:<!--\s*start:\s*header_menu_calendar\s*-->\s*)?'
        . '(<li\b[^>]*>)\s*(<a\b[^>]*\bhref="[^"]*calendar\.php[^"]*"[^>]*>)(.*?)</a>\s*</li>'
        . '(?:\s*<!--\s*end:\s*header_menu_calendar\s*-->)?#is';

    if(preg_match($calendar_item, $page, $match, PREG_OFFSET_CAPTURE))
    {
        list($item, $offset) = $match[0];
        $replacement = '';

        if($show_events)
        {
            // Carry the theme's own anchor classes across, minus "calendar" - that one is
            // how MyBB's default theme names the item's sprite icon, not a shared style.
            $classes = array('events');
            if(preg_match('#\bclass="([^"]*)"#i', $match[2][0], $class_match))
            {
                $classes = array_merge($classes, array_diff(preg_split('#\s+#', trim($class_match[1]), -1, PREG_SPLIT_NO_EMPTY), array('calendar')));
            }

            // A theme's menu items carry their icon inside the anchor - the garrison's uses
            // a Font Awesome <i> element with the row's colour on it - so replacing the
            // whole anchor threw the icon away and left Events as the one item in the row
            // without one. The leading icon element rides across with the classes, and
            // whatever the theme used for Calendar is what Events gets: matching the row it
            // sits in matters more than the glyph, and naming one here would only hold for
            // a theme that happened to use the same icon set. A Calendar item that had no
            // icon still yields none.
            $icon = '';
            if(preg_match('#^\s*(<(i|span|svg)\b[^>]*>.*?</\2>\s*(?:&nbsp;|&\#160;|\s)*)#is', $match[3][0], $icon_match))
            {
                $icon = $icon_match[1];
            }

            $replacement = $match[1][0] . '<a href="' . $url . '" id="nav_events" class="' . implode(' ', $classes) . '">' . $icon . 'Events</a></li>';
        }

        $page = substr_replace($page, $replacement, $offset, strlen($item));

        return $page;
    }

    // Boards with the calendar switched off still have MyBB's default menu container.
    $marker = '<ul class="menu top_links">';
    if($show_events && ($offset = strpos($page, $marker)) !== false)
    {
        $item = '<li><a href="' . $url . '" id="nav_events" class="events">Events</a></li>';
        $page = substr_replace($page, $item, $offset + strlen($marker), 0);
    }

    return $page;
}

/**
 * Turn a forum's Post Thread button into a Create Event split button, for a coordinator in
 * a forum events are announced in. Post Thread moves onto the button's dropdown.
 *
 * Built from the theme's own button, like events_nav_menu() and for the same reason: the
 * garrison's theme draws it as a Bootstrap .btn with a Font Awesome icon, MyBB's Default as
 * an a.button with a sprite, and either is only styled as an anchor carrying its classes.
 * So both halves are copies of the theme's anchor. The dropdown arrow is a real link to
 * Post Thread, which is where it goes with the script off; the script turns it into a
 * toggle for the menu. MyBB's Default prints {$newthread} above and below the thread list,
 * so the markup carries no ids and the script binds once, by class.
 *
 * Only where MyBB rendered a Post Thread button at all: a closed forum, or a coordinator
 * without permission to post in it, keeps the page as MyBB built it.
 *
 * @return void
 */
function events_forum_create_event_button()
{
    global $newthread, $foruminfo, $lang;

    if(empty($newthread) || empty($foruminfo['fid']))
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_thread.php";

    $regions = events_forum_regions($foruminfo['fid']);
    if(!$regions || !events_is_gec())
    {
        return;
    }

    if(!preg_match('#(<a\b[^>]*\bhref="([^"]*newthread\.php[^"]*)"[^>]*>)(.*?)</a>#is', $newthread, $match, PREG_OFFSET_CAPTURE))
    {
        return;
    }

    list($anchor, $offset) = $match[0];
    $tag = $match[1][0];
    $post_thread_url = $match[2][0];
    $label = $match[3][0];

    // A forum several regions share opens the form on the board's own default.
    $create_url = 'manage_event.php';
    if(count($regions) === 1 && $regions[0] !== '')
    {
        $create_url .= '?region=' . urlencode($regions[0]);
    }

    // The theme's icon stays and only the words change. A theme that spells the label some
    // other way gets the words alone rather than "Create Event" beside "Post Thread".
    $create_label = str_replace($lang->post_thread, 'Create Event', $label, $replaced);
    if(!$replaced)
    {
        $create_label = 'Create Event';
    }

    $main = events_rewrite_anchor_tag($tag, array('href' => $create_url), 'events_forum_split_main');
    $toggle = events_rewrite_anchor_tag($tag, array('title' => $lang->post_thread, 'aria-label' => $lang->post_thread), 'events_forum_split_toggle');

    $button = '<span class="events_forum_split">'
        . $main . $create_label . '</a>'
        . $toggle . '<span class="events_forum_split_caret" aria-hidden="true"></span></a>'
        . '<span class="events_forum_split_menu" hidden>'
        . '<a href="' . $post_thread_url . '" class="events_forum_split_item">' . $lang->post_thread . '</a>'
        . '</span>'
        . '</span>'
        . events_forum_split_script();

    $newthread = substr_replace($newthread, $button, $offset, strlen($anchor));
}

/**
 * Set attributes on an anchor's opening tag and add a class, keeping everything else the
 * theme put on it. The values are escaped here; the tag is the theme's own markup.
 *
 * @param string $tag The opening <a ...> tag
 * @param array $attributes name => unescaped value
 * @param string $class
 * @return string
 */
function events_rewrite_anchor_tag($tag, array $attributes, $class)
{
    // A duplicated id would be invalid twice over: the button is printed twice on some themes.
    $tag = preg_replace('#\s+id="[^"]*"#i', '', $tag);

    if(preg_match('#\sclass="([^"]*)"#i', $tag, $class_match))
    {
        $attributes['class'] = trim($class_match[1] . ' ' . $class);
    }
    else
    {
        $attributes['class'] = $class;
    }

    foreach($attributes as $name => $value)
    {
        $attribute = ' ' . $name . '="' . htmlspecialchars_uni($value) . '"';
        $pattern = '#\s' . preg_quote($name, '#') . '="[^"]*"#i';

        if(preg_match($pattern, $tag))
        {
            $tag = preg_replace_callback($pattern, function() use ($attribute) { return $attribute; }, $tag, 1);
        }
        else
        {
            $tag = preg_replace_callback('#^<a\b#i', function() use ($attribute) { return '<a' . $attribute; }, $tag, 1);
        }
    }

    return $tag;
}

/**
 * The script that turns each split button's arrow from a link into a menu toggle. Printed
 * with every copy of the button and run once.
 *
 * @return string
 */
function events_forum_split_script()
{
    return <<<'HTML'
<script type="text/javascript">
(function () {
	if (window.eventsForumSplit) {
		return;
	}
	window.eventsForumSplit = true;

	function setOpen(group, open) {
		group.classList.toggle('events_forum_split_open', open);
		group.querySelector('.events_forum_split_menu').hidden = !open;
		group.querySelector('.events_forum_split_toggle').setAttribute('aria-expanded', open ? 'true' : 'false');
	}

	function closeAll(except) {
		var groups = document.querySelectorAll('.events_forum_split_open');
		for (var i = 0; i < groups.length; i++) {
			if (groups[i] !== except) {
				setOpen(groups[i], false);
			}
		}
	}

	function init() {
		var toggles = document.querySelectorAll('.events_forum_split_toggle');
		for (var i = 0; i < toggles.length; i++) {
			toggles[i].setAttribute('role', 'button');
			toggles[i].setAttribute('aria-expanded', 'false');
		}
	}

	document.addEventListener('click', function (event) {
		var toggle = event.target.closest('.events_forum_split_toggle');
		if (toggle) {
			event.preventDefault();
			var group = toggle.parentNode;
			closeAll(group);
			setOpen(group, !group.classList.contains('events_forum_split_open'));
			return;
		}
		if (!event.target.closest('.events_forum_split_menu')) {
			closeAll(null);
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key !== 'Escape') {
			return;
		}
		var group = document.querySelector('.events_forum_split_open');
		if (group) {
			setOpen(group, false);
			group.querySelector('.events_forum_split_toggle').focus();
		}
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
</script>
HTML;
}

/**
 * Add "Calendar Subscription" and "My Troops" to the User CP's navigation.
 *
 * Like events_nav_menu(), and for the same reason: MyBB gives the nav no plugin
 * placeholder, and themes rewrite it wholesale - MyBB's own is table rows, the garrison's
 * is a column of Bootstrap buttons. So the new item is a copy of the theme's own Forum
 * Subscriptions item, whatever shape that is, with its link, label and id changed, and
 * they go straight after it. A theme that uses Font Awesome gets its glyph swapped for
 * each item's own; any other icon (MyBB's sprite) rides across unchanged, which keeps the
 * items in line with their neighbours rather than leaving a gap where theirs are.
 *
 * Hooks: usercp_menu_built
 *
 * @return void
 */
function events_usercp_nav()
{
    global $usercpnav;

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    if(!events_can_view_events_page())
    {
        return;
    }

    // action => nav id, the Font Awesome glyph that replaces the copied one, label.
    $items = array();
    foreach(array(
        'events_calendar' => array('usercp_nav_events_calendar', 'fa-calendar-days', 'Calendar Subscription'),
        'events_troops'   => array('usercp_nav_events_troops', 'fa-chart-simple', 'My Troops'),
    ) as $action => $item)
    {
        if(strpos($usercpnav, 'id="' . $item[0] . '"') === false)
        {
            $items[$action] = $item;
        }
    }

    if(empty($items))
    {
        return;
    }

    // The anchor, and the row or list item around it when it has one to itself - tried
    // whole first, so a wrapper is only ever taken with both of its ends.
    $anchor = '<a\b[^>]*\bhref="usercp\.php\?action=forumsubscriptions"[^>]*>.*?</a>';
    $shapes = array(
        '#<tr\b[^>]*>\s*<td\b[^>]*>\s*' . $anchor . '\s*</td>\s*</tr>#is',
        '#<li\b[^>]*>\s*' . $anchor . '\s*</li>#is',
        '#' . $anchor . '#is',
    );

    $match = null;
    foreach($shapes as $shape)
    {
        if(preg_match($shape, $usercpnav, $match, PREG_OFFSET_CAPTURE))
        {
            break;
        }
        $match = null;
    }

    if(!$match)
    {
        return;
    }

    list($original, $offset) = $match[0];

    $copies = '';
    foreach($items as $action => $item)
    {
        list($id, $glyph, $label) = $item;

        $copies .= preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#is', function($anchor) use ($action, $id, $glyph, $label) {
            $attributes = preg_replace('#\bhref="[^"]*"#i', 'href="usercp.php?action=' . $action . '"', $anchor[1]);
            $attributes = preg_replace('#\bid="[^"]*"#i', '', $attributes);
            $attributes .= ' id="' . $id . '"';

            // A leading icon element is kept; the label after it is ours.
            $icon = '';
            if(preg_match('#^\s*(<(i|span|svg)\b[^>]*>.*?</\2>\s*(?:&nbsp;|&\#160;|\s)*)#is', $anchor[2], $icon_match))
            {
                $icon = preg_replace_callback('#\bclass="([^"]*)"#i', function($class) use ($glyph) {
                    $glyphs = '#\bfa-(?!solid\b|regular\b|light\b|thin\b|duotone\b|brands\b|fw\b|lg\b|xs\b|sm\b|[0-9]+x\b)[a-z0-9-]+#i';
                    return preg_match($glyphs, $class[1])
                        ? 'class="' . preg_replace($glyphs, $glyph, $class[1], 1) . '"'
                        : $class[0];
                }, $icon_match[1], 1);
            }

            return '<a' . $attributes . '>' . $icon . $label . '</a>';
        }, $original, 1);
    }

    $usercpnav = substr_replace($usercpnav, $original . $copies, $offset, strlen($original));
}

/**
 * The calendar subscription page, served as usercp.php?action=events_calendar.
 *
 * The body is events_calendar_feed_body(), the same as calendar_feed.php's. What differs
 * is the frame: the theme's own User CP layout, nav column included, taken from its
 * `usercp` template by events_usercp_layout().
 *
 * Hooks: usercp_start
 *
 * @return void
 */
function events_usercp_calendar_feed()
{
    global $mybb, $lang, $templates, $theme, $headerinclude, $header, $footer, $usercpnav;

    if($mybb->get_input('action') !== 'events_calendar')
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_feed.php";

    if(!events_can_view_events_page())
    {
        error_no_permission();
    }

    // usercp.php adds its own crumb after this hook has run, so it is added here.
    add_breadcrumb($lang->nav_usercp, "usercp.php");
    add_breadcrumb("Calendar Subscription", "usercp.php?action=events_calendar");

    $feed_body = events_calendar_feed_body("usercp.php", array('action' => 'events_calendar'));
    $events_print_header = events_print_header('Calendar Subscription', array());
    list($events_usercp_open, $events_usercp_close) = events_usercp_layout();

    eval("\$page = \"" . $templates->get("events_usercp_calendar_feed") . "\";");
    output_page($page);
    exit;
}

/**
 * The member's own troop history, served as usercp.php?action=events_troops.
 *
 * Only ever the member who is asking: the page takes no member to show, so there is no
 * way to point it at anybody else's figures. The garrison-wide picture is the Admin CP's
 * Reports tab.
 *
 * Hooks: usercp_start
 *
 * @return void
 */
function events_usercp_troops()
{
    global $mybb, $lang, $templates, $theme, $headerinclude, $header, $footer, $usercpnav;

    if($mybb->get_input('action') !== 'events_troops')
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_render.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_attendance.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_charts.php";

    if(!$mybb->user['uid'] || !events_can_view_events_page())
    {
        error_no_permission();
    }

    // usercp.php adds its own crumb after this hook has run, so it is added here.
    add_breadcrumb($lang->nav_usercp, "usercp.php");
    add_breadcrumb("My Troops", "usercp.php?action=events_troops");

    $troops_body = events_usercp_troops_body((int)$mybb->user['uid']);
    $events_chart_assets = events_chart_assets('jscripts/events/');
    $events_print_header = events_print_header('My Troops', array());
    list($events_usercp_open, $events_usercp_close) = events_usercp_layout();

    eval("\$page = \"" . $templates->get("events_usercp_troops") . "\";");
    output_page($page);
    exit;
}

/**
 * Find the event a thread announces, when this member may see it.
 *
 * $event_info stays exposed for templates, as it always has been. The event card is only
 * rendered for a member who could open the event itself: a guest, or anybody else
 * events_can_view_event() turns away, reads the thread's own first post - the generated
 * announcement - which says the same things in BBCode. That post is also what Tapatalk
 * and the other clients that read posts rather than pages keep showing, which is why it
 * is still written and kept up to date.
 *
 * Hooks: showthread_start
 */
function events_thread_display()
{
    global $tid, $db, $event_info;

    $event_info = $db->fetch_array($db->simple_select("event_plugin_events", "*", "thread_id = " . (int)$tid));

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    events_thread_event(!empty($event_info) && events_can_view_event($event_info) ? $event_info : null);
}

/**
 * The event whose card replaces this thread's first post, if any.
 *
 * @param array|null $event Set by events_thread_display(); omitted to read it back
 * @return array|null
 */
function events_thread_event($event = false)
{
    static $current = null;

    if($event !== false)
    {
        $current = $event;
    }

    return $current;
}

/**
 * Render an event thread's first post as the event card.
 *
 * MyBB builds each post from the postbit template (or postbit_classic) after this hook
 * has run, and gives a plugin no way to replace what comes out. So for the one post that
 * is the announcement, the two postbit templates are swapped for events_postbit - which
 * is the card and the post's #pid anchor, and none of the post furniture around it - and
 * swapped back before the next post is built. Everything else about the thread is MyBB's
 * own: the replies, the paging (the card counts as the first post, the way the
 * announcement it stands in for does), quick reply and the thread tools.
 *
 * Only in showthread.php, and only for the post that is the thread's first. A first post
 * that is unapproved or soft-deleted keeps MyBB's own treatment, so a moderator still
 * sees it for what it is.
 *
 * Hooks: postbit
 *
 * @param array $post
 * @return array
 */
function events_thread_postbit(&$post)
{
    global $thread, $templates;

    events_restore_postbit_templates();

    $event = events_thread_event();
    if(empty($event) || !defined('THIS_SCRIPT') || THIS_SCRIPT !== 'showthread.php' || empty($thread['firstpost']))
    {
        return $post;
    }

    if((int)$post['pid'] !== (int)$thread['firstpost'] || (isset($post['visible']) && (int)$post['visible'] !== 1))
    {
        return $post;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_event_card.php";

    $post['events_card'] = events_render_event_card($event, (int)$thread['tid']);

    // get() fills the cache as a side effect; the cache holds the raw template, which is
    // what get() reads back for postbit below.
    $templates->get('events_postbit');
    events_swap_postbit_templates($templates->cache['events_postbit']);

    return $post;
}

/**
 * Stand a template in for postbit and postbit_classic, remembering what was there.
 *
 * @param string $template Raw template body
 */
function events_swap_postbit_templates($template)
{
    global $templates, $events_postbit_saved;

    $events_postbit_saved = array();
    foreach(array('postbit', 'postbit_classic') as $title)
    {
        $events_postbit_saved[$title] = isset($templates->cache[$title]) ? $templates->cache[$title] : null;
        $templates->cache[$title] = $template;
    }
}

/**
 * Put postbit and postbit_classic back after events_swap_postbit_templates().
 *
 * A template that had not been cached before the swap is dropped rather than set, so the
 * next get() fetches the real one.
 *
 * Hooks: showthread_linear, showthread_threaded (and called from events_thread_postbit())
 */
function events_restore_postbit_templates()
{
    global $templates, $events_postbit_saved;

    if(empty($events_postbit_saved))
    {
        return;
    }

    foreach($events_postbit_saved as $title => $template)
    {
        if($template === null)
        {
            unset($templates->cache[$title]);
        }
        else
        {
            $templates->cache[$title] = $template;
        }
    }

    $events_postbit_saved = null;
}

/**
 * Link an event thread to its start rather than to the first unread post.
 *
 * The event is the thread's first post, so that is what a member opening the thread
 * from a listing is after - somebody checking who is going or signing up should not land
 * three pages in on the latest reply. The garrison theme links threads through Smart
 * Thread Link's {$thread['smartlink']}, which is the value this overrides.
 *
 * Hooks: forumdisplay_thread_end, search_results_thread,
 *        usercp_thread_subscriptions_thread, usercp_latest_threads_thread
 */
function events_thread_link_to_start()
{
    global $thread;

    if(empty($thread['tid']))
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    if(in_array((int)$thread['tid'], events_announcement_thread_ids(), true))
    {
        $thread['smartlink'] = get_thread_link((int)$thread['tid']);
    }
}

/**
 * Drop a deleted member's signups, exclusions and preferences.
 *
 * Hook: datahandler_user_delete_end, by which point $handler->delete_uids is the
 * comma-separated list of the members actually deleted.
 *
 * @param UserDataHandler $handler
 */
function events_user_deleted($handler)
{
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    events_delete_member_data(explode(',', (string)$handler->delete_uids));
}

/**
 * Recount an event's troop attendance when its report is edited.
 *
 * Every post edit comes through here - including the plugin's own rewrites of an
 * announcement's first post - so it is one indexed lookup that finds nothing unless the
 * post is the first post of a posted troop report. A reply in the report thread is not
 * the report.
 *
 * Hook: datahandler_post_update_end, after the new message is written.
 *
 * @param PostDataHandler $handler
 */
function events_troop_report_edited($handler)
{
    global $db;

    $pid = isset($handler->data['pid']) ? (int)$handler->data['pid'] : 0;
    if(!$pid)
    {
        return;
    }

    $report = $db->fetch_array($db->query("
        SELECT r.event_id
        FROM " . TABLE_PREFIX . "posts p
        INNER JOIN " . TABLE_PREFIX . "threads t ON t.tid = p.tid AND t.firstpost = p.pid
        INNER JOIN " . TABLE_PREFIX . "event_plugin_troop_reports r ON r.thread_id = t.tid
        WHERE p.pid = " . $pid . " AND r.posted_at IS NOT NULL
        LIMIT 1
    "));
    if(!$report)
    {
        return;
    }

    require_once MYBB_ROOT . "inc/plugins/events/inc/events_attendance.php";

    events_record_troop_attendance((int)$report['event_id']);
}

/**
 * PM every attendee of a finished event that still has no posted troop report.
 *
 * Reminders are re-sent at most once a week per event. All time comparisons are done
 * in PHP rather than with SQL NOW() so the behaviour follows the application clock -
 * and the wall clocks they are compared against are the event timezone's, which is the
 * zone the dates in those columns were written in.
 *
 * @param array $failures Set to a line for every event that could not be reminded about,
 *                        for the task log
 * @return int number of events reminded about
 */
function events_send_reminders(&$failures = array())
{
    global $db, $mybb;

    require_once MYBB_ROOT . "inc/datahandlers/pm.php";
    require_once MYBB_ROOT . "inc/plugins/events/inc/events_functions.php";

    $now = events_date('Y-m-d H:i:s');

    // "A week" is counted in calendar days, not seconds. The task is daily, but MyBB runs
    // it on the first page view after it falls due, so the hour moves from run to run -
    // and against an exact seven-day cutoff, a run on day 7 that came a few minutes
    // earlier in the day than day 0's was short of the week and left it to day 8, every
    // week. So a reminder sent on any day up to and including seven days ago is due,
    // whatever time today's run happens at. Stepped as a date in the event zone so a
    // daylight saving change in between does not shift the midnight.
    $resend_day = new DateTime(events_date('Y-m-d'), events_timezone());
    $resend_day->modify('-6 days');
    $resend_before = $resend_day->format('Y-m-d 00:00:00');

    // An event's end is a wall clock in its own zone, and another board's event shown here
    // keeps that board's (events_connect_mirror.php). So the query takes every event that
    // could have ended in any zone - wall clocks run at most 26 hours apart - and
    // events_has_ended() decides each in its own: compared with this board's clock, one in
    // a zone behind it was reminded about before anybody could write the report.
    $any_zone = events_date('Y-m-d H:i:s', TIME_NOW + 26 * 3600);

    $query = $db->query("
        SELECT e.*, tr.id AS report_id, tr.last_reminder_sent
        FROM " . TABLE_PREFIX . "event_plugin_events e
        LEFT JOIN " . TABLE_PREFIX . "event_plugin_troop_reports tr ON e.id = tr.event_id
        WHERE e.status = 'live'
          AND e.end_date < '" . $db->escape_string($any_zone) . "'
          AND (tr.id IS NULL OR tr.posted_at IS NULL)
          AND (tr.last_reminder_sent IS NULL OR tr.last_reminder_sent < '" . $db->escape_string($resend_before) . "')
    ");

    // A social event has no report to be reminded about. Filtered here rather than in
    // the query, which has to keep working on files deployed ahead of the activation
    // that adds the column.
    $events = array();
    while($row = $db->fetch_array($query))
    {
        if(!events_has_ended($row))
        {
            continue;
        }

        // Nor does another board's event with full signups: its report is written on the
        // board that runs it, and credits members here from there.
        if(!empty($row['connect_mirror_id']))
        {
            require_once MYBB_ROOT . "inc/plugins/events/inc/events_connect.php";
            if(events_connect_is_full_mirror($row))
            {
                continue;
            }
        }

        if(!events_is_social($row))
        {
            $events[] = $row;
        }
    }

    $failures = array();
    $reminded = 0;
    foreach($events as $event)
    {
        // Excluding somebody does not cancel a signup they already held, so an attendee
        // can end up excluded from an event they turned out to. The event is hidden from
        // them now, and a PM naming it - with a link to a form that refuses them - would
        // be the one place it was still announced.
        $excluded = array();
        $exclusion_query = $db->simple_select("event_plugin_event_exclusions", "user_id",
            "event_id = " . (int)$event['id']);
        while($row = $db->fetch_array($exclusion_query))
        {
            $excluded[] = (int)$row['user_id'];
        }

        $user_ids = array();
        // Everybody who attended and may write the report, which is what the page the PM
        // links to asks (events_is_troop_report_author()). A coordinator may write it
        // without having gone, but is only reminded about a troop they went to. DISTINCT
        // because somebody who both trooped and wrangled holds two signups and is sent one
        // PM.
        //
        // Joined to users because this is one PM to every recipient, and MyBB refuses the
        // whole PM if any one of them does not exist. Deleting a member drops their
        // signups (events_user_deleted()), but a single stray row would otherwise stop
        // this event's reminder for everybody, silently and permanently.
        $rsvp_query = $db->query("
            SELECT DISTINCT r.user_id
            FROM " . TABLE_PREFIX . "event_plugin_rsvps r
            INNER JOIN " . TABLE_PREFIX . "users u ON r.source_host = '' AND u.uid = r.user_id
            WHERE r.event_id = " . (int)$event['id'] . "
              AND r.status = 'attending'
        ");
        while($rsvp = $db->fetch_array($rsvp_query))
        {
            if(in_array((int)$rsvp['user_id'], $excluded, true)
                || !events_is_troop_report_author($event, (int)$rsvp['user_id']))
            {
                continue;
            }

            $user_ids[] = (int)$rsvp['user_id'];
        }

        if(empty($user_ids))
        {
            continue;
        }

        // Taken before the PM goes, and the report re-read once it is held: one posted
        // since the query above has already done what this PM asks for, and the row it
        // wrote is the one this would otherwise insert again, into a unique key. A report
        // that is being posted right now holds the lock, so this event waits for the next
        // run rather than being nagged about in the same second it is closed out.
        $lock = events_troop_report_lock($event['id']);
        if(!events_acquire_lock($lock))
        {
            $failures[] = "Event #" . (int)$event['id'] . ": skipped, its troop report was being posted.";
            continue;
        }

        $report = events_get_troop_report($event['id']);
        if($report && (!empty($report['posted_at'])
            || (!empty($report['last_reminder_sent']) && $report['last_reminder_sent'] >= $resend_before)))
        {
            events_release_lock($lock);
            continue;
        }

        // MyBB refuses a PM whose subject runs past 85 characters, and a long event title
        // is enough to get there.
        $subject = "Troop Report Needed: " . $event['title'];
        if(my_strlen($subject) > 85)
        {
            $subject = my_substr($subject, 0, 82) . "...";
        }

        $pmhandler = new PMDataHandler();
        $pmhandler->admin_override = true;
        $pmhandler->set_data(array(
            'subject' => $subject,
            'message' => "The event '" . $event['title'] . "' has finished, but no troop report has been posted yet.\n\n" .
                         "Please create one here: " . $mybb->settings['bburl'] . "/troop_report.php?id=" . $event['id'],
            'fromid'  => 0,
            'toid'    => $user_ids,
            'ipaddress' => my_inet_pton('127.0.0.1'),
            // The board has no Sent Items to save a copy into.
            'options' => array('savecopy' => 0),
        ));

        // Nothing records a refused PM but this: last_reminder_sent is left alone, so the
        // event is tried again tomorrow, and the task log says why it keeps failing.
        if(!$pmhandler->validate_pm())
        {
            events_release_lock($lock);
            $failures[] = "Event #" . (int)$event['id'] . ": reminder PM refused - "
                . implode(' ', $pmhandler->get_friendly_errors());
            continue;
        }

        $pmhandler->insert_pm();
        $reminded++;

        if($report)
        {
            $db->update_query("event_plugin_troop_reports",
                array('last_reminder_sent' => $db->escape_string($now)),
                "id = " . (int)$report['id']);
        }
        else
        {
            $db->insert_query("event_plugin_troop_reports", array(
                'event_id'           => (int)$event['id'],
                'created_by'         => 0,
                'created_at'         => $db->escape_string($now),
                'last_reminder_sent' => $db->escape_string($now),
            ));
        }

        events_release_lock($lock);
    }

    return $reminded;
}

/**
 * Keep the profile-field dropdowns on the plugin's settings page in step with the
 * board's custom profile fields.
 *
 * Hooks: admin_config_profile_fields_{add,edit,delete}_commit
 */
function events_rebuild_profile_field_dropdowns()
{
    global $db;

    require_once MYBB_ROOT . "inc/plugins/events.php";

    $optionscode = events_build_profile_field_optionscode();

    foreach(events_profile_field_settings() as $setting_name)
    {
        $db->update_query("settings",
            array("optionscode" => $db->escape_string($optionscode)),
            "name = '" . $db->escape_string($setting_name) . "'");
    }

    rebuild_settings();
}

/**
 * Word the plugin's rows on the Administrator Log page.
 *
 * MyBB looks each row up as the language string admin_log_{module}_{sub}_{action}, and the
 * plugin ships no language files, so its rows would otherwise print as a bare
 * "events - edit (12, Title, ...)". The strings are set here, just before MyBB formats the
 * row: it escapes each data value after this hook runs and then fills the {n}
 * placeholders, so the string itself may carry markup and the values may not.
 *
 * @param array $args 'logitem' and 'lang_string', both by reference
 *
 * Hook: admin_tools_get_admin_log_action
 */
function events_admin_log_action(&$args)
{
    global $lang;

    if($args['logitem']['module'] !== 'events')
    {
        return;
    }

    $edit_link = '<a href="index.php?module=events&amp;action=edit&amp;id={1}">event #{1} ({2})</a>';
    $connection_link = '<a href="index.php?module=events&amp;action=connect&amp;connect_action=view&amp;id={1}">{2}</a>';
    $strings = array(
        'add'            => 'Created ' . $edit_link,
        'add_frontend'   => 'Created ' . $edit_link . ' from the front end',
        'edit'           => 'Edited ' . $edit_link . ' - changed {3}',
        'edit_frontend'  => 'Edited ' . $edit_link . ' from the front end - changed {3}',
        'status'         => 'Set ' . $edit_link . ' to {3}',
        // No link: there is nothing left to open.
        'delete'         => 'Deleted event #{1} ({2})',
        'remove_signup'  => 'Removed {3} from ' . $edit_link . ' - {4}',
        // Garrison Connect: {1} is the connection's id and {2} the other garrison.
        'connect_settings' => 'Changed the Garrison Connect settings',
        'connect_request'  => 'Asked ' . $connection_link . ' to connect',
        'connect_approve'  => 'Approved the Garrison Connect request from ' . $connection_link,
        'connect_reject'   => 'Rejected the Garrison Connect request from ' . $connection_link . ' ({3})',
        'connect_cancel'   => 'Withdrew the Garrison Connect request to ' . $connection_link,
        'connect_sever'    => 'Disconnected from ' . $connection_link,
        'connect_unblock'  => 'Unblocked {2} from Garrison Connect',
        'connect_sending'  => 'Changed what ' . $connection_link . ' is sent',
        'connect_receiving' => 'Changed where events from ' . $connection_link . ' go',
        'mirror_remove'    => 'Removed "{3}" from ' . $connection_link . ' from this board',
    );

    $action = $args['logitem']['action'];
    if(!isset($strings[$action]))
    {
        return;
    }

    $key = 'events_admin_log_' . $action;
    $lang->$key = $strings[$action];
    $args['lang_string'] = $key;
}
