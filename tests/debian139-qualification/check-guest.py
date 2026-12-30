import hashlib
import html.parser
import http.cookiejar
import json
import os
from pathlib import Path
import socket
import stat
import sys
import ssl
import subprocess
import urllib.error
import urllib.parse
import urllib.request

root = Path('/root/openweb-install')
version = (Path('/var/www/fusionpbx') / 'VERSION').read_text().strip()
host = 'owpbx-qa-deb139r'
assert socket.gethostname() == host and version == '1.0.39'
assert Path('/run/systemd/container').read_text().strip() == 'systemd-nspawn'
assert [path.name for path in Path('/sys/class/net').iterdir()] == ['lo']
assert not subprocess.check_output(['ip', 'route'], text=True).strip()
hostname = (root/'isolated-host').read_text().strip()
base = 'https://' + hostname
package = root / 'openwebpbx-1.0.39-debian13-amd64'
manifest = json.loads((package / 'release-manifest.json').read_text())['files']
paths = {
    'web/VERSION': '/var/www/fusionpbx/VERSION',
    'web/app/pbx_setup/cleanup.php': '/var/www/fusionpbx/app/pbx_setup/cleanup.php',
    'web/app/pbx_setup/core.php': '/var/www/fusionpbx/app/pbx_setup/core.php',
    'web/app/pbx_updates/index.php': '/var/www/fusionpbx/app/pbx_updates/index.php',
    'web/app/pbx_updates/updates.js': '/var/www/fusionpbx/app/pbx_updates/updates.js',
    'web/app/pbx_setup/guided.php': '/var/www/fusionpbx/app/pbx_setup/guided.php',
    'web/app/pbx_setup/setup.js': '/var/www/fusionpbx/app/pbx_setup/setup.js',
    'web/resources/classes/pbx_core.php': '/var/www/fusionpbx/resources/classes/pbx_core.php',
    'web/resources/classes/pbx_paths.php': '/var/www/fusionpbx/resources/classes/pbx_paths.php',
    'web/resources/classes/pbx_setup.php': '/var/www/fusionpbx/resources/classes/pbx_setup.php',
    'web/resources/classes/pbx_updates.php': '/var/www/fusionpbx/resources/classes/pbx_updates.php',
    'web/resources/classes/pbx_v20_restore.php': '/var/www/fusionpbx/resources/classes/pbx_v20_restore.php',
    'web/resources/classes/threecx_backup.php': '/var/www/fusionpbx/resources/classes/threecx_backup.php',
    'web/resources/classes/threecx_v20.php': '/var/www/fusionpbx/resources/classes/threecx_v20.php',
    'web/resources/classes/pbx_phone_migration.php': '/var/www/fusionpbx/resources/classes/pbx_phone_migration.php',
    'server/OpenWebPbx.Server.dll': '/opt/openwebpbx/service/OpenWebPbx.Server.dll',
    'updater/OpenWebPbx.Updater.dll': '/opt/openwebpbx/updater/current/OpenWebPbx.Updater.dll',
}
paths['backups.py'] = '/opt/openwebpbx/tools/backups.py'
paths['protection.py'] = '/opt/openwebpbx/tools/protection.py'
paths['web/app/pbx_greetings/index.php'] = '/var/www/fusionpbx/app/pbx_greetings/index.php'
paths['web/app/pbx_greetings/resources/install.sql'] = '/var/www/fusionpbx/app/pbx_greetings/resources/install.sql'
paths['web/app/pbx_greetings/media.php'] = '/var/www/fusionpbx/app/pbx_greetings/media.php'
paths['web/app/pbx_setup/edit.php'] = '/var/www/fusionpbx/app/pbx_setup/edit.php'
paths['web/resources/classes/pbx_greetings.php'] = '/var/www/fusionpbx/resources/classes/pbx_greetings.php'
for member in (
    'web/app/pbx_api_docs/reference.json', 'web/app/pbx_api_keys/index.php',
    'web/app/pbx_reseller/resources/team_admin.sql', 'web/resources/classes/pbx_team_admin.php',
    'web/resources/classes/pbx_reseller_api.php',
):
    paths[member] = '/var/www/fusionpbx/' + member.removeprefix('web/')
