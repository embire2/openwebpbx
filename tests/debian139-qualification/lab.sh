#!/usr/bin/env bash
# Hosted disposable runner only. No customer data or production credentials.
set -euo pipefail
umask 077
. /etc/os-release
[[ "$ID" == ubuntu && "$VERSION_ID" == 24.04 && "$EUID" == 0 && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" ]]
fixture=$(dirname "$(realpath "$0")")
lab=$(realpath "$2")
[[ "$lab" == /home/runner/work/_temp/debian-139-qualification ]]
digest=$3
[[ "$digest" == 14169172f9f2a9cc9a701382cd06f5c1487489d517305c6d723485540d733b80 ]]
cd "$lab"
name=openwebpbx-1.0.39-debian13-amd64
archive="$name.tar.gz"
echo "$digest  $archive" | sha256sum --check
guest="$lab/debian"
host=owpbx-qa-deb139r
unit="$host-guest.service"
case "$1" in
prepare)
    [[ ! -e "$guest" && $(df --output=avail -k . | tail -1) -gt 6200000 ]]
    mkdir -m 0755 "$guest"
    tar -xOf "$archive" "$name/engine-dependencies.txt" > engine-dependencies.txt
    # A stock userspace prepares apt's signed dependency closure. No PBX
    # configuration or application files are present during network access.
    docker run -i --name pbx-base-139 --pull always \
      --mount "type=bind,source=$lab/engine-dependencies.txt,target=/root/engine-dependencies.txt,readonly" \
      debian:13 bash -s < "$fixture/offline-cache.sh" > "$lab/cache.log" || {
        echo 'Debian dependency preparation failed'
        exit 1
    }
    docker export pbx-base-139 | tar --numeric-owner --same-permissions -xf - -C "$guest"
    [[ -x "$guest/sbin/init" && -s "$guest/var/cache/openweb-lab-apt/Packages" ]]
    # Docker supplies /etc/hostname as a bind mount. Its exported image can
    # have an empty placeholder even after an in-container hostname write.
    printf '%s\n' "$host" > "$guest/etc/hostname"
    echo "127.0.0.1 localhost $host" > "$guest/etc/hosts"
    echo '::1 localhost' >> "$guest/etc/hosts"
    install -d -m 0700 "$guest/root/artifacts" "$guest/root/check"
    install -m 0600 "$archive" "$guest/root/artifacts/"
    install -m 0700 "$fixture/install-guest.sh" "$fixture/check-guest.py" "$guest/root/check/"
    echo 'Debian 13 base with offline dependency cache prepared.'
    ;;
install)
    [[ -x "$guest/sbin/init" && -f "$guest/root/artifacts/$archive" ]]
    [[ "$(systemctl show "$unit" -p MainPID --value)" == 0 ]]
    systemd-run --quiet --unit="$unit" --property=Type=exec --property=Delegate=yes \
        --property=KillMode=mixed --property=RuntimeMaxSec=5100 --property=TasksMax=1200 \
        --property=StandardOutput="append:$lab/nspawn.log" --property=StandardError="append:$lab/nspawn.log" \
        /usr/bin/systemd-nspawn --settings=no --directory="$guest" --hostname="$host" --machine="$host" \
        --boot --private-network --resolv-conf=off --link-journal=no --console=pipe --register=no --keep-unit
    guest_leader() {
        local main pid
        main=$(systemctl show "$unit" -p MainPID --value)
        [[ "$main" =~ ^[0-9]+$ && "$main" -gt 1 ]] || return 1
        for pid in $(ps --ppid "$main" -o pid=); do
            [[ -r /proc/$pid/ns/net && "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ]] || continue
            [[ /proc/$pid/root/root/check/install-guest.sh -ef "$guest/root/check/install-guest.sh" ]] || continue
            [[ "$(cat /proc/$pid/root/etc/hostname)" == "$host" ]] || continue
            printf '%s\n' "$pid"
            return 0
        done
        return 1
    }
    in_guest() {
        local leader
        leader=$(guest_leader) || return 1
        nsenter --target "$leader" --mount --uts --ipc --net --pid --root --wd -- "$@"
    }
    for i in {1..90}; do
        if in_guest /usr/bin/test -S /run/systemd/private 2>/dev/null; then break; fi
        sleep 1
    done
    if ! in_guest /usr/bin/test -S /run/systemd/private; then
        systemctl show "$unit" -p ActiveState,SubState,Result,ExecMainStatus
        main=$(systemctl show "$unit" -p MainPID --value)
        for pid in $(ps --ppid "$main" -o pid=); do
            test /proc/"$pid"/root/root/check/install-guest.sh -ef "$guest/root/check/install-guest.sh" && echo 'Matching runner file'
            [[ "$(cat /proc/$pid/root/etc/hostname)" == "$host" ]] && echo 'Matching hostname'
            [[ "$(readlink /proc/$pid/ns/net)" != "$(readlink /proc/self/ns/net)" ]] && echo 'Private network'
            test -S /proc/"$pid"/root/run/systemd/private && echo 'Systemd socket exists'
        done
        grep -Eo 'Failed to [a-zA-Z ]{1,80}|Operation not permitted|Permission denied' "$lab/nspawn.log" | tail -6 || true
        exit 1
    fi
    test "$(in_guest /usr/bin/hostname)" = "$host"
    in_guest /usr/sbin/ip link set lo up
    in_guest /usr/bin/systemctl start multi-user.target
    echo 'Guest booted. Starting fresh install with private network namespace.'
    if ! in_guest /bin/bash /root/check/install-guest.sh "$digest" > "$lab/installer.private.log" 2>&1; then
        # Keep generated passwords, setup URLs and all raw worker details private.
        grep -E '^QA stage [A-Za-z0-9 ._-]+$' "$lab/installer.private.log" | tail -1 || true
        grep -Eo '(File "[a-zA-Z0-9/._-]+\.py", line [0-9]+|E: (Failed to fetch|Unable to fetch|Package|Could not|Unable to locate)|No such file or directory|Permission denied|[a-zA-Z0-9@._-]+\.service failed|[A-Za-z]+Error|[A-Za-z]+Exception|E: Unable to locate package [a-zA-Z0-9.-]+)' "$lab/installer.private.log" | tail -6 || true
        exit 1
    fi
    echo 'Installer completed. Checking verified HTTPS, sign-in, schema, services, API and files.'
    if ! in_guest /usr/bin/python3 -B /root/check/check-guest.py > "$lab/result.json" 2> "$lab/check.private.log"; then
        grep -Eo '(check-guest.py", line [0-9]+|[A-Za-z]+Error|[A-Za-z]+Exception)' "$lab/check.private.log" | tail -6 || true
        exit 1
    fi
    jq -e '.voice_file_sha256_matches==4915 and .candidate_version=="1.0.39" and .api_version=="2.8.0" and .user_setup_wizard==true and .anonymous_api_docs_https and .combined_minutes_constraint and .provider_registration_events_schema and .six_services_active' "$lab/result.json"
    cat "$lab/result.json"
    in_guest /usr/bin/systemctl poweroff --no-block
    for i in {1..120}; do
        if [[ "$(systemctl show "$unit" -p MainPID --value)" == 0 ]]; then
            [[ "$(systemctl show "$unit" -p Result --value)" == success ]]
            echo 'Exact fresh 1.0.39 installation passed. Guest shut down cleanly.'
            exit 0
        fi
        sleep 1
    done
    exit 1
    ;;
*) exit 2 ;;
esac
