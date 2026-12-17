# Working on this repo

## Layout

- `plugin/` is the source of truth for the plugin. Nothing is edited inside `test-forum/`.
  It mirrors a MyBB forum root, which is how MyBB expects a plugin package to be laid out:
  deploying to real hosting is copying the contents of `plugin/` over the forum's root
  directory, and `scripts/deploy.sh` does exactly that. Anything that must not be uploaded
  to a web root (docs, tooling) stays out of `plugin/` - the plugin's documentation is
  `PLUGIN.md` for that reason.
  - `plugin/inc/plugins/events.php` - plugin metadata, install/activate/uninstall.
  - `plugin/inc/plugins/events/inc/` - shared functions, hooks, installers, render helpers.
  - `plugin/inc/plugins/events/admin/` - Admin CP module.
  - `plugin/inc/plugins/events/templates/` - templates as `.html` files; they are synced
    into MyBB's `templates` table on install/activate.
  - `plugin/inc/tasks/` - MyBB scheduled task entry points (MyBB requires a real file here).
  - `plugin/*.php` - front-end pages. MyBB pages `require ./global.php`, so these sit at
    the forum root, not under `inc/`.
  - `plugin/jscripts/events/` - assets the front end and the Admin CP share.
  - `plugin/admin/modules/events/` - Admin CP module registration.
- `test-forum/` is a disposable MyBB tree (gitignored). `scripts/bootstrap.sh` downloads the
  pinned MyBB release into it, `scripts/deploy.sh` copies the plugin in, and
  `scripts/install-theme.sh` imports the garrison's custom theme and makes it the default.
- `tests/` is the Playwright end-to-end suite; `scripts/` holds the environment tooling.

## Everyday commands

```bash
./scripts/bootstrap.sh          # bring the environment up (first run, or after a wipe)
./scripts/bootstrap.sh --fresh  # wipe test-forum/ and the database and rebuild
./scripts/deploy.sh                     # push plugin/ changes into test-forum/
npx playwright test             # run the suite
npx playwright test --ui        # run it interactively
```

After changing anything under `plugin/`, run `./scripts/deploy.sh`. After changing a template,
the stylesheet, or anything in `events_install()`/`events_activate()`, also re-run
`docker compose exec -T web php /dev/stdin < scripts/provision.php` so the plugin is
re-activated and the templates are re-synced, then `./scripts/db-snapshot.sh` so the suite's
baseline picks the change up.

## Things worth knowing

- `scripts/db-snapshot.sh` is a plain dump: it records whatever the faked clock was when
  it ran. Taking a snapshot straight after a test run bakes that run's forward clock into
  `users.lastactive`, and every later restore then starts with timestamps in the future -
  which surfaces as page views failing at random with "BIGINT UNSIGNED value is out of
  range", not as anything that points at the snapshot. Run `scripts/db-restore.sh` first
  (it resets the clock and realigns the timestamps), then re-provision, then snapshot. It
  records the run's _content_ as well: the last test's threads, posts and PMs are still on
  the board when the run ends, so a snapshot taken after a run bakes them into the
  baseline that every later run starts from. Restoring first is what clears them.
