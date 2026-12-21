"""Exercise the Debian recovery code only inside pbx_user_minutes_lab.sh."""
import importlib.util
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import uuid

ROOT = Path(__file__).resolve().parents[1]


def main():
    if (not __debug__ or os.environ.get('OPENWEBPBX_ISOLATED_TEST') != '1'
            or {name for _, name in socket.if_nameindex()} != {'lo'}
            or os.environ.get('PGHOST') != '127.0.0.1' or os.environ.get('PGPORT') != '41822'
            or not os.environ.get('PGDATA', '').startswith('/tmp/openweb-minutes-pg-')):
        raise RuntimeError('Use the isolated minute test launcher.')
    spec = importlib.util.spec_from_file_location('backups', ROOT / 'packaging/debian/backups.py')
    b = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(b)
    b.WEB_VERSION = ROOT / 'VERSION'
    base = {'database.0.host': '127.0.0.1', 'database.0.port': '41822',
            'database.0.username': 'postgres', 'database.0.name': 'postgres'}
    assert b.query(base, 'SHOW data_directory') == os.environ['PGDATA']
    # Only databases freshly created by this fixture can be restoration targets.
    def fresh():
        name = 'minute_' + secrets.token_hex(8)
        subprocess.run(['createdb', '-h', '127.0.0.1', '-p', '41822', '-U', 'postgres', name], check=True)
        return base | {'database.0.name': name}

    src = fresh()
    domain, user = uuid.uuid4(), uuid.uuid4()
    b.query(src, f"""
        CREATE TABLE v_domains(domain_uuid uuid PRIMARY KEY,domain_enabled boolean DEFAULT true);
        CREATE TABLE v_pbx_tenants(tenant_uuid uuid PRIMARY KEY,enabled boolean);
        CREATE TABLE v_pbx_services(tenant_uuid uuid,domain_uuid uuid);
        CREATE TABLE v_email_queue(email_queue_uuid uuid PRIMARY KEY,domain_uuid uuid,hostname text,
            email_date timestamptz,email_from text,email_to text,email_subject text,email_body text,email_status text);
        CREATE TABLE v_extensions(extension_uuid uuid PRIMARY KEY);
        CREATE TABLE v_gateways(gateway_uuid uuid PRIMARY KEY);
        CREATE TABLE v_pbx_restore(domain_uuid uuid PRIMARY KEY, config jsonb);
        INSERT INTO v_domains VALUES ('{domain}');
        INSERT INTO v_extensions VALUES ('{user}');
        INSERT INTO v_pbx_restore VALUES ('{domain}', jsonb_build_object(
            'timezone','Africa/Johannesburg','users',jsonb_build_object('9101',
                jsonb_build_object('enabled',true,'extension_uuid','{user}','email','minutes@sample.invalid'))));
    """)
    # The encrypted backup requires a volume with 10 GiB of headroom.
    with tempfile.TemporaryDirectory(prefix='.minutes-recovery-', dir=ROOT) as directory:
        work = Path(directory)
        def recover(version):
            password = secrets.token_urlsafe(32)
            archive = work / (version + '.backup')
            b.create_archive(src, archive, password, roots={}, include_media=False, version=version)
            target = fresh()
            b.target_is_factory(target)
            with b.verify_archive(archive, password) as (files, manifest):
                assert manifest['version'] == version
                b.restore_database(target, files / 'database.dump', work)
            b.reconcile_hotel_and_phone_health_schema(target)
            return target

        legacy = recover('1.0.35')
        assert b.query(legacy, "SELECT config->'users'->'9101' ?| array['national_minutes','international_minutes'] FROM v_pbx_restore") == 'f'
        assert b.query(legacy, 'SELECT count(*) FROM v_pbx_user_minute_balance') == '0'
        b.reconcile_hotel_and_phone_health_schema(src)
        b.query(src, """UPDATE v_pbx_restore SET config=jsonb_set(
            jsonb_set(config,'{users,9101,national_minutes}','1'),'{users,9101,international_minutes}','2')""")
        def reserve(db, pool, lease, leg):
            return b.query(db, f"""SELECT decision,allowed_seconds FROM openweb_user_minutes_reserve(
                '{domain}','{user}','9101','{pool}','{lease}','{leg}')""")
        for pool, seconds in [('national', 60), ('international', 120)]:
            lease, leg = uuid.uuid4(), uuid.uuid4()
            assert reserve(src, pool, lease, leg) == f'admitted|{seconds}'
            assert b.query(src, f"SELECT confirmed FROM openweb_user_minutes_answer('{domain}','{lease}','{leg}')") == 't'
            b.query(src, f"""UPDATE v_pbx_user_minutes SET reserved_at=now()-interval '126 seconds',
                answered_at=now()-interval '{seconds} seconds' WHERE lease_uuid='{lease}'""")
            assert b.query(src, f"SELECT openweb_user_minutes_finish('{domain}','{lease}','{leg}')") == 't'
        def enqueue(db):
            php = """
                require 'resources/functions.php';
                require 'resources/classes/pbx_user_minutes.php';
                $pdo = new PDO('pgsql:host=127.0.0.1;port=41822;dbname='.$argv[1],'postgres');
                echo pbx_user_minutes::queueAlerts($pdo);
            """
            return subprocess.check_output(['php', '-r', php, db['database.0.name']], cwd=ROOT, text=True)

        assert enqueue(src) == '6'
        b.query(src, "UPDATE v_email_queue SET email_status='sent'")
        current = recover('1.0.36')
        b.reconcile_hotel_and_phone_health_schema(current)
        assert enqueue(current) == '0'
        for t in ['v_pbx_restore','v_pbx_user_minutes','v_pbx_user_minute_alerts','v_email_queue']:
            query = f'SELECT to_jsonb(r) FROM {t} r ORDER BY 1'
            assert b.query(src, query) == b.query(current, query)
        assert b.query(current, 'SELECT count(*),count(DISTINCT queue_uuid) FROM v_pbx_user_minute_alerts') == '6|6'
        for pool in ['international', 'national']:
            assert reserve(current, pool, uuid.uuid4(), uuid.uuid4()) == 'exhausted|0'
        print('PASS Debian encrypted PostgreSQL recovery of legacy unlimited users, both exhausted balances and six original notification IDs.')
        check_parallel_alerts(b, legacy, enqueue)


