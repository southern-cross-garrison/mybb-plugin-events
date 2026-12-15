#!/usr/bin/env bash
# Bring up the extra boards the Garrison Connect suite links together.
#
# Garrison Connect is two forums running the plugin talking to each other, so its suite
# needs more than the one board bootstrap.sh builds. Boards B and C are copies of
# test-forum/ (board A), each with its own database in the same MariaDB and its own
# container running the same image, reachable from the others over HTTPS as
# garrison-b.test and garrison-c.test (see docker-compose.yml and docker/test-certs.sh).
#
# Copies rather than installs: a board installed from scratch would need the theme, the
# Smart Thread Link plugin and provisioning all over again, and would drift from A. Each
# copy's database is A's snapshot with a few settings and its fixture users' names changed
# (scripts/provision-connect.php), so A's provisioning is the one there is to maintain.
#
#   scripts/connect-env.sh     (re)create the copies and start their containers
#
# Re-run it after bootstrap.sh, or after anything that changes test-forum/ other than the
# plugin itself - deploy.sh keeps the plugin in step on every board.
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"

[ -f "$FORUM_DIR/inc/config.php" ] || die "test-forum/ not installed - run scripts/bootstrap.sh first"
[ -f "$SNAPSHOT_FILE" ] || die "no snapshot at ${SNAPSHOT_FILE} - run scripts/bootstrap.sh"

# Write the config.php keys Garrison Connect reads (see events_connect.php): the address
# the other boards reach this one by, and leave to talk to private addresses, which every
# container on a Docker network has. Replaced rather than appended, so re-running is safe.
connect_config() {
    local dir="$1" board="$2"
    local config="$dir/inc/config.php"
    sed -i.bak '/events_connect_/d' "$config" && rm -f "$config.bak"
    cat >> "$config" <<EOF
\$config['events_connect_url'] = 'https://garrison-${board}.test';
\$config['events_connect_allow_private'] = true;
EOF
}

connect_config "$FORUM_DIR" a

for board in $CONNECT_BOARDS; do
    dir="$(connect_forum_dir "$board")"
    log "Copying board A to board $(upper "$board")"
    mkdir -p "$dir"
    # Logs and the per-test stub answers are each board's own.
    rsync -a --delete \
        --exclude 'cache/mybb_errors.log' \
        --exclude 'e2e-legion-api/' \
        "$FORUM_DIR/" "$dir/"
    # As fetch-mybb.sh does for board A: on a Linux host the copy belongs to whoever made
    # it, and Apache in the board's container has to write its caches and uploads.
    chmod -R a+rwX "$dir/cache" "$dir/uploads" "$dir/inc" 2>/dev/null || true
    sed -i.bak "s/\$config\['database'\]\['database'\] = '[^']*';/\$config['database']['database'] = '$(connect_db_name "$board")';/" "$dir/inc/config.php"
    rm -f "$dir/inc/config.php.bak"
    connect_config "$dir" "$board"
done

log "Creating the copies' databases"
for board in $CONNECT_BOARDS; do
    name="$(connect_db_name "$board")"
    dc exec -T db sh -c "exec mariadb -uroot -p'$DB_ROOT_PASS' -e \"CREATE DATABASE IF NOT EXISTS \\\`$name\\\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; GRANT ALL ON \\\`$name\\\`.* TO '$DB_USER'@'%';\""
done

log "Starting the copies' containers"
dc --profile connect up -d $(for board in $CONNECT_BOARDS; do printf 'web-%s ' "$board"; done)

for board in $CONNECT_BOARDS; do
    url="$(connect_base_url "$board")"
    for _ in $(seq 1 60); do
        curl -fsS -o /dev/null "$url/_clockprobe.php" && break
        sleep 1
    done
    curl -fsS -o /dev/null "$url/_clockprobe.php" || die "board $(upper "$board") never came up at $url"
done

"$REPO_ROOT/scripts/connect-restore.sh"

log "Garrison Connect boards ready:"
echo "    Board A    ${BASE_URL}  (https://garrison-a.test inside the network)"
for board in $CONNECT_BOARDS; do
    echo "    Board $(upper "$board")    $(connect_base_url "$board")  (https://garrison-${board}.test)  Admin CP: ${board}_admin / ${ADMIN_PASS}"
done