- The plugin runs on PHP 7.4 to the latest 8.x (the garrison's host is 8.2), and CI runs
  the suite on both (`PHP_VERSION`, see README). Write for 7.4 - no `str_contains()`,
  `match`, `?->` or other 8.x additions - and for 8's strictness: an undefined index or
  property that 7.4 reports as a notice MyBB ignores is a logged warning on 8, which fails
  `health.spec.ts`. That includes MyBB's own code tripping over what the plugin hands it:
  a PM whose `fromid` names a deleted member, or one sent from the reminder task, where
  `task.php` loads no user at all and `$mybb->user['uid']` does not exist.
- The error-log assertions (`tests/helpers/error-log.ts`) ignore a short, exact list of
  warnings the garrison theme's templates raise on PHP 8 - variables and keys its
  templates read that MyBB never sets. Add to that list only for a warning raised inside
  an eval'd _theme_ template; one from anywhere else is a real failure.
- libfaketime is built from a pinned release in `docker/web.Dockerfile`, not installed
  from Debian. PHP on the newer images reads file times through `stat64()`, which Debian's
  0.9.10 does not intercept, so every file written under a moved clock looked older than
  `time()` and MyBB served a theme's cached stylesheet through `css.php` instead. 0.9.13
  also refuses - by killing the process - an offset with an `s` suffix, which older
  versions ignored, so `tests/helpers/clock.ts` writes a bare number of seconds. It kills a
  process over an _empty_ file just the same, and with `FAKETIME_NO_CACHE` every process
  re-reads the file on every clock call, so the file is only ever replaced by rename
  (`write()` in `clock.ts`, `reset_faketime` in `scripts/env.sh`), never rewritten with
  `writeFileSync` or `>`. Rewritten in place, it is empty for an instant; when Apache's
  parent reads it then, the container exits and the rest of the run fails with
  `Could not read the container clock ... (fetch failed)`.
- Everything runs in Docker. Log and file paths in debugging code must be container paths
  (`/var/www/html/...`); `test-forum/` on the host is the same directory.
- MyBB's `insert_query()`/`update_query()` quote values but do **not** escape them. Every
  string value must go through `$db->escape_string()` - an apostrophe in a description is
  enough to break an install.
- MyBB has no way to express SQL `NULL` through those helpers, and an empty string is not a
  valid `DATETIME` under strict mode. Nullable columns are cleared with a follow-up
  `write_query`.
- MyBB templates are eval'd double-quoted strings. `{$var}` interpolates; there are no
  conditionals or loops. Anything repeated or conditional is built in PHP and passed to the
  template as one variable.
- Front-end hooks are registered at the top of `inc/plugins/events.php` (MyBB includes active
  plugin files on every request). Registering them in `_activate()` only ever runs once.
- Front-end styling goes in `plugin/inc/plugins/events/stylesheets/events.css`, never in a
  `<style>` block in a template. It is installed as a real theme stylesheet on the master
  theme so themes inherit and can override it; an inline block would out-specify them.
- The plugin's own JavaScript is emitted inline, from `events_form.php`:
  `events_event_days_script()` keeps the event form's day rows in step with the start and
  end dates, `events_datepicker_script()` turns the date boxes into calendars, and
  `events_tag_field_script()` turns the excluded members box into a tag input that searches
  the board's members through MyBB's `xmlhttp.php?action=get_users`. Inline rather than
  served as files because the same scripts run on the front-end form and the Admin CP one,
  which are served from two different roots. Everything else is rendered by PHP, and a page
  must still work with the script turned off - each of those three enhances a control that
  posts the same thing either way, and the server validates what arrives regardless.
- An event's description is BBCode, written in MyBB's own editor on both forms
  (`build_mycode_inserter()` via `events_description_editor()`), and rendered with MyBB's
  own parser (`events_parse_description()`). The front end gets the whole editor from the
  `codebuttons` template, which carries its own stylesheet and scripts; the Admin CP half
  returns only the configuration script, so `events_admin.php` has to put sceditor in
  `$page->extra_header` _before_ `output_header()` runs. Miss that and the box is a plain
  textarea with no error anywhere. Anything that shows a description has to go through the
  parser - `events_description_text()` is the plain-text pass the iCal feed needs - and the
  announcement thread carries it unescaped, unlike every other value it interpolates.
- The Preview button on both event forms is an ordinary submit that posts the form and
  comes back with it, and it carries `formnovalidate`. Without that the browser refuses to
  submit a form whose required title and dates are still empty, which is precisely when a
  description is being previewed.
- Styling for a control that appears on both forms cannot live in `events.css`: that is a
  theme stylesheet, and the Admin CP loads no theme at all. Those go in
  `plugin/jscripts/events/` as a sheet both roots link
  (`events-datepicker.css`, `events-tags.css`), tinted from the same `--events-*` custom
  properties so a theme still controls them.
- Test helpers must not probe the page with `count()` or `all()` straight after a click
  that navigates - neither auto-waits, so they read the outgoing page. `tests/helpers/rsvp.ts`
  has `settleOnStep()` for this. The race only loses on slower-loading themes, so it passes
  locally and fails where it matters.
- The test forum runs the garrison's live theme (see README), not MyBB's default. Anything
  that reaches into rendered board markup - `events_nav_menu()`, which swaps the board's
  Calendar menu item for an Events one on `pre_output_page` - has to cope with a theme that
  rewrites MyBB's header wholesale, so it matches on the Calendar link rather than on any
  one theme's container markup. The plugin's own templates are safe: they sit in the master
  template set (`sid = -2`), which every theme falls back to.
- That theme depends on the Smart Thread Link plugin for `{$thread['smartlink']}`, which is
  how its thread listings link a thread. `scripts/install-smartlink.sh` installs it and
  `scripts/provision.php` activates it. Without it the board looks fine but every thread
  subject in a forum is an `<a href="">`, so nothing a test posts - an event announcement,
  a troop report - can be reached from the forum it was posted into.
- The theme's TK ID badge under each avatar is filled by a script in its `headerinclude`,
  from the profile field named "TKID", "Legion ID" or "Legion ID (TKID)" (production's) - on
  posts, the chip MyBB prints for a field set to show on the postbit. `scripts/provision.php`
  turns that on for the Legion ID field; it never chooses a field's id, since the script runs
  on boards that are not ours.

- Plugin settings are created by `events_install_settings()`, which runs from _both_
  `events_install()` and `events_activate()`. MyBB gives plugins no upgrade hook, so a
  setting added to that list only reaches an already-installed board because activation
  tops it up - the same reason `events_upgrade_database()` runs there. Existing settings
  keep their values.
- Every schema change is an upgrade file, one per change, in
  `plugin/inc/plugins/events/upgrades/`, named `NNNN_what_it_does.php` so that name order
  is age order. Each returns a closure taking `$db` rather than defining a function, so no
  two can collide. `events_install_database()` is frozen at the schema the first boards
  were installed with - never edit its `CREATE TABLE`s. `events_upgrade_database()` runs
  every upgrade missing from `event_plugin_schema_upgrades`, oldest first, and records each
  after it finishes; activation calls it on an installed board and `events_install()`
  calls it straight after the baseline, so a new board and an upgraded one reach the
  current schema by the same steps and there is one path to test. An upgrade interrupted
  halfway runs again from the top (MyISAM, no transactions), so every step in one is
  guarded on its own - check the column is missing before adding it. Never edit or rename
  an upgrade that has shipped: a board that has run it will not run it again. A table an
  upgrade creates also goes in `events_plugin_tables()`, or uninstall leaves it behind.
  The tracking table is deliberately not in the suite's `PLUGIN_TABLES`, which are emptied
  between tests.

- Forms use the plugin's own `.events_label` / `.events_input` / `.events_hint` /
  `.events_option` classes, never MyBB's `.form_row`, which puts the label, control and
  hint on one line and leaves the control unstyled.
- The print ribbon's logo and the attendance charts' marks are the only places the plugin
  writes an inline `style` attribute, and both pass a value rather than styling: the logo URL
  goes over as a `--events-print-logo` custom property and `events.css` paints it as a
  background image inside `@media print`, and a chart mark's size goes over as
  `--events-chart-at`, which `events-charts.css` turns into a height, width or position. An `<img>` would be fetched on every page view even though the
  ribbon is `display: none` on screen, `loading="lazy"` included.
- Printing is handled entirely in `events.css`, and it works by keeping `.events_page_wrap`
  and the ancestors holding it in the document and hiding every other element. That is
  deliberately blind to the theme - naming a header or a footer would not survive the next
  one - so anything that has to appear on paper must be rendered _inside_ that wrapper.
  `{$events_print_header}` is there for exactly that reason, and every full-page template
  opens with it.
- Two runs of the e2e suite cannot overlap. `workers: 1` serialises tests _within_ a run,
  but nothing serialised the runs themselves, and global setup restores the database and
  wipes `.devenv/auth` - so a second run (another terminal, the VS Code Playwright
  extension, a second agent session) truncates tables mid-test and deletes the login state
  the first one is about to read. It surfaces as `No cached login for <user>` or as
  assertions on rows that vanished, landing on whichever tests happened to be running, so
  the suite looks flaky and no single test looks broken. `tests/helpers/suite-lock.ts`
  holds a PID lock: `playwright.config.ts` checks it (before Playwright empties
  `outputDir`, which would otherwise take the running suite's traces with it) and global
  setup claims it. A lock left by a dead process is taken over automatically. The claim is
  atomic (the file is written whole and hard-linked into place, which fails if the name is
  taken): it used to read and then write, and sessions queued on the same pid all start the
  moment it exits, so two of them read "free" in the same second and restored the database
  at once. The config only checks, never claims - an editor's test explorer loads it to
  list tests and then idles, and a claim there would hold the suite while the editor is open.

- Never delete `.devenv/suite.lock` to get a run moving. The lock takes itself over when the
  process that wrote it is gone - `assertNoRunInFlight()` checks `isAlive(pid)` before it
  honours a lock - so a lock that is blocking you is one whose owner is _still running_, and
  removing it does precisely the damage the lock exists to prevent. If a lock ever does
  outlive its process, that is a bug in `suite-lock.ts` to fix, not to route around.

- When the lock is held, find out who holds it before doing anything else. The file carries
  the pid and the start time, and `ps -p <pid> -o pid,etime,command` says what that run is
  doing and how long it has been at it. Several agent sessions are often working in this repo
  at once, so also ask `ListAgents` which peers are alive and which are busy: a lock held by a
  session that is still working is one to wait behind, and its run may already be exercising
  the change you were about to test.

- Queue behind a held lock instead of racing it. Wait on the pid from the lock file, which
  costs nothing:

      while kill -0 <pid> 2>/dev/null; do sleep 15; done

  and then start your run. Sessions that all wait this way serialise cleanly; sessions that
  each decide the lock is stale corrupt each other's runs and their own.

- Read the pid from the lock, and never look for a run by matching process names. A
  `pgrep -f "playwright test"` matches the shells sitting in wait loops too, since that
  string is in their own command lines - three sessions deadlocked on exactly that, waiting
  on each other while the lock sat free. Narrowing it to `node.*\.bin/playwright` swapped
  that for the opposite failure: pnpm starts the runner as
  `node_modules/.bin/../.pnpm/.../cli.js test`, which that pattern does not match, so a
  live run - the docs screenshot suite included - read as nothing running and its database
  was restored out from under it. The lock is written by whatever started the suite, however
  it was started, so its pid is the only answer that does not depend on the command line.

- The lock only guards `npx playwright test`. It does **not** guard `scripts/db-restore.sh`,
  `scripts/db-snapshot.sh` or `scripts/provision.php`, and every one of them will wreck a run
  in flight - restoring the database mid-suite empties the tables the running tests are
  asserting on. The failures land on whoever happens to be running, not on whoever ran the
  script, so it reads as flakiness rather than as interference. Gate those three on the
  lock's pid in the same command, so a held lock stops them rather than being printed on
  the way past:

      pid=$(sed -n 's/.*"pid": *\([0-9]*\).*/\1/p' .devenv/suite.lock 2>/dev/null)
      if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
        echo "suite running as pid $pid" >&2
      else
        ./scripts/db-restore.sh && ...
      fi

  A lock file whose pid is dead is normal - nothing removes it when a run ends - and does
  not need clearing. A snapshot taken while a run is going is wrong as well: it records that
  run's clock and content, and every later run starts from them.

- The region list is a setting the board edits, not a constant. `events_regions()` reads
  it, the `region` column is a `varchar` rather than the enum it shipped as, and the
  Admin CP settings page owns all three ways it changes - renaming (a box saved with the
  form), adding and deleting (each its own action, confirmed in a dialog). Every one of
  them has to keep four things in step: the list, the events filed under each name, the
  `Region=fid` announcement-forum map, and the `events_region_units` map of regions run by
  another unit - both maps keyed by name too. Miss the forum map and a rename silently
  stops routing that region's announcements; miss the unit map and its cross-posted
  events silently stop saying they are not the real signup sheet.
  `events_admin_save_region_settings()` writes all three settings together for that reason.

- A region run by another unit (`events_units.php`) is a neighbouring garrison's, and its
  events are cross-posted here: each one needs an `external_signup_url`, and the card, the
  RSVP confirm step and the announcement post all say signing up here is not signing up
  with them. The unit map is JSON, not `Region=value` pairs, because a unit's name is free
  text. Its logos are files in `uploads/events/`, which with the Garrison Connect logos
  are the only files the plugin writes: one per upload under a random name, stored only once the rest of the settings form has
  validated, and deleted once the setting stops naming them - on replace, Remove, clearing
  Run by, deleting the region and uninstall. `events_delete_unit_logo()` refuses any path
  it did not generate, since the setting can be edited by hand. SVGs are accepted but
  refused if they carry a script, an event handler or an outside link, because they are
  served from the board's own origin. Tests seed the map with `setRegionUnits()`
  (`tests/helpers/units.ts`) and clear it, files and all, with `clearRegionUnits()`.
  Both touch `uploads/events/` only from inside the container as `www-data`
  (`runPhp(..., { user: 'www-data' })`), never with `fs` from the host: on CI's Linux
  runner the bind mount keeps ownership, so a folder the runner creates is one Apache can
  neither upload into nor delete from. macOS ignores ownership on the mount, so a helper
  that gets this wrong passes locally and fails only in CI.

- Nothing may leave an event filed under a region that is not on the list. Such an event
  is invisible to the region filter and is rejected by the event form the next time
  anybody saves it, so it reads as "the event vanished" rather than as a settings bug.
  That is the whole reason deleting a region asks where its events go first.

- A board starts with no regions, and an empty list is a real state, not a fallback: every
  event is filed under `''`, and everything that asks for or shows a region checks
  `events_has_regions()` and leaves it out. The two states never mix - deleting the last
  region empties its events' region, and adding the first files every event under it.
  `events_restore_legacy_regions()` exists because an empty setting used to fall back to
  Sydney/Hunter/Canberra/Other: a board upgraded with a blank setting and regional events
  gets that list written for real on activation.

- The events table's `region` column is `utf8mb4_bin`, unlike every other text column.
  The region list is exact strings in PHP, and under the table's `general_ci` the database
  treated `Cafe` and `Café` as one value in every GROUP BY, WHERE and CASE the region code
  runs: renaming one dragged the other's events along, and deleting one found no events of
  its own and skipped the "where do they go" step. Keep it binary - a `CONVERT TO` over
  that table would reset it. The duplicate-name check (`mb_strtolower()`) is only there to
  stop the same place being typed twice; it does not have to agree with the database.

- The settings form writes every setting on it at once, so a save from a page opened
  before someone else's change silently reverts it - and for a region added meanwhile,
  that drops it from the list while its events stay filed under it. The form carries
  `settings_version`, a fingerprint of every row in the `events` setting group
  (`events_admin_settings_version()`), and a save whose token no longer matches is
  refused whole and sent back to a fresh form. It fingerprints the rows rather than
  keeping a counter so that region add/delete and MyBB's own settings screen are covered
  without having to remember to bump anything. A form re-rendered after a validation
  error keeps the token it was _submitted_ with, not a fresh one.

- Changing a setting from a test means changing it the way the Admin CP does. MyBB serves
  `$mybb->settings` from the generated `inc/settings.php`, not from the `settings` table,
  so a row written with SQL is invisible to every page until something calls
  `rebuild_settings()`. `tests/e2e/regions.spec.ts` drives the Admin CP for exactly this
  reason, and restores the list the same way in its teardown.

- The Admin CP loads no theme stylesheet at all, so a control the plugin adds there has
  nowhere to be styled from except `plugin/jscripts/events/events-admin.css`, linked
  as `../jscripts/events/` the same way the datepicker's sheet is. `events.css` is a theme
  stylesheet and never reaches the Admin CP. That sheet goes into `$page->extra_header`
  from the module dispatcher, for every action - not echoed into the body beside the
  controls it styles, the way the datepicker's and the tag field's are. It sizes the
  description box, and sceditor builds the editor at whatever size that box has resolved
  to when the page is ready, so a stylesheet still arriving further down the body is a
  race with that measurement.

- MyBB's Admin CP stylesheet sets every `textarea` to a flat `width: 400px`. Anything the
  plugin renders there that has to be bigger than a signature box has to say so itself,
  and where the box is bound to an editor, so does the editor: sceditor copies the
  textarea's rendered size once, at init. At 400px its toolbar wrapped onto three rows
  and left a 7px editing area - which reads as a broken editor rather than as a narrow
  one. `tests/e2e/admin-events.spec.ts` asserts the editor fills its cell.

- The region X and the Add Region button are ordinary links to a confirmation page that
  asks the same questions and posts the same fields; the dialog is an enhancement that
  intercepts the click. `tests/e2e/regions.spec.ts` runs a `javaScriptEnabled: false`
  describe over that fallback, because it is the half that would otherwise rot unnoticed.

- `verify_post_check()` behaves differently in the Admin CP: on the front end it calls
  `error()` and stops the request, but with `IN_ADMINCP` defined it merely _returns false_.
  Calling it bare there - `verify_post_check($mybb->get_input('my_post_key'));` - therefore
  checks nothing at all, and both `events_admin_set_status()` and `events_admin_delete_event()`
  shipped that way. They are GET links, so that was a link an administrator could be sent and
  click. Every Admin CP action guards on the return value and `flash_message()`s
  `$lang->invalid_post_verify_key2` before redirecting, the way MyBB's own modules do.

- A test cannot exercise that guard with `page.goto()`. The board runs with
  `cookiesamesiteflag = 1`, and `verify_post_check()` also refuses any request whose
  `Sec-Fetch-Site` is not `same-origin` - which a typed navigation never is. A `goto()` to one
  of those links is refused whatever key it carries, so a test written that way passes against
  code that checks nothing. `followAdminActionLink()` in `tests/helpers/auth.ts` sends the
  request with the header a click would carry, and takes `withKey: false` for the forged case.

- `events_hooks.php` is the only plugin include loaded on every request. Anything a hook
  needs from `events_functions.php` has to be `require_once`d, not assumed.

- MyBB has no per-thread permission, so hiding an event's announcement thread from a
  member excluded from that event means telling every surface that could name a thread,
  one hook at a time: `global_intermediate` (which covers every page that takes a `tid`,
  `pid` or `aid` - showthread, printthread, newreply, editpost, showpost, sendthread,
  ratethread, polls, report, moderation, attachment), `xmlhttp` and `archive_start` for
  the two entry points that never load `global.php`'s furniture,
  `forumdisplay_get_threads` for the thread list, `build_forumbits_forum` for the "last
  post" a forum row advertises, `search_do_search_process` for the search log,
  `search_results_start` for the saved query that View New Posts, Today's Posts and "Find
  threads by user" re-run instead of reading that log, `syndication_get_posts` for the
  feeds, `archive_forum_start`/`archive_forum_end` for the archive's forum listing (buffered
  and cut, since it echoes each line), `build_friendly_wol_location_end` for Who's Online
  and a profile's "Currently", `stats_end` for the top-thread lists, `reputation_vote`
  for "for post in thread", `usercp_forumsubscriptions_end` for the Forum Subscriptions
  page's "last post" (it builds its rows without `build_forumbits()`), and
  `showthread_linear`/`showthread_threaded` with `showthread_end` for Similar Threads, whose
  row template is wrapped in marker comments and the hidden rows cut back out. The
  garrison's theme leaves `{$similarthreads}` out of `showthread` altogether, which is why
  its test reads the page in MyBB's Default theme. A move's "Moved:" redirect stub is in the hidden set
  (`events_hidden_thread_ids()`), and copying an announcement is refused outright
  (`class_moderation_copy_thread`), since no hook says which tid the copy got. Saving an
  event drops the hidden members' thread subscriptions, and posting its announcement takes
  their forum-subscription notices back out of the mail queue. Adding a surface means
  another hook - there is no central place to put this, and a missed one is a thread the
  excluded member can read.

- `events_block_hidden_thread()` checks _every_ reference a request carries - tid, pid,
  newreply's `replyto`, an attachment, a poll - and refuses if any is hidden. It used to stop
  at the first one it found, and pages disagree about which they believe: `attachment.php`
  never reads `tid`, `polls.php` and `editpost.php` go by the poll or the post, and
  `moderation.php` overwrites `tid` with the post's. A visible `tid` sent alongside
  vouched for all of them. The multiquote cookie, which `newthread.php`, `newreply.php` and
  `get_multiquoted` quote in full whatever thread each post is in, is filtered rather than
  refused: hidden posts are taken out of `$mybb->cookies['multiquote']` for the request.

- Two of those surfaces do not identify their thread the way the rest do, and a hook
  registered on them is not the same thing as a hook that fires. The archive parses its
  thread out of the URL _path_ (`archive/index.php?thread-12.html`) into `archive/global.php`'s
  own `$action` and `$id`, and never touches `$mybb->input['tid']` - so
  `events_block_hidden_thread()` has to read those globals when `IN_ARCHIVE` is defined, and
  check `$action` with them because `$id` is a _fid_ when the action is `forum`. On
  `xmlhttp.php` only the actions that name a `tid` or a `pid` are covered, which is why
  `tests/e2e/exclusions.spec.ts` probes `action=edit_post` rather than a quote endpoint:
  `get_multiquoted` reads its posts from a cookie, so nothing about the request says which
  thread it is for. The archive was leaking whole announcement posts to excluded members for
  exactly this reason, and it looked closed in the hook list the entire time.

- Three leaks are known and left, because closing them is not something MyBB offers a hook
  for: forumdisplay counts a forum's threads further up the page than any hook it has, so
  the count behind the page links includes a hidden thread; the board index's thread and
  post totals are cached columns on the forum; and the portal's "latest discussions" list
  runs its query with no hook anywhere near it. All three are numbers or a page the board
  need not have turned on - none of them is a subject line. If a fourth appears, check
  whether it leaks a subject before treating it the same way.

- An announced event is read _in its thread_. `events_thread_postbit()` swaps the
  `postbit`/`postbit_classic` templates for `events_postbit` while the thread's first post
  is built and restores them straight after, because MyBB gives a plugin no way to replace
  a post's output. Paging, anchors, quick reply and thread tools stay MyBB's own. The card
  itself is `events_render_event_card()` (`events_event_card.php`), shared with `event.php`,
  which now only renders it when `events_event_thread()` finds no thread the viewer can open
  (pending drafts, no forum for the region, no forum access) and otherwise 302s to the thread.
  Guests and anybody `events_can_view_event()` refuses get the generated first post, which
  is also what Tapatalk shows, so that post must stay complete. Link to an event with
  `events_event_url()`, not a hard-coded `event.php?id=`.

- Because of that, `events.css` is attached to `showthread.php` and reaches _every_ thread
  on the board. Nothing in it may apply outside the plugin's own markup. The print rules
  in particular are scoped to `body:has(.events_page_wrap)`: unscoped, they hide everything
  that is not an event, so printing an ordinary thread would come out blank.
  `event-threads.spec.ts` guards this.

- Every date the plugin stores is a _wall clock_ in the board's configured event timezone
  (the `events_timezone` setting, picked in Admin CP -> Event Management -> Settings). The
  columns carry no offset, so the zone is what gives them meaning, and the server's own
  timezone is deliberately not it - a garrison's events happen where the garrison is, and
  moving hosts must not walk every signup cutoff sideways. Use `events_strtotime()` to read
  one and `events_date()` to write or render one (both in `events_functions.php`); plain
  `strtotime()`, `date()` and `my_date()` read the server's zone and will be right on the
  UTC test container and wrong on the garrison's host. `gmdate()` is correct only where the
  output is an absolute instant, which is `ical.php` and nowhere else. The test container
  runs UTC and provisioning pins the setting to UTC, so a missed conversion passes every
  spec but `timezone.spec.ts`, which is the one that parks the board in Brisbane.

- An event can be created and edited from two places - the Admin CP module and
  `manage_event.php` on the front end - and only the rendering differs. Reading the POST,
  validating it and writing the rows all live in `events_form.php`, which both require.
  Anything added to the event form has to go in there, or the two forms start disagreeing
  about what a valid event is, which shows up as an event the Admin CP would have rejected.

- Removing a day from an event cancels every signup that held it, whole, and PMs those
  members from whoever saved. Removing only the claim on the day used to leave a signup
  with no days, which the event page reads as "every day" and the attendance sheet as
  none. Both forms stop at `events_day_change_to_confirm()` first and save only when its
  button is clicked. The button posts a token of the days and members it listed, so a
  form changed in between is warned about again. When an event goes back to one day, the
  day it still runs on doesn't count as removed, even though its row is deleted. A
  single-day event has no rows to diff, so its one day is a stand-in with id 0
  (`events_single_event_day()`, read from the stored dates _before_ the save overwrites
  them): moving it to another date cancels and PMs every signup the same way.

- A PM to several recipients is all-or-nothing: `PMDataHandler` refuses the whole message
  if any one `toid` is not a user, even with `admin_override`. The troop-report reminder is
  one such PM, so a single signup held by a deleted member used to stop it for the whole
  event, every night, with no error anywhere. Deleting a member now drops their rows
  (`events_user_deleted()` on `datahandler_user_delete_end`, registered in both contexts
  because the pruning task runs from front-end page views), and the reminder still joins
  `users` so a stray row can never do it again. Any new multi-recipient PM must do the same.

- The plugin's tables are MyISAM, like the rest of the board, so there are no transactions,
  and a double-clicked submit is two requests racing through the same check-then-write.
  Anything that reads state to decide what to write holds a named lock
  (`events_acquire_lock()` / `events_release_lock()`, MariaDB `GET_LOCK`) around both, and
  does the read _after_ taking the lock. `events_save_signup()` locks the whole event
  (`events_signup_lock()`), not one member: whether a signup gets a place depends on
  everybody else's, so two members confirming for the last place under per-member locks
  both got it. A second Confirm still becomes an update to the first. `events_save_event()`
  holds the same lock across its withdrawals, cancellations, day changes and rebalance, and
  so calls `events_write_signup()` (the unlocked body) rather than `events_save_signup()`. `troop_report.php` and the reminder
  task share a lock per event, so a second submit is told the report is posted and linked
  to it. `events_sync_event_thread()` holds `events_thread_lock()` around reading
  `thread_id` and posting the announcement, so a double-clicked Save or Make Live updates
  the first request's thread instead of posting a second one that no event points at (and
  that the exclusion hooks therefore never hide). The body is `events_write_event_thread()`. `tests/helpers/double-submit.ts` fires overlapping submits from the page. The
  signup race only loses some of the time, so one passing run of a test like that proves
  little.
- Troop attendance (`events_attendance.php`) is counted from the report's _first post_,
  never from the form that posted it, so posting and editing reach it by the same path.
  Posting is `events_post_troop_report()` (`events_troop_report.php`), which
  `troop_report.php` and `scripts/seed-demo.php` both call. Do not post a report any other
  way, or it counts nobody. Editing is `events_troop_report_edited()` on
  `datahandler_post_update_end`. That hook sees every post edit, the plugin's own
  announcement rewrites included, so it bails out on one indexed lookup unless the post is
  the first post of a posted report's thread. It is registered at file level in
  `events.php`, beside the member-deletion hook, rather than in `events_register_hooks()`.
  Counting holds the report's lock (`'troop_report:'.id`), so the posting path calls
  `events_write_troop_attendance()`, the unlocked body, because it already holds the lock.

- A recount replaces the rows of members who still exist and keeps everybody else's. A
  deleted member's signup is gone, so nothing could rebuild their row, and their troops
  still happened. `events_delete_member_data()` deliberately leaves attendance alone, and
  every statistic `LEFT JOIN`s `users` and names a missing member "[deleted user]". The
  percentile on My Troops is the exception: it joins `users` and leaves them out.

- The matching rule is `events_attendance_matches()` and nothing else. The username is
  matched case-sensitively as a whole word, and a trooper with a Legion ID on file must
  also have its digits appear as a standalone number. The report text is
  `events_attendance_text()` - the parsed post with entities decoded - so a name inside
  BBCode, or one the draft escaped with `&#91;`, still matches. A change to the draft's
  roll call (`events_troop_report_roster_line()`) that drops the username or the ID stops
  a drafted report counting anybody, and `troop-attendance.spec.ts` posts the draft as it
  comes to catch exactly that. Costumes are a snapshot taken at count time; date and region
  are joined from the event, so a region rename needs nothing here.

- _Where_ a member is named decides what they are credited with:
  `events_attendance_sections()` splits the report's BBCode at its roster headings (a
  heading naming troopers credits trooping, one naming wranglers credits wrangling, and
  everything else - location, write-up - credits nobody), and the matching rule runs on
  each section. A report with no roster headings at all returns null and is read the old
  way, each signup in its own role against the whole text, so reports posted before this
  still recount the same. A new list in the draft needs a heading the parser reads, or the
  people in it are credited with nothing. A trooping credit carries the trooper signup's
  costumes; a wrangling one carries none. Wrangling goes only to a member with a wrangler
  signup, or to a trooper signup that earned no trooping credit (wrangled on the day) -
  never on top of trooping, so trooper is evaluated before wrangler. Before any of it,
  `events_attendance_without_guest_hosts()` cuts every line from "guest of" to its end:
  being named as a guest's host is not being there, and a member whose guest came without
  them gets nothing.

