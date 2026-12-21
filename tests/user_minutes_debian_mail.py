"""Check six real messages using only an isolated, disposable Debian installer guest.

Run AFTER the clean installation checks on the unregistered lab instance.
The hostname, isolated network, explicit switch and clean data guard prevent
this fixture from changing a configured PBX. Dispose of the guest afterwards.
"""
from email.parser import BytesParser
from email.policy import default
import json
import os
from pathlib import Path
import socket
import socketserver
import subprocess
import sys
import threading
import time
import uuid

from smtp_transport_integration import SMTPFixture


def db(sql):
    return subprocess.run(
        ['runuser', '-u', 'postgres', '--', 'psql', '-XqAt', '-v', 'ON_ERROR_STOP=1',
         '-d', 'fusionpbx'], input=sql, cwd='/', text=True, capture_output=True,
        check=True, timeout=150,
    ).stdout.strip()


def disposable():
    if (sys.argv[1:] != ['--disposable-debian-install'] or os.getuid() != 0
            or socket.gethostname() != 'owpbx-qa-deb136r'
            or Path('/run/systemd/container').read_text().strip() != 'systemd-nspawn'
            or {p.name for p in Path('/sys/class/net').iterdir()} != {'lo'}
            or not Path('/etc/openwebpbx-installation/onboarding-required').is_file()
            or not Path('/root/openweb-install/.expected-source.private').is_file()
            or db("select (select count(*) from v_pbx_restore) = 1 and not exists(select from v_email_queue)"
                  " and not exists(select from v_gateways) and not exists(select from v_pbx_user_minutes)"
                  " and exists (select from v_pbx_restore where config->'users' ?& array['100','101']);") != 't'):
        raise RuntimeError('Use the isolated fresh Debian installer guest only.')


def deliver(server):
    domain, extension = uuid.uuid4(), uuid.uuid4()
    settings = dict(smtp_global='true', smtp_host='127.0.0.1', smtp_port=str(server.server_address[1]),
                    smtp_secure='none', smtp_auth='false', smtp_from='pbx@example.invalid',
                    smtp_from_name='Allowance test', smtp_reply_to='support@example.invalid',
                    smtp_ipv4_only='true', smtp_username='', smtp_password='')
    setup = 'BEGIN;'
    for name, value in settings.items():
        setup += f"""
            DELETE FROM v_default_settings WHERE default_setting_category='email'
              AND default_setting_subcategory='{name}';
            INSERT INTO v_default_settings (default_setting_uuid, default_setting_category,
              default_setting_subcategory, default_setting_name, default_setting_value, default_setting_enabled)
              VALUES (gen_random_uuid(), 'email', '{name}', 'text', '{value}', true);
        """
    user = dict(extension_uuid=str(extension), email='subscriber@example.invalid',
                enabled=True, number='9101', national_minutes=1, international_minutes=1)
    account = json.dumps(dict(timezone='Africa/Johannesburg', users={'9101': user}))
    setup += f"""
        INSERT INTO v_domains(domain_uuid,domain_name,domain_enabled)
            VALUES ('{domain}','voice-minutes.example.invalid',true);
        INSERT INTO v_pbx_restore(domain_uuid,source_version,config)
            VALUES ('{domain}','isolated-allowance-email','{account}'::jsonb);
    """
    for pool in ('national', 'international'):
        lease, leg = uuid.uuid4(), uuid.uuid4()
        setup += f"""
            SELECT decision FROM openweb_user_minutes_reserve(
               '{domain}','{extension}','9101','{pool}','{lease}','{leg}');
            SELECT confirmed FROM openweb_user_minutes_answer('{domain}','{lease}','{leg}');
            UPDATE v_pbx_user_minutes SET reserved_at=now()-interval '65 seconds',
              answered_at=now()-interval '60 seconds' WHERE domain_uuid='{domain}' AND lease_uuid='{lease}';
            SELECT openweb_user_minutes_finish('{domain}','{lease}','{leg}');
            SELECT openweb_user_minutes_finish('{domain}','{lease}','{leg}');
        """
    assert db(setup+'COMMIT;').splitlines() == ['admitted','t','t','f'] * 2
    # The installed service must pick up the receipts itself, with its real DB role.
    subprocess.run(['systemctl','restart','email_queue'],check=True,timeout=180)
    deadline=time.monotonic()+300
    query = f"""SELECT count(*), count(DISTINCT a.queue_uuid), count(*) FILTER (WHERE q.email_status='sent')
        FROM v_pbx_user_minute_alerts a LEFT JOIN v_email_queue q ON a.queue_uuid=q.email_queue_uuid
        WHERE a.domain_uuid='{domain}';"""
    while time.monotonic() < deadline:
        if len(server.deliveries) >= 6 and db(query) == '6|6|6':
            break
        time.sleep(2)
    else:
        raise AssertionError(f'Missing mail. Receipts, queued, sent {db(query)}, captured {len(server.deliveries)}')
    expected = {f'OpenWeb PBX · {level}% of your {category} used'
                for level in (80,95,100)
                for category in ('National All Network Calling Minutes','International Calling Minutes')}
    subjects = set()
    assert len(server.deliveries) == 6
    for _, raw in server.deliveries:
        mail=BytesParser(policy=default).parsebytes(raw)
        assert mail['To'].addresses[0].addr_spec == user['email']
        assert mail['From'].addresses[0].addr_spec == settings['smtp_from']
        assert mail['Reply-To'].addresses[0].addr_spec == settings['smtp_reply_to']
        subjects.add(' '.join(str(mail['Subject']).split()))
        assert '9101' in mail.get_body().get_content()
    assert subjects == expected
    assert len(server.envelopes) == 6 and set(server.envelopes) == {'MAIL FROM:<pbx@example.invalid>'}
    print(json.dumps(dict(guest='Debian 13', global_queue='email_queue.service',
                          recorded=6, sent=6, captured=6, duplicate_hangups_ignored=True,
                          recipients_verified=True, global_sender_verified=True,
                          thresholds=[80,95,100], pools=['national','international'], loopback_only=True)))


if __name__ == '__main__':
    disposable()
    with socketserver.ThreadingTCPServer(('127.0.0.1',0),SMTPFixture) as server:
        server.deliveries,server.envelopes,server.connections=[],[],[]
        server.record_lock=threading.Lock()
        server.daemon_threads=True
        thread=threading.Thread(target=server.serve_forever,daemon=True)
        thread.start()
        try:
            deliver(server)
        finally:
            server.shutdown()
            thread.join(timeout=5)
