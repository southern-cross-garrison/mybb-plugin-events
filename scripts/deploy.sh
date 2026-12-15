#!/usr/bin/env bash
# Deploy the plugin from plugin/ into the MyBB tree at test-forum/.
#
# plugin/ mirrors a MyBB forum root, the way MyBB expects a plugin package to be laid out,
# so deploying is copying it over the top of the forum - exactly what an administrator does
# when uploading it to a real board. The directories the plugin owns outright are synced
# with --delete so a file removed from plugin/ is removed from the forum too; everything
# else (the front-end pages, the task file) is copied in beside MyBB's own files.
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"

[ -d "$FORUM_DIR" ] || die "test-forum/ not found - run scripts/bootstrap.sh first"

deploy_to() {
    local forum="$1"
    for owned in inc/plugins/events jscripts/events admin/modules/events; do
        mkdir -p "$forum/$owned"
        rsync -a --delete "$REPO_ROOT/plugin/$owned/" "$forum/$owned/"
    done
    rsync -a "$REPO_ROOT/plugin/" "$forum/"
    log "Plugin deployed to ${forum}"
}

deploy_to "$FORUM_DIR"

# And to the Garrison Connect suite's other boards, where scripts/connect-env.sh has made
# them, so every board a test links together runs the same plugin.
for board in $CONNECT_BOARDS; do
    dir="$(connect_forum_dir "$board")"
    # An if, not `[ -f ] && deploy_to`: without the boards, that leaves the loop - and so
    # the script - exiting 1, and bootstrap.sh stops silently on a fresh checkout.
    if [ -f "$dir/inc/config.php" ]; then
        deploy_to "$dir"
    fi
done