- MyBB's Admin CP `generate_select_box()` writes each option's key into `value=""` as it
  is, and compares the selection with the key as it is. A select whose keys are
  board-supplied text - a region - needs its keys _and_ its selected value passed through
  `htmlspecialchars_uni()`. The event form's region select and the Reports filter both do
  this. Escape only the labels and a quote in a region breaks out of the attribute; escape
  the keys but not the selection and the filter silently shows "All regions" while
  applying the region. `field-escaping.spec.ts` resubmits the Reports filter to catch both.

- The attendance charts (`events_charts.php`) are HTML and CSS, not SVG and not a script:
  they are drawn in the Admin CP and the User CP, read with the script off, and keep their
  text at text size on a phone. Their sheet is `jscripts/events/events-charts.css`, linked
  from both roots - through `events_admin_assets()` in the Admin CP and from the
  `events_usercp_troops` template on the front end - and tinted from `--events-accent`
  (troopers) and `--events-wrangle` (wranglers), the same pair the event card's turnout
  dots use.

- Maximum troopers and wranglers work on one rule: a _place_ is a role on one day (or on
  the whole event, for an event with no days), its queue is every claim on it ordered by
  `claimed_at` (ties within the second by the claim's own `id`, never the signup's), and the first `max` of the queue are attending and the rest waitlisted.
  `events_waitlist_moves()` is that rule and nothing else; `events_rebalance_waitlist()`
  applies it and must run, under the event's signup lock, after anything that changes
  signups, days or maximums. It holds only because a claim keeps its `claimed_at` for as
  long as the member holds that day - which is why `events_write_signup()` diffs claims
  rather than deleting and re-inserting them. Re-inserting on every save would send a member
  to the back of the waitlist for changing their costume.