def check_parallel_alerts(b, db, enqueue):
    """Two PBXs reuse the same 40 numbers. Force mail and completion to race."""
    from concurrent.futures import ThreadPoolExecutor

    b.query(db, """
        CREATE TABLE fixture_mail_accounts AS
          SELECT domain_uuid, gen_random_uuid() AS extension_uuid, n::text AS number,
                 domain_uuid::text||'-'||n||'@test.invalid' AS email
            FROM (SELECT gen_random_uuid() AS domain_uuid FROM generate_series(1,2)) d
            CROSS JOIN generate_series(2001,2040) n;
        INSERT INTO v_domains(domain_uuid) SELECT DISTINCT domain_uuid FROM fixture_mail_accounts;
        INSERT INTO v_pbx_restore
          SELECT domain_uuid, jsonb_build_object('timezone','Africa/Johannesburg','users',
            jsonb_object_agg(number,jsonb_build_object('extension_uuid',extension_uuid,
              'number',number,'enabled',true,'email',email,'international_minutes',1,'national_minutes',1)))
            FROM fixture_mail_accounts GROUP BY domain_uuid;
        INSERT INTO v_pbx_user_minutes(domain_uuid,extension_uuid,pool,period_start,owner_number,
          lease_uuid,leg_uuid,limit_minutes,reserved_seconds,reserved_at,answered_at)
          SELECT domain_uuid,extension_uuid,pool,openweb_user_minutes_period('Africa/Johannesburg'),
                 number,gen_random_uuid(),gen_random_uuid(),1,60,now()-interval '70 seconds',now()-interval '65 seconds'
            FROM fixture_mail_accounts CROSS JOIN (VALUES('national'),('international')) categories(pool);
    """)
    def finish(pool):
        assert pool in ('national', 'international')
        sql = f"""SELECT count(*) FILTER (WHERE openweb_user_minutes_finish(domain_uuid,lease_uuid,leg_uuid))
                    FROM (SELECT * FROM v_pbx_user_minutes WHERE pool='{pool}'
                           ORDER BY domain_uuid,extension_uuid,pool,period_start) m"""
        assert b.query(db, sql) == '80'

    with ThreadPoolExecutor(max_workers=5) as workers:
        finishes = [workers.submit(finish, p) for p in ('national', 'international')]
        batches = [workers.submit(enqueue, db) for _ in range(3)]
        for job in finishes:
            job.result()
        counts = [int(job.result()) for job in batches]
        for _ in range(3):
            counts.extend(map(int, workers.map(enqueue, [db] * 3)))
    assert all(0 <= count <= 100 for count in counts)
    assert sum(counts) == 480 and enqueue(db) == '0'
    assert b.query(db, """SELECT count(*),count(DISTINCT a.queue_uuid),count(DISTINCT q.email_to),
              count(*) FILTER (WHERE q.email_to=f.email AND q.domain_uuid=f.domain_uuid
                  AND q.email_subject='OpenWeb PBX · '||a.threshold||'% of your '||
                      CASE a.pool WHEN 'national' THEN 'National All Network Calling Minutes'
                                  ELSE 'International Calling Minutes' END||' used'),
              (SELECT count(*) FROM v_email_queue)
          FROM v_pbx_user_minute_alerts a
          JOIN v_email_queue q ON a.queue_uuid=q.email_queue_uuid
          JOIN fixture_mail_accounts f ON a.domain_uuid=f.domain_uuid AND a.extension_uuid=f.extension_uuid
          """) == '480|480|80|480|480'
    print('PASS two PBXs, 40 shared extension numbers, concurrent debit and mail, 480 distinct correctly scoped alerts and zero duplicates.')


if __name__ == '__main__':
    main()
