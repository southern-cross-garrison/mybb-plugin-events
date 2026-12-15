# Brief: Garrison Connect overview — "Priority order" redesign

## Goal

The Admin CP Garrison Connect tab (`events_admin_connect_overview()` in
`plugin/inc/plugins/events/admin/events_admin_connect.php`) makes the actions admins come for
(answering requests, connecting to a board) look minor. Meanwhile the settings they rarely
change (garrison name, Accept Requests) fill the top of the page as an editable form. Rework
the overview so that:

- the settings shrink to a read-only summary at the top,
- the actions are real buttons, and
- requests can be answered right from the overview.

Also add a garrison logo to this board's settings and carry it to connected boards.

Read `AGENTS.md` first: PHP 7.4 and 8.x support, `$db->escape_string()` on every value, and the
deploy → provision → snapshot steps.

## Page layout, top to bottom

0. **Setup problems alert.** Unchanged (`events_connect_setup_problems()`).

1. **This Garrison: a read-only summary, not a form.**
   - Title bar: use a quieter grey gradient than the blue boxes (it is reference info).
     "This Garrison" on the left. On the right, in this order:
     - **"Test this board's address"** styled as a plain text link (see the note below).
     - an **"Edit"** button.
   - Body, one row:
     - The logo thumbnail (about 56px), or a dashed "No logo" placeholder. Next to it, a muted
       note: "Shown on events you share with other boards."
     - Three cells with a small grey label above a bold value: **Garrison Name**, **Address**
       (keep the existing "None: your board URL is not https." fallback) and
       **Accept Requests** (Yes/No).
   - "Test this board's address" stays a POST to `self_check` with the post key. The file's
     rule is that a link never acts on its own. So render the form's submit button styled to
     look like a link (e.g. a `.events_link_button` class in `events-admin.css`), not an `<a>`.
     Hide it whenever `$problems` is non-empty, as today.
   - **Edit** opens a new GET page, `connect_action=identity`. That page holds the current form
     (Garrison Name, Accept Requests) plus the new logo upload with a "Remove logo" checkbox.
     Saving still posts to `identity` and redirects back to the overview with "Saved."

2. **Requests waiting for you.**
   - Only `status = 'awaiting'` rows (incoming). Hide the section when there are none, as today.
   - Title: "Requests waiting for you" plus a small yellow count badge.
   - Columns: Garrison (a link to the review page) | Address | Requested | actions.
   - Row actions, all buttons:
     - **Approve**: a POST to `approve`, styled green.
     - **Reject…**: opens the reject modal (below), styled pink.
     - **Details**: goes to the review page.
   - Tint highlighted rows pale yellow (`#fffbe0`).

3. **Connections.**
   - `active` and `approved` rows, as now. **Default to also listing outgoing `requested`
     rows here**, with status "Waiting for them" and the existing Check now / Withdraw buttons.
     "Requests" now means "needs you". Confirm this with Kevin if unsure.
   - Title bar right: a **"+ Connect to a Board"** button. Keep `id="connect_new"`, because
     `tests/connect/handshake.spec.ts` relies on it, and keep it hidden when there are setup
     problems.
   - Empty state: "Not connected to any boards yet. Connect to a board or approve a request
     above."

4. **History** and **Blocked Boards**: unchanged, below everything else.

## Reject modal

- Reuse the existing modal pattern from `events_admin_regions.php`: `events_modal` markup,
  `events_admin_output_region_modals()` and the `.events_modal*` CSS in
  `plugin/jscripts/events/events-admin.css`. Same progressive enhancement: without a script,
  **Reject…** goes to the review page, whose reject form already works. The server validates
  either way.
- Modal contents:
  - Title: "Reject {garrison name}'s request".
  - **Reason**: a textarea (`name="note"`) with the hint "Optional. Shown to them."
  - **Reject**: radios `permanent=0` "Just this request" (the default) and `permanent=1`
    "Permanently: block further requests from {address}".
  - Footer: **Cancel** and **Reject Request** (pink). It posts to `connect_action=reject`
    with `id` and `my_post_key`.