- Invited wranglers (guests with no forum account) are _not_ `rsvps` rows. They live in
  `event_plugin_rsvp_guests` and `_rsvp_guest_days`, and are merged into the `wrangler`
  queues only, by `events_signup_queues()`: each guest entry's `member` is `guest:<id>` and
  its `host_member` the inviting member's key. Claims are to the second and guests' ids
  are in a table of their own, so within one second a guest sorts directly behind its
  member's last claim on that place (`events_merge_queue()`), not behind every member: a
  member signing up in the same second as somebody's guests otherwise jumped them. Kept apart on purpose: dozens of queries read every `rsvps` row
  as a member to PM, roster to Connect, credit or remind, and a guest none of them knows
  about is merely left out, where a guest row among them would be PM'd or credited. So
  anything that _lists_ signups has to add guests itself - `events_get_guests()` returns
  them shaped like attendees (`is_guest`, the host's contact details, the guest's own
  WWCC) and `events_compare_queue_order()` sorts a mixed waitlist - and anything that
  _counts_ wrangler places has to count them, as `events_rsvp_count()` and the events
  listing's subquery do. Moves are grouped under the host for their PM
  (`events_grouped_move_places()`). Guests go with their member's signup:
  `events_write_signup()` with empty days deletes them, and with days re-syncs their claims
  to the member's days (`events_write_guests()`, which diffs by id so a rename keeps the
  place). `null` guests leaves them alone, which is what every caller but the wizard passes.
  The troop report lists them as `Name - guest of host` under Wranglers; the host is
  credited nothing for it only because the recount cuts "guest of ..." off each line.

