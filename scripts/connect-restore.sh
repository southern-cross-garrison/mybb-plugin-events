#!/usr/bin/env bash
# Put the Garrison Connect boards back to their starting state.
#
# Board A is restored by db-restore.sh like any run of the main suite; this gives it its
# Garrison Connect identity, then rebuilds boards B and C from the same snapshot and gives
# them theirs (scripts/provision-connect.php). Built from A's snapshot every time rather
# than kept as snapshots of their own, so a re-provisioned A can never leave them behind.
#
# Like db-restore.sh this wrecks any run in flight: gate it on the suite lock.
. "$(dirname "${BASH_SOURCE[0]}")/env.sh"

[ -f "$SNAPSHOT_FILE" ] || die "no snapshot at ${SNAPSHOT_FILE} - run scripts/bootstrap.sh"

dc exec -T -e CONNECT_BOARD=a web php /dev/stdin < "$REPO_ROOT/scripts/provision-connect.php" > /dev/null

for board in $CONNECT_BOARDS; do
    name="$(connect_db_name "$board")"
    dc exec -T db sh -c "exec mariadb -uroot -p\"$DB_ROOT_PASS\" -e 'DROP DATABASE IF EXISTS \`$name\`; CREATE DATABASE \`$name\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci'"
    dc exec -T db sh -c "exec mariadb -uroot -p\"$DB_ROOT_PASS\" '$name'" < "$SNAPSHOT_FILE"
    dc --profile connect exec -T -e CONNECT_BOARD="$board" -e CONNECT_BASE_URL="$(connect_base_url "$board")" \
        "web-$board" php /dev/stdin < "$REPO_ROOT/scripts/provision-connect.php" > /dev/null
done

log "Garrison Connect boards restored"