## Buttons vs links

- Actions are buttons: Approve, Reject…, Details, Edit, + Connect to a Board, Check now,
  Withdraw, Retry.
- Names that open a record (garrison names in tables) stay links.
- The single deliberate exception is **Test this board's address**, which looks like a link.
- Note from `events-admin.css`: "MyBB styles input.button, not a.button". So navigation
  buttons (Details, Edit, Connect) need either a GET form with an `input.button`, or `a.button`
  given the same styling.
- Approve and Reject colours come from the Admin CP's own Yes/No radio colours: green
  `#d6eca6`/`#8dc93e` and the matching pink. Add them to `events-admin.css`.

## Remove the certificate fingerprint from the UI

The HMAC check plus OS trust-store validation already covers this, and admins can't act on a
fingerprint. Remove:

- the "Certificate / SHA-256 fingerprint" row on the Connect to a Board confirm page
  (`events_admin_connect.php` around line 439), and
- the fingerprint cell on the connection/review page (around line 537).

Leave the stored `peer_fingerprint` and the protocol alone. This is a UI change only.

## Garrison logo

1. **Setting.**
   - Add a new setting, `events_unit_logo`. Set it from the Edit page, not the generic
     settings screen, the way `events_region_units` works.
   - Upload with `events_store_unit_logo()` (`events_units.php`). It already applies the
     `EVENTS_UNIT_LOGO_MAX_BYTES` cap and the SVG check.
   - Replacing or removing the logo deletes the old file with `events_delete_unit_logo()`.
     Files go in `events_unit_logo_dir()`, so uninstall's `events_delete_all_unit_logos()`
     already cleans them up.
2. **Send.** Add `logo_url` (absolute https URL) and `logo_hash` (e.g. sha256 of the file)
   everywhere this board sends `unit_name`:
   - `events_connect_api.php` around line 235,
   - `events_connect_handshake.php` around line 192, and
   - the check-in data that `events_connect_handshake.php` around line 272 reads, so that a
     changed logo reaches boards that are already connected.
3. **Receive.**
   - New upgrade `0008_add_connect_peer_logo.php` (follow the existing upgrade pattern) adds
     columns `logo varchar(255)` and `logo_hash varchar(64)` to `event_plugin_connect_peers`.
   - **Default: keep a local copy rather than hotlinking.** Fetch only https URLs on the peer's
     own `base_url` host, apply the same size and SVG validation, and store the copy in the
     unit logo dir. Re-fetch only when `logo_hash` changes, and delete the copy when the peer
     row goes.
   - A logo that fails validation is ignored; never fail the handshake over it.
4. **Display.** In `events_connect_mirror_unit()` (`events_connect.php` around line 1329),
   return `'logo_url' => events_unit_logo_url($peer['logo'])` instead of `''`. The event card
   already renders it through `events_unit_logo_html()`, so a mirrored event shows the sending
   garrison's logo wherever region-unit logos already appear.

## Tests (Playwright, `npx playwright test -c playwright.connect.config.ts`)

- Update the existing selectors in `tests/connect/handshake.spec.ts` for the new layout.
- Add tests for:
  - section order (This Garrison summary → Requests → Connections);
  - the Edit page saving name and Accept Requests;
  - approving from the overview row;
  - rejecting through the modal, both with a note + permanent block and once only;
  - rejecting with JS disabled, through the review page;
  - no fingerprint shown on either page;
  - a logo uploaded on board A appearing on board A's event mirrored onto board B, then
    updating on B after A replaces it;
  - outgoing requests listed in Connections as "Waiting for them".
- `health.spec.ts` must stay clean on PHP 7.4 and 8.x.

## Out of scope

The connection detail page (sending/receiving settings, mirrors, outbox), the handshake
protocol beyond the added logo fields, and the other Admin CP tabs.