- An event is a troop or a social event (`event_type`), and the roles it takes follow from
  that: `events_event_roles($event)` is trooper and wrangler for a troop and `attendee` alone
  for a social event. `events_rsvp_roles()` is every role that exists, for code that reads or
  clears signups whatever the event is (the queues, `events_write_signup()`), and
  `events_rsvp_role()` only proves a value is _a_ role, not one the event takes. Anything
  that lists, counts or offers roles for one event iterates `events_event_roles()` - iterate
  the other and a troop grows an Attendees count, or a social event a Troopers one. A social
  event never has a troop report, so everything downstream of one (reminders, attendance,
  the Reports tab, My Troops, the nudge) is a troop's alone; `events_is_social()` guards the
  entry points. The type cannot change once an event has signups, since every signup would
  be left in a role the event no longer takes.

- On an event with days, a signup's own `rsvps.status` is kept in step with its claims
  (attending if any claim is), so every `status = 'attending'` read elsewhere means "going,
  at least in part" and needed no change. Anything that lists _days_, though, has to look at
  the claim's status: `events_get_attendees()` returns only the claims with the status it
  was asked for (attending unless told otherwise), and `events_get_user_signup()` returns
  waitlisted rows too, with `day_status`. A new place a signup is read from has to decide
  which of the two it wants. The troop report, reminders and calendar want attending only.

