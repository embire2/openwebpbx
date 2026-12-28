#!/bin/bash
set -euo pipefail
umask 022
. /etc/os-release
[[ "$ID" = debian && "$VERSION_ID" = 13 && "$(cat /run/systemd/container)" = systemd-nspawn ]]
[[ "$(ls -1 /sys/class/net)" = lo && -z "$(ip -4 route)" && -z "$(ip -6 route show default)" ]]
version=1.0.37
expected=$1
canonical=owpbx-qa-deb137r
configure_sha=1ad06be1d3ab975c82377024b18fe393e44183183a08d2788c38d2493e46ed35
[[ "$expected" =~ ^[a-f0-9]{64}$ ]]
test "$(hostname)" = "$canonical"
name="openwebpbx-$version-debian13-amd64"
archive="/root/artifacts/$name.tar.gz"
for path in /var/www/fusionpbx /etc/fusionpbx /etc/openwebpbx /opt/openwebpbx /etc/openwebpbx-installation /var/lib/openwebpbx; do
  [[ ! -e "$path" && ! -L "$path" ]]
done
test -s /var/cache/openweb-lab-apt/Packages
echo "QA stage check archive"
printf 'Fresh Debian 13 guest, zero prior PBX paths, loopback network only.\n'
printf '%s  %s\n' "$expected" "$archive" | sha256sum --check
if test -d /root/openweb-install; then
  test "$(cat /root/openweb-install/.expected-source.private)" = "$expected"
else
  test ! -e /root/openweb-install
  install -d -m 0700 /root/openweb-install
  tar -xzf "$archive" -C /root/openweb-install --numeric-owner
  printf '%s\n' "$expected" > /root/openweb-install/.expected-source.private
fi
cd "/root/openweb-install/$name"
if test "$version" = 1.0.37; then
  echo "QA stage preflight"
  ./install.sh --help
  ./install.sh --check
  [[ "$configure_sha" =~ ^[a-f0-9]{64}$ ]]
  printf '%s  %s\n' "$configure_sha" configure.py | sha256sum --check
fi
for path in /var/www/fusionpbx /etc/fusionpbx /etc/openwebpbx /opt/openwebpbx /etc/openwebpbx-installation /var/lib/openwebpbx; do
  [[ ! -e "$path" && ! -L "$path" ]]
done
python3 - <<'PY'
import json, os, secrets
file = '/root/openweb-install/setup-secrets.json'
fd = os.open(file, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, 'w') as handle:
    json.dump({'AdminPassword': secrets.token_urlsafe(36)}, handle)
PY
echo "QA stage install"
start=$(date +%s)
install_command=(./install.sh --bootstrap-registration --address 127.0.0.1 --email qa-admin@example.invalid --secrets-file /root/openweb-install/setup-secrets.json)
"${install_command[@]}"
echo "QA stage services"
runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d postgres -c 'checkpoint'
printf 'Fresh installer elapsed seconds %d\n' "$(($(date +%s) - start))"
test "$(cat /var/www/fusionpbx/VERSION)" = "$version"
test "$(readlink /opt/openwebpbx/updater/current)" = "slots/$version"
test -f /etc/openwebpbx-installation/onboarding-required
setuphost="$(openssl x509 -in /etc/fusionpbx/local-test.crt -noout -subject -nameopt RFC2253 |sed -n 's/^subject=CN=//p')"
[[ "$setuphost" =~ ^node-[0-9a-f]{32}\.openwebpbx\.com$ ]]
printf '%s' "$setuphost" > /root/openweb-install/isolated-host
echo "QA stage HTTPS"
curl --noproxy '*' -fsS --cacert /etc/fusionpbx/local-test.crt --resolve "$setuphost:443:127.0.0.1" "https://$setuphost/app/pbx_onboarding/" -o /root/openweb-install/onboarding-proof.html
curl --noproxy '*' -fsS http://127.0.0.1:8087/health > /root/openweb-install/core-health.json
python3 - "$version" <<'PY'
import json, pathlib, sys
v = sys.argv[1]
health = json.loads(pathlib.Path('/root/openweb-install/core-health.json').read_text())
assert health['version'] == v, health['version']
assert health['state'] == 'Registration required', health['state']
checks = {
    'application_version': v,
    'native_core_version': health['version'],
    'native_core_state': health['state'],
    'core_keeps_fresh_registration_gate': True,
    'trusted_local_https_onboarding': True,
}
pathlib.Path('/root/openweb-install/install.safe.json').write_text(json.dumps(checks, indent=2) + '\n')
print(json.dumps(checks))
PY
systemctl is-active openwebpbx freeswitch openwebpbx-updater nginx php8.4-fpm postgresql
printf 'Clean %s ready through its ordinary pre-activation path.\n' "$version"
