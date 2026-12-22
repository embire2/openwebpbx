#!/bin/bash
# Run as root in a disposable Debian 13 lab. Only test the public documentation.
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ $# == 0 ]]; then
    exec env -i PATH=/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C \
        unshare --net --mount --propagation private bash tests/debian_api_docs_lab.sh isolated
fi
[[ "$1" == isolated && "$(ip -o link | wc -l)" == 1 && -e /sys/class/net/lo ]]
[[ $(readlink /proc/self/ns/mnt) != $(readlink /proc/1/ns/mnt) ]]
ip link set lo up
umask 077
lab=$(mktemp -d /tmp/pbx-api-docs-XXXXXXXX)
cleanup() {
    if [[ -n "$nginx_pid" ]]; then kill "$nginx_pid" 2>/dev/null || true; fi
    if [[ -n "$php_pid" ]]; then kill "$php_pid" 2>/dev/null || true; fi
    wait || true
    [[ "$lab" == /tmp/pbx-api-docs-* ]] && rm -rf -- "$lab"
}
nginx_pid= php_pid=
trap cleanup EXIT
mkdir -p "$lab/web/app" "$lab/web/resources/classes" "$lab/config"
cp -r app/pbx_api_docs "$lab/web/app/"
cp resources/classes/{config,pbx_paths}.php "$lab/web/resources/classes/"
# This fixture exercises nginx, FPM, the page and the contract without a PBX
# database. Check the full tenant guard separately on configured tenants.
cat >"$lab/web/resources/require.php" <<'PHP'
<?php
if (empty($no_session)) throw new RuntimeException('Expected public documentation.');
require __DIR__.'/classes/config.php';
require __DIR__.'/classes/pbx_paths.php';
PHP
printf '%s\n' 'openweb.public_host = pbx.example.test' 'openweb.public_url = https://pbx.example.test' >"$lab/config/config.conf"
chgrp -R www-data "$lab"
chmod -R g+rX "$lab"
mount --bind "$lab/config" /etc/fusionpbx
mount --bind "$lab/web" /var/www/fusionpbx
openssl req -x509 -newkey rsa:2048 -noenc -days 1 -subj /CN=pbx.example.test \
    -addext 'subjectAltName=DNS:pbx.example.test,DNS:tenant.example.test' \
    -keyout "$lab/tls.key" -out "$lab/tls.crt" 2>/dev/null
cat >"$lab/pool.conf" <<EOF
[global]
error_log=$lab/php.log
[docs]
user=www-data
group=www-data
listen=$lab/php.sock
listen.owner=www-data
pm=static
pm.max_children=1
EOF
cat >"$lab/nginx.conf" <<EOF
user www-data;
pid $lab/nginx.pid;
error_log $lab/error.log;
events {}
http {
 include /etc/nginx/mime.types;
 access_log off;
EOF
sed -e 's/@DOMAIN@/pbx.example.test/g' -e 's/@HOST@/tenant.example.test/g' \
    -e "s|@CERT@|$lab/tls.crt|g;s|@KEY@|$lab/tls.key|g" \
    -e "s|/run/php/php8.4-fpm.sock|$lab/php.sock|g" \
    -e 's|include fastcgi_params;|include /etc/nginx/fastcgi_params;|g' \
    packaging/debian/{nginx,tenant-domains-nginx}.conf >>"$lab/nginx.conf"
echo '}' >>"$lab/nginx.conf"
php-fpm8.4 -F -y "$lab/pool.conf" &
php_pid=$!
nginx -p "$lab" -c "$lab/nginx.conf" -g 'daemon off;' &
nginx_pid=$!
for i in {1..50}; do
    [[ -S "$lab/php.sock" && -s "$lab/nginx.pid" ]] && break
    sleep .1
done
for host in pbx.example.test tenant.example.test; do
    fetch() { curl -sSf --max-time 8 --cacert "$lab/tls.crt" --resolve "$host:443:127.0.0.1" "$@"; }
    fetch -D "$lab/headers" "https://$host/api-docs" >"$lab/page"
    ! grep -qi '^set-cookie:' "$lab/headers" || exit 1
    grep -q 'id="calling-minutes"' "$lab/page"
    fetch "https://$host/app/pbx_api_docs/docs.js" | cmp - app/pbx_api_docs/docs.js
    fetch "https://$host/app/pbx_api_docs/docs.css" | cmp - app/pbx_api_docs/docs.css
    for path in /api-docs /api-docs/; do
        fetch -L --max-redirs 1 "https://$host$path?format=openapi" >"$lab/schema"
        python3 - "$lab/schema" <<'PY'
import json,sys
actual=json.load(open(sys.argv[1]))
expected=json.load(open('app/pbx_api_docs/reference.json'))
assert actual.pop('servers')[0]['url']=='https://pbx.example.test/api/v2'
expected.pop('servers')
assert actual==expected
PY
    done
    echo "PASS $host HTTPS, documentation assets, stateless page and both OpenAPI paths"
done