- Who may write a troop report is `events_is_troop_report_author()`: the event's coordinators,
  whether or not they went, and anybody in the Garrison Members Group (or anybody at all while
  that setting is empty) who held a place in either role. `troop_report.php`, the event card's
  button and the reminder PM all ask it, and must go on agreeing: a reminder sent to anybody
  else links to a page that refuses them. The reminder goes only to those of them who attended.
  Of the fixtures, `trooper2` (501st group only), `wrangler` and `newbie` are not garrison
  members, so a test that needs a second author uses `nowwcc` or `gec`.

- A new front-end page needs three things beyond the file itself: a template file (synced
  on activate), its `THIS_SCRIPT` added to `EVENTS_STYLESHEET_ATTACHEDTO` in
  `events_stylesheets.php` - a page missing from that list renders completely unstyled -
  and a re-provision, since both of those live in the database at runtime.
  `tests/e2e/plugin-setup.spec.ts` asserts on both lists, so it fails until they match.
- The web container has libfaketime preloaded, reading `.devenv/faketime/faketime.rc`.
  Writing that file moves PHP's clock for both Apache and CLI. The database clock is _not_
  faked, so plugin code compares times in PHP rather than with SQL `NOW()`.
- Moving that clock _backwards_ has to be paired with realigning MyBB's activity
  timestamps. MyBB's shutdown handler adds `now - lastactive` to `users.timeonline`, which
  is UNSIGNED, so stamps left in the future make the next page view fail with "BIGINT
  UNSIGNED value is out of range" - and it is the dev forum in a browser that breaks, long
  after the run that caused it. The suite pairs the two in `moveClock()`
  (`tests/helpers/fixtures.ts`) and once more in `tests/global-teardown.ts`;
  `scripts/db-restore.sh` is the manual repair.

