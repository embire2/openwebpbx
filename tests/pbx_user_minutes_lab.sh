#!/bin/bash
# Run only in a disposable Debian 13 environment. Production service managers,
# credentials and network connections are never used.
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
if [[ "$EUID" != 0 ]]; then
    echo "This test needs root to create a loopback-only network namespace." >&2
    exit 2
fi
if [[ $# == 0 || ( $# == 1 && ( "$1" == --media || "$1" == --recovery || "$1" == --clock || "$1" == --clock-early ) ) ]]; then
    exec env -i PATH=/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C \
        unshare --net -- bash tests/pbx_user_minutes_lab.sh isolated "$@"
fi
[[ "$1" == isolated && "$(ip -o link | wc -l)" == 1 && -e /sys/class/net/lo ]]
ip link set lo up
export PATH="$(pg_config --bindir):$PATH"
export OPENWEBPBX_ISOLATED_TEST=1 PYTHONDONTWRITEBYTECODE=1
PGDATA=$(mktemp -d /tmp/openweb-minutes-pg-XXXXXXXX)
export PGDATA
cleanup() {
    if [[ -s "$PGDATA/postmaster.pid" ]]; then
        runuser -u postgres -- pg_ctl -m immediate -w stop >/dev/null
    fi
    [[ "$PGDATA" == /tmp/openweb-minutes-pg-* ]] && rm -rf -- "$PGDATA"
}
trap cleanup EXIT
chown postgres:postgres "$PGDATA"
runuser -u postgres -- initdb -A trust -E UTF8 --no-locale --no-sync >/dev/null
export PGHOST=127.0.0.1 PGPORT=41822 PGDATABASE=postgres PGUSER=postgres
export OPENWEBPBX_TEST_PG_DSN="pgsql:host=$PGHOST;port=$PGPORT;dbname=postgres"
runuser -u postgres -- pg_ctl -o "-F -p $PGPORT -h $PGHOST -k $PGDATA" -l "$PGDATA/log" -w start >/dev/null
if [[ "${2:-}" == --recovery ]]; then
    python3 tests/pbx_user_minutes_recovery.py
    exit
fi
if [[ "${2:-}" == --clock || "${2:-}" == --clock-early ]]; then
    OPENWEBPBX_MINUTES_CLOCK_TEST="$2" python3 tests/pbx_user_minutes_media.py
    exit
fi
if [[ "${2:-}" == --media ]]; then
    python3 tests/pbx_user_minutes_media.py
    exit
fi
lua tests/pbx_route_runtime.lua
lua tests/pbx_hosted_outbound.lua
psql -Xq -v ON_ERROR_STOP=1 -f tests/pbx_hosted_outbound.sql
psql -Xq -v ON_ERROR_STOP=1 -f tests/pbx_combined_minutes.sql
php tests/pbx_internal_after_hours.php "$OPENWEBPBX_TEST_PG_DSN"
php tests/pbx_extension_settings.php
php tests/pbx_user_minutes.php
python3 tests/pbx_user_minutes_native.py