for leaf in ['app/pbx_setup/admin.js','app/pbx_setup/index.php','app/pbx_setup/extension-call-log.php','app/pbx_staff/index.php','resources/classes/pbx_call_outcome.php','resources/classes/pbx_call_records.php','resources/classes/pbx_admin.php','app/pbx_commerce/resources/install.sql','app/pbx_vc_recordings/resources/install.sql','resources/classes/pbx_access_keys.php']:
    paths['web/'+leaf]='/var/www/fusionpbx/'+leaf
for leaf in ['app/pbx_setup/resources/user-minutes.sql','app/pbx_setup/user-minutes.php','resources/classes/pbx_user_minutes.php','app/email_queue/resources/classes/email_queue_service.php','resources/classes/pbx_api_version.php']:
    paths['web/'+leaf]='/var/www/fusionpbx/'+leaf
for leaf in ['pbx_setup/index.lua','pbx_setup/hosted_outbound.lua','pbx_setup/hosted_outbound_hooks.lua','pbx_setup/jobs.lua','pbx_greetings/call.lua']:
    paths['web/app/pbx_setup/resources/switch/scripts/app/'+leaf]='/usr/share/freeswitch/scripts/app/'+leaf
for leaf in ['ADMIN_VERSION','app/pbx_setup/user-wizard.php','app/pbx_setup/user-wizard.js','app/pbx_setup/user-wizard.css',
             'resources/classes/pbx_user_wizard.php','resources/classes/pbx_porta_primary.php','resources/classes/pbx_did_schedule.php',
             'app/pbx_setup/did-wizard.php','app/pbx_setup/did-wizard.js','app/pbx_api_docs/index.php','app/pbx_api_docs/changelog.json']:
    paths['web/'+leaf]='/var/www/fusionpbx/'+leaf
paths['web/app/pbx_setup/resources/switch/scripts/app/pbx_setup/did_schedule.lua']='/usr/share/freeswitch/scripts/app/pbx_setup/did_schedule.lua'
for leaf in [
    'app/pbx_setup/resources/phone_health.sql','app/pbx_setup/trunk-diagnostics-panel.php',
    'app/pbx_setup/trunk-diagnostics.css','app/pbx_setup/trunk-diagnostics.js','app/pbx_setup/trunk-diagnostics.php',
    'app/pbx_updates/resources/install.sql','resources/classes/pbx_provider_health_evidence.php',
    'resources/classes/pbx_staff_access.php','resources/classes/pbx_trunk_diagnostics.php','resources/classes/pbx_trunk_readiness.php',
]:
    paths['web/'+leaf]='/var/www/fusionpbx/'+leaf
assert len(manifest)==12436
for member, deployed in paths.items():
    with Path(deployed).open('rb') as stream:
        assert hashlib.file_digest(stream, 'sha256').hexdigest() == manifest[member], member

voices = package / 'voices/1.0.2/pack.json'
sounds = Path('/usr/share/freeswitch/sounds')
voice_data = voices.read_bytes()
assert (sounds / 'openwebpbx/voice-pack.json').read_bytes() == voice_data
voice_files = json.loads(voice_data)['files']
assert len(voice_files) == 4915
for name, voice in voice_files.items():
    asset = sounds / name
    assert asset.is_file() and not asset.is_symlink(), name
    with asset.open('rb') as stream:
        assert hashlib.file_digest(stream, 'sha256').hexdigest() == voice['sha256'], name

php_upload_temp = Path('/var/lib/openwebpbx/php-upload-tmp')
upload_status = php_upload_temp.lstat()
assert stat.S_ISDIR(upload_status.st_mode) and stat.S_IMODE(upload_status.st_mode) == 0o700 and (upload_status.st_uid, upload_status.st_gid) == (33, 33)
upload_fs = subprocess.check_output(['findmnt', '-n', '-o', 'FSTYPE', '-T', str(php_upload_temp)], text=True).strip()
assert upload_fs in ('overlay', 'ext4', 'xfs'), upload_fs
phpinfo = subprocess.check_output(['php-fpm8.4', '-i'], text=True, stderr=subprocess.DEVNULL)
assert f'upload_tmp_dir => {php_upload_temp} => {php_upload_temp}' in phpinfo