- The calendar subscription feed (`ical_feed.php`) is fetched by calendar servers with no
  session, so it defines `ALLOWABLE_PAGE` and its token is the entire access check.
  Everything it renders has to be asked _as the token's member_, by passing their uid -
  `events_can_view_event($event, $uid)`, `events_get_user_signup($id, $uid)` - never
  through a helper that reads `$mybb->user`, which on that page is a guest. The VEVENTs
  are built by `events_ical_vevents()` (`events_ical.php`) for both it and `ical.php`, so
  a change to what an entry says goes there once. Only the token's SHA-256 is stored
  (`events_feed.php`), which is why `calendar_feed.php` can show a link only in the
  response that made it.

- The subscription page also lives in the User CP (`usercp.php?action=events_calendar`,
  served from the `usercp_start` hook), and both halves of that have to survive a theme
  that rebuilds the User CP - the garrison's replaces MyBB's table layout with Bootstrap
  columns. `events_usercp_nav()` copies the theme's own Forum Subscriptions nav item,
  whatever its markup, rather than writing one; `events_usercp_layout()` lifts the frame
  around `{$usercpnav}` out of the theme's `usercp` template and closes what it opened.
  Fetch that template with `$templates->get("usercp", 0, 0)`: escaped for eval and then
  eval'd again, its attributes come out as `class=\"row\"` and the page falls out of the
  theme's grid with no error. `calendar-feed.spec.ts` checks the layout on both the
  garrison theme and MyBB's Default by position, not by markup.

- Every test starts with the forums as the snapshot has them. `restoreBoardContent()`
  (`tests/helpers/db.ts`, run by the `cleanBoard` fixture) puts back the threads, posts,
  forum counters, read markers, search log and thread-derived caches that global setup
  copied with `snapshotBoardContent()`. Threads used to outlive the test that posted them,
  and since every test starts the clock at the same instant, a run's threads all shared
  timestamps within seconds and where a new one sorted came down to how long earlier
  tests took: by the exclusion tests the events forum ran to two pages, the thread a test
  had just posted was on page 2, "it is listed" failed and "it is not listed" passed
  without checking anything. A new MyBB table that holds threads, posts or anything
  counted from them belongs in `BOARD_CONTENT_TABLES`. The datacache is restored only for
  the rows built from posts: `tasks` holds each task's next run, and rewinding it sets the
  reminder task off mid-test. A test that reads a listing to prove a thread is _absent_
  should check the listing is one page first, as `openForumListing()` in
  `exclusions.spec.ts` does.

- Every change to an event - created, edited, status set, deleted - is written to MyBB's
  Administrator Log by `events_log_action()`, under module `events`, whichever form made it.
  It writes the `adminlog` row itself rather than calling MyBB's `log_admin_action()`, which
  exists only in the Admin CP and reads its module from the request, and coordinators edit
  from `manage_event.php` with no Admin CP at all. Logging sits in the two forms and the
  status/delete actions, _not_ in `events_save_event()`, because the demo seed and tests call
  that from the command line. An edit names the fields it changed by comparing
  `events_event_log_state()` before and after the save; a new field on the event form belongs
  in that list too. The wording on the log page comes from `events_admin_log_action()` on
  `admin_tools_get_admin_log_action`, since the plugin ships no language files.

- `LICENSE` and `NOTICE` exist twice: at the repository root, where GitHub reads them, and
  in `plugin/inc/plugins/events/`, because the release zip is `plugin/` and Apache 2.0
  requires the NOTICE to travel with every copy. Edit both copies together;
  `plugin-setup.spec.ts` fails when they differ. The Admin CP's Support tab
  (`events_admin_support.php`) says the same things in MyCode rather than rendering the
  file, whose 80-column wrapping reads badly on a page - so a change to NOTICE's wording
  belongs there too. The spec holds the tab's copyright line to the file's.

- The Reports tab's Nudge (`events_admin_nudge.php`) checks the recipient's PM settings
  itself, in `events_nudge_pm_block_reason()`, before sending and again when the send is
  posted. It cannot leave that to `PMDataHandler`: for a sender whose group has
  `canoverridepm` - which an administrator's has by default - MyBB skips "receive PMs",
  the ignore list and buddy-only altogether, so a nudge from the Admin CP would reach a
  member who had turned PMs off. Anything else that PMs a member on an admin's behalf,
  rather than as a notice from the plugin, has to ask the same question.

- Saying you will troop fetches the member's costumes from the 501st Legion API
  (`events_sync_user_costumes()`, `events_legion_api.php`) and overwrites the costume
  profile field, on the attendance step and before the prerequisites step reads it. Nothing
  short of a member record _with costumes_ touches the field. The suite never calls the real
  API - the fixtures' Legion IDs belong to real members, whose costumes would replace the
  fixtures'. Provisioning points `events_legion_api_url` at `tests/stubs/legion-api.php`,
  which global setup copies to the forum root and which answers 503 unless a test stubs an
  answer (`tests/helpers/legion-api.ts`); the `cleanBoard` fixture clears the stubs. The
  fetch uses curl directly, not `fetch_remote_file()`, which refuses localhost and waits 10s.

## Garrison Connect

