#!/usr/bin/env bash
# Run inside a disposable stock Debian container before any PBX payload enters.
set -euo pipefail
. /etc/os-release
[[ "$ID" == debian && "$VERSION_ID" == 13 && "$(dpkg --print-architecture)" == amd64 ]]
export DEBIAN_FRONTEND=noninteractive
apt-get -o Acquire::Retries=3 update
apt-get -o Acquire::Retries=3 install -y --no-install-recommends systemd-sysv dbus iproute2 procps python3 apt-utils ca-certificates
mapfile -t engine_packages < /root/engine-dependencies.txt
(( ${#engine_packages[@]} > 10 ))
for package in "${engine_packages[@]}"; do [[ "$package" =~ ^[a-z0-9][a-z0-9+.-]+$ ]]; done
cache=/var/cache/openweb-lab-apt
install -d -m 0755 "$cache/partial"
apt-get -o Acquire::Retries=3 -o Dir::Cache::archives="$cache" --download-only install -y cron nginx postgresql php8.4-fpm php8.4-cli php8.4-pgsql php8.4-sqlite3 php8.4-curl php8.4-mbstring php8.4-xml php8.4-zip php8.4-gd php8.4-intl php8.4-opcache ca-certificates curl zip openssl python3 python3-cryptography openssh-client sox certbot fail2ban libicu76 "${engine_packages[@]}"
cd "$cache"
apt-ftparchive packages . > Packages
grep -qx 'Package: postgresql' Packages
gzip -k Packages
mv /etc/apt/sources.list.d /root/online-sources
mkdir /etc/apt/sources.list.d
printf 'deb [trusted=yes] file:/var/cache/openweb-lab-apt ./\n' > /etc/apt/sources.list
if [[ -f /usr/sbin/policy-rc.d ]]; then mv /usr/sbin/policy-rc.d /root/container-policy-rc.d; fi
truncate -s 0 /etc/machine-id
printf '%s\n' owpbx-qa-deb137r > /etc/hostname