original_lookup = socket.getaddrinfo
def lookup(address, *args, **kwargs):
    if address != hostname:
        raise ValueError('Only the isolated HTTPS installation is allowed.')
    return original_lookup('127.0.0.1', *args, **kwargs)
socket.getaddrinfo = lookup

class Form(html.parser.HTMLParser):
    def __init__(self):
        super().__init__()
        self.forms = []
        self.fields = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'form':
            self.fields = {}
            self.forms.append(self.fields)
        if tag == 'input' and self.fields is not None and attrs.get('name'):
            self.fields[attrs['name']] = attrs.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            self.fields = None

ssl_context = ssl.create_default_context(cafile='/etc/fusionpbx/local-test.crt')
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(jar), urllib.request.HTTPSHandler(context=ssl_context))
def visit(path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    with opener.open(base + path, data=body, timeout=20) as response:
        if urllib.parse.urlparse(response.url).hostname != hostname:
            raise RuntimeError('Unexpected redirect from the isolated guest.')
        return response.read().decode('utf-8', 'replace')
login = Form()
login.feed(visit('/login.php'))
credentials = json.loads((root / 'setup-secrets.json').read_text())
form = next(fields.copy() for fields in login.forms if 'username' in fields and 'password' in fields)
form['username'] = 'qa-admin@example.invalid'
form['password'] = credentials['AdminPassword']
class CaptureLoginRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, target):
        return None

login_opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(jar), urllib.request.HTTPSHandler(context=ssl_context), CaptureLoginRedirect())
try:
    response = login_opener.open(base+'/login.php', urllib.parse.urlencode(form).encode(), timeout=30)
except urllib.error.HTTPError as response:
    assert response.code in (301,302,303), f'Login POST HTTP {response.code}'
    destination = urllib.parse.urljoin(base,response.headers['Location'])
    assert urllib.parse.urlparse(destination).hostname == hostname
    print('Authenticated redirect path '+urllib.parse.urlparse(destination).path, file=sys.stderr)
else:
    raise RuntimeError(f'Login POST did not redirect (HTTP {response.status}).')
try:
    page = visit('/app/pbx_updates/')
except urllib.error.HTTPError as e:
    body = e.read(4096).decode('utf-8', 'replace')
    reasons = ['Access denied.', 'Open this setup page using the secure HTTPS address.', 'Create or open a PBX service from Tenant Services to use this application.', 'This tenant account or PBX service is unavailable.']
    matches = [reason for reason in reasons if reason in body]
    raise RuntimeError(f'Updates HTTP {e.code} at {urllib.parse.urlparse(e.url).path}; known reason {matches}') from None
assert 'Software Updates' in page and '1.0.39' in page and 'Update Now' in page
assert 'Install automatically' in page
status = json.loads(visit('/app/pbx_updates/status.php'))
assert status['installed_version'] == '1.0.39'

sql = """select exists(select 1 from information_schema.columns where table_schema='public' and table_name='v_pbx_greetings' and column_name='voice_key' and column_default like '%keoma%'),
    not exists(select 1 from pg_constraint where conname in ('v_pbx_greetings_script_check','v_pbx_cmb_scripts_script_text_check'))"""
schema = subprocess.check_output(['runuser','-u','postgres','--','psql','-XAtd','fusionpbx','-c',sql],text=True).strip()
assert schema == 't|t', 'Narrator migration missing after full installation'

team_schema = subprocess.check_output([
    'runuser','-u','postgres','--','psql','-XAtd','fusionpbx','-c',
    "select to_regclass('v_pbx_team_admin_orders') is not null, "
    "exists(select 1 from information_schema.columns where table_name='v_pbx_resource_plans' and column_name='team_tier')",
], text=True).strip()
assert team_schema == 't|t', 'Team Admin migration missing after full installation'

tables=['v_pbx_phone_health_provider_failures','v_pbx_porta_primary','v_pbx_porta_numbers','v_pbx_user_minutes','v_pbx_user_minute_alerts','v_pbx_user_minute_balance','v_pbx_call_history','v_xml_cdr','v_pbx_hotel_rooms','v_pbx_vc_recording_settings','v_pbx_commerce_channels','v_pbx_commerce_vault']
for t in tables:
    assert subprocess.check_output(['runuser','-u','postgres','--','psql','-XAtd','fusionpbx','-c',"select to_regclass('public."+t+"') is not null"],text=True).strip()=='t',t