Boards running the plugin linked to each other (`PLUGIN.md` has the administrator's view).
The code is `events_connect*.php`; its suite is `tests/connect/`, run with
`npx playwright test -c playwright.connect.config.ts` after `./scripts/connect-env.sh`
(README). That suite holds the same lock as the main one, and `scripts/connect-restore.sh`
wrecks a run in flight exactly as `db-restore.sh` does - gate it on the lock the same way.

- **A trooper is a pair, never a uid.** `rsvps` and `attendance` carry `source_host`: ''
  for this board's members, the other board's address for a member signed up through
  Garrison Connect, whose `user_id` is their uid _there_. Board B's member 5 and this
  board's member 5 are two people. In PHP the identity is `events_member_key()`
  ("host|uid"), and anything that tells signups apart - queues, waitlist moves, the
  attendance sheet's merge, "is this me" - compares keys. A query that means "this
  board's member" says `source_host = ''`, or member 5 here reads member 5 of another
  board's signup as their own; a uid whose host is not '' is never handed to MyBB
  (`get_user()`, a PM, a profile link). Signup rows carry `data-member` always and
  `data-uid` only for this board's members. What another board told us about its members
  is `event_plugin_connect_members`, keyed by the same pair.
- **MyBB casts any `uid` request parameter to an integer** before the plugin reads it, so
  a key travels as `member` (`events_remove_signup_query()`). A `uid` carrying a key
  arrives as 0.
- **A board proves who it is by answering at its address**, over HTTPS curl verifies
  against the trust store (`events_connect_http()`), and every message after approval is
  HMAC-signed, stamped and nonced (`events_connect_signature()`). Never turn verification
  off, and never trust an address a message claims for itself. `config.php`'s
  `events_connect_url` and `events_connect_allow_private` exist for the test boards and
  have no Admin CP setting on purpose.
- **Nothing is sent from the request that made the change, and nothing outbound happens
  under a GET_LOCK.** A change queues an outbox row naming what changed
  (`events_connect_queue()`), and the message is written when the task delivers it, so a
  row queued twice goes once and always as things are by then. The only synchronous calls
  are the handshake and a member's signup to another board's event.
- **No message carries the recipient's own URL.** The live host's ModSecurity refuses a
  POST carrying a link to its own site (see the memory note about it); `verify` sends a
  hash of the address it is checking for that reason.
- **Another board's event shown here is an ordinary event row** with `connect_mirror_id`
  set, written through `events_save_event()` with `$input['connect']`
  (`events_connect_apply_mirror()`), so a day it loses cancels the signups on it like one
  of ours. It is never sent on to a third board, never edited here (both forms and the
  status action refuse it - `events_connect_is_mirror()`), and with full signups never
  rebalanced here: `events_rebalance_waitlist()` returns early and the roster the other
  board sends replaces the signups wholesale (`events_connect_apply_roster()`).
- **A mirror keeps its own board's timezone** in `events.timezone`. Anything that compares
  an event's dates with now runs inside `events_in_event_timezone()` (or after
  `events_enter_event_timezone()` on a page about one event) - `events_has_ended()` and
  `events_event_signup_lock_reason()` already do. Formatting a stored wall clock needs no
  zone, since it is read and written in the same one.
- **Region names are keys on both sides**, so a rename is a sixth thing to keep in step:
  `events_admin_apply_region_moves()` calls `events_connect_regions_moved()`, which renames
  the regions sent automatically, re-keys where incoming events land, and tells connected
  boards so they can re-key their rules for ours.
- **A connected board speaks only for its own members and its own events.** A notice is
  PM'd as this board itself, past the member's PM settings, so `events_connect_api_notice()`
  delivers one only to a member `event_plugin_connect_mirror_members` lists for one of that
  board's mirrors (written as rosters name them, kept after they leave, since the removal
  notice arrives after the roster that dropped them). A coordinator's removal also asks
  `events_pm_block_reason()` and goes as escaped text, not MyCode. A roster naming a third
  board's member writes their `connect_members` row only if nobody has, or if this sender
  wrote it (`events_connect_record_member()`); their own board's word is never overwritten,
  or any connected board could rename them and change whether a troop report counts them.
  A roster applies only to a full-signups mirror.
- **Every write to an event's signups ends in `events_rebalance_waitlist()`**, which is
  where the roster goes out to boards with full signups (`events_connect_roster_changed()`).
  A new path that changes signups without rebalancing leaves those boards behind.
- **A copy of an event that has happened is never deleted for a routing reason.** Its
  thread, signups and attendance are this board's history, and deleting it takes members'
  troop credit with it. A region map that stops showing it, a withdrawal or a severed
  connection leave it (archived, for the last two); only an administrator's own Remove
  deletes one. A copy is filed by the mirror row's `remote_region`, which a rename keeps
  current, never by the region in its stored snapshot, which is stale until the next send.
- **A board's region config is delivered before its events** (`events_connect_deliver()`
  orders by kind, then id): an event row queued before a rename keeps its older id, and
  arriving first it found no rule for its new region name and was taken down.
- **When an event stops going to a board with full signups, that board's members come off
  it** (the withdraw message's `after`), and when this board takes a full copy down on its
  own account it queues withdrawals for its members (`events_connect_queue_local_withdrawals()`).
  Either way round, nobody is left holding a place on an event their board no longer shows.
  A withdrawal for a member who was deleted or whose copy came down is refused nothing by
  the cutoff, but never touches an event that has happened.
- **Every upsert with full signups is followed by a roster at a new revision**, so a copy
  made fresh - or made again - shows who is going without waiting for somebody's place to
  change. A roster naming a day the copy does not have yet is applied but its revision not
  recorded, so the next one applies in full.
- **A Connect test never deletes a fixture user on any board.** The users table is not
  restored between tests, so a deleted `b_trooper1` broke every later test that used them,
  in whichever spec ran next. Register a throwaway, as `signups.spec.ts` does.
- **A garrison's logo is a file like a region unit's**, in `uploads/events/` under the same
  `unit_` names, so uninstall and `events_delete_unit_logo()` cover it. This board's is the
  `events_unit_logo` setting, uploaded from the tab's Edit page; another board's is
  `connect_peers.logo`, a copy fetched only from that board's own `base_url` - for a
  request, once the verify call has proved that address, so the request can show it - and
  put through the upload's checks, except that an SVG is rebuilt from an allowlist
  (`events_unit_svg_sanitise()`) and stays a vector rather than being refused: nobody on
  the receiving board could be told why it was, and fetched again only when the
  `logo_hash` they send changes (`events_connect_receive_logo()`). A logo that fails is
  ignored, never a failed message. Housekeeping deletes the copy for a request that ended
  without ever connecting; a severed connection keeps it, since its archived events still
  show it. Saving a new name or logo queues a `config` to every
  connection, which carries `events_connect_self_info()`; the daily ping carries it too.
  `resetConnectState()` clears the setting and the files between tests.
- **PHP 8.5 deprecates `curl_close()`**, which has done nothing since 8.0; call it only
  below 8 (`events_connect_http()`).