assert Path('/etc/cron.d/openwebpbx-vc-recordings').read_bytes()==(package/'openwebpbx-vc-recordings.cron').read_bytes()
subprocess.run(['systemctl','is-active','--quiet','cron'],check=True)
initialized=subprocess.check_output(['runuser','-u','postgres','--','psql','-XAtd','fusionpbx','-c','select exists(select 1 from v_pbx_tenants),exists(select 1 from v_pbx_services),exists(select 1 from v_pbx_restore)'],text=True).strip()
assert initialized=='t|t|t','Default services not initialized'
for unit in ['openwebpbx','freeswitch','openwebpbx-updater','nginx','php8.4-fpm','postgresql']:
    subprocess.run(['systemctl','is-active','--quiet',unit],check=True)
web = Path('/var/www/fusionpbx')
assert (web/'ADMIN_VERSION').read_text().strip()=='1.0.24'
assert "VERSION = '2.8.0'" in (web/'resources/classes/pbx_api_version.php').read_text()
api=json.loads((web/'app/pbx_api_docs/reference.json').read_text())
assert api['info']['version']=='2.8.0'
assert set(api['paths']['/pbx/{domain_uuid}/user-wizard'])=={'get','post'}
assert 'data-user-wizard' in (web/'app/pbx_setup/user-wizard.php').read_text()
assert not Path('/etc/fusionpbx/openweb-porta.json').exists()
subprocess.run(['php','-l',web/'resources/classes/pbx_user_wizard.php'],check=True,stdout=subprocess.DEVNULL)
versioned_schema = subprocess.check_output([
    'runuser','-u','postgres','--','psql','-XAtd','fusionpbx','-c',
    "select exists(select 1 from pg_constraint where conrelid='v_pbx_user_minutes'::regclass "
    "and conname='openweb_user_minutes_pool_v2' and pg_get_constraintdef(oid) like '%combined%'),"
    "exists(select 1 from information_schema.columns where table_schema='public' "
    "and table_name='v_pbx_phone_health_provider_failures' and column_name='registration_events' "
    "and data_type='jsonb' and is_nullable='NO')",
], text=True).strip()
assert versioned_schema=='t|t'
assert len(api['paths'])==148
for schema_name in ('UserSave','ExtensionMinutes'):
    assert 'combined_minutes' in api['components']['schemas'][schema_name]['properties']
anonymous = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=ssl_context), CaptureLoginRedirect())
for suffix in ('', '?format=openapi'):
    with anonymous.open(base + '/api-docs' + suffix,timeout=30) as result:
        assert result.status == 200 and 'Set-Cookie' not in result.headers
        body = result.read().decode()
        if suffix:
            document=json.loads(body)
            assert document['info']['version']=='2.8.0' and document['paths']==api['paths']
            assert document['components']==api['components']
        else:
            assert '2.8.0' in body and 'combined_minutes' in body
print(json.dumps({
    'admin_version':(web/'ADMIN_VERSION').read_text().strip(),
    'combined_minutes_constraint':True,
    'provider_registration_events_schema':True,
    'anonymous_api_docs_https':True,
    'tenant_api_paths':len(api['paths']),
    'manifest_files':len(manifest),
    'ordinary_managed_birth':True,
    'default_tenant_service_ready': True,
    'additional_schemas_verified':tables,
    'recording_cron_verified':True,
    'team_admin_schema_installed': True,
    'candidate_version': version,
    'exact_app_and_native_installed_hash_matches': len(paths),
    'ordinary_generated_instance_admin_login_via_local_trusted_tls': True,
    'software_updates_instance_controls_visible': True,
    'software_updates_installed_version': status['installed_version'],
    'private_www_data_php_fpm_upload_directory': True,
    'php_fpm_upload_directory_filesystem': upload_fs,
    'ready_for_managed_activation_state': True,
    'only_loopback_network': True,
    'greetings_schema_installed': True,
    'voice_file_sha256_matches': len(voice_files),
    'installed_voice_marker_exact': True,
    'isolated_systemd_nspawn': True,
    'api_version': api['info']['version'],
    'user_setup_wizard': True,
    'six_services_active': True,
    'archive_sha256': (root/'.expected-source.private').read_text().strip(),
}, indent=2))
