"""Run the actual user and hosted carrier-leg hooks inside an isolated Debian network namespace.

The companion shell fixture starts its own empty PostgreSQL cluster. No existing
FreeSWITCH process, external SIP endpoint, tenant or mail server is used.
"""
from contextlib import contextmanager
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import uuid

from sip_trunk_live import Peer

ROOT = Path(__file__).resolve().parents[1]
DOMAIN = str(uuid.uuid4())
EXTENSION = str(uuid.uuid4())
GATEWAY = str(uuid.uuid4())


def sql(text):
    return subprocess.run(['psql', '-XAtq', '-v', 'ON_ERROR_STOP=1'], input=text, capture_output=True,
                          text=True, check=True, timeout=10).stdout.strip()


@contextmanager
def isolated_switch(prepare=None):
    password = secrets.token_hex(18)
    with tempfile.TemporaryDirectory(prefix='openweb-minutes-switch-') as folder:
        base = Path(folder)
        for name in ('conf', 'scripts', 'log', 'db', 'run', 'temp', 'certs', 'cache', 'storage'):
            (base/name).mkdir()
        scripts = base/'scripts'
        ordinary = ROOT/'app/switch/resources/scripts/resources/functions'
        shutil.copytree(ordinary, scripts/'resources/functions')
        # Bypass the machine's config search. Only the synthetic DSN is available.
        (scripts/'resources/functions/config.lua').write_text(
            f"database={{system='pgsql://host=127.0.0.1 port={int(os.environ['PGPORT'])} dbname=postgres user=postgres'}}\n"
            f"scripts_dir='{scripts}'\n")
        source = ROOT/'app/pbx_setup/resources/switch/scripts/app/pbx_setup'
        adapter = scripts/'app/pbx_setup'
        adapter.mkdir(parents=True)
        for name in ('hosted_outbound.lua', 'hosted_outbound_hooks.lua'):
            shutil.copyfile(source/name, adapter/name)
        (base/'conf/freeswitch.xml').write_text(f'''<document type="freeswitch/xml">
<section name="configuration">
<configuration name="modules.conf"><modules>
<load module="mod_pgsql"/><load module="mod_commands"/><load module="mod_dptools"/>
<load module="mod_lua"/><load module="mod_sofia"/><load module="mod_event_socket"/>
</modules></configuration>
<configuration name="lua.conf"><settings>
<param name="script-directory" value="{scripts}/?.lua"/>
</settings></configuration>
<configuration name="event_socket.conf"><settings>
<param name="listen-ip" value="127.0.0.1"/><param name="listen-port" value="41823"/>
<param name="password" value="{password}"/>
</settings></configuration>
<configuration name="sofia.conf"><profiles><profile name="minute_test"><settings>
<param name="sip-ip" value="127.0.0.1"/><param name="rtp-ip" value="127.0.0.1"/>
<param name="sip-port" value="41824"/><param name="context" value="minute_test"/>
<param name="inbound-codec-prefs" value="PCMA"/><param name="outbound-codec-prefs" value="PCMA"/>
<param name="disable-register" value="true"/><param name="auth-calls" value="true"/>
</settings></profile></profiles></configuration>
</section>
<section name="dialplan"></section><section name="directory"></section>
</document>''')
        if prepare is not None:
            prepare(base, scripts)
        for file in (base, *base.rglob('*')):
            shutil.chown(file, 'nobody', 'nogroup')
        command = ['freeswitch','-nf','-nonat','-np','-nocal','-base',folder,'-mod','/usr/lib/freeswitch/mod']
        for name in ('conf', 'scripts', 'log', 'db', 'run', 'temp', 'certs', 'cache', 'storage'):
            command += ['-'+name,str(base/name)]
        env = {'HOME':folder,'PATH':'/usr/bin:/bin'}
        with (base/'test.log').open('wb') as log:
            switch = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
                                      cwd=folder, user='nobody', group='nogroup', extra_groups=[], env=env)

        def api(command, timeout=12):
            result = subprocess.run(['fs_cli','-H','127.0.0.1','-P','41823','-p',password,'-x',command],
                                    capture_output=True, text=True, timeout=timeout, cwd=folder, env=env)
            assert result.returncode == 0, 'Isolated FreeSWITCH control unavailable'
            return result.stdout.strip()
        try:
            for _ in range(150):
                if switch.poll() is not None:
                    raise RuntimeError('Synthetic switch exited')
                try:
                    with socket.create_connection(('127.0.0.1',41823),timeout=0.2):
                        break
                except OSError:
                    time.sleep(.1)
            for _ in range(40):
                if 'minute_test' in api('sofia status'):
                    break
                time.sleep(.1)
            else:
                raise RuntimeError('Local provider profile unavailable')
            yield scripts,api
        except BaseException:
            # Only the synthetic isolated engine ever writes this file.
            print((base/'test.log').read_text(errors='replace').replace(password,'[hidden]')[-3500:])
            raise
        finally:
            if switch.poll() is None:
                switch.terminate()
                try:
                    switch.wait(timeout=8)
                except subprocess.TimeoutExpired:
                    switch.kill()
                    switch.wait(timeout=5)


def main():
    if (os.environ.get('OPENWEBPBX_ISOLATED_TEST') != '1' or os.environ.get('PGHOST') != '127.0.0.1'
            or {name for _, name in socket.if_nameindex()} != {'lo'}):
        raise SystemExit('Run with the isolated loopback-only PostgreSQL fixture.')
    if sql('select current_setting(\'data_directory\')') != os.environ['PGDATA']:
        raise SystemExit('Unexpected database cluster.')
    config = {'timezone':'Africa/Johannesburg','users':{'1000':{
        'number':'1000','extension_uuid':EXTENSION,'enabled':True,'national_minutes':1,'international_minutes':2}}}
    sql(f"""create table v_domains(domain_uuid uuid primary key);
        create table v_pbx_restore(domain_uuid uuid primary key,config jsonb);
        create table v_gateways(domain_uuid uuid,gateway_uuid uuid,enabled boolean);
        insert into v_domains values('{DOMAIN}');
        insert into v_gateways values('{DOMAIN}','{GATEWAY}',true);
        insert into v_pbx_restore values('{DOMAIN}','{json.dumps(config)}');
        """)
    sql((ROOT/'app/pbx_setup/resources/user-minutes.sql').read_text())
    sql((ROOT/'app/pbx_hosted/resources/call-policy.sql').read_text())
    sql(f"""insert into v_pbx_user_minutes(domain_uuid,extension_uuid,owner_number,pool,period_start,limit_minutes,used_seconds)
        values ('{DOMAIN}','{EXTENSION}','1000','national',openweb_user_minutes_period('Africa/Johannesburg'),1,56);
        insert into v_pbx_hosted_call_plans(domain_uuid,seconds_limit,outbound_concurrent,porta_gateway_uuid,caller_id_number)
        values ('{DOMAIN}',12,1,'{GATEWAY}','+27871234567');""")
    provider = Peer(provider=True)
    try:
        with isolated_switch() as (scripts,api):
            def dial(hosted=False, *, shared=False, international=False, end_early=False):
                policy = 'combined_minutes=500' if shared else 'national_minutes=1,international_minutes=2'
                destination = '00442079460012' if international else '0821234567'
                canonical = '+442079460012' if international else '+27821234567'
                plan = f"{{gateway_uuid='{GATEWAY}'}}" if hosted else 'false'
                body = f"""
require 'resources.functions.config'
local db=require('resources.functions.database').new('system')
local policy=dofile(scripts_dir..'/app/pbx_setup/hosted_outbound.lua')
local api=freeswitch.API()
local payer={{number='1000',extension_uuid='{EXTENSION}',{policy}}}
local dial='[domain_uuid={DOMAIN},absolute_codec_string=PCMA,ignore_early_media=true]sofia/minute_test/{destination}@127.0.0.1:{provider.port}'
local contact,claim,cause=policy.prepare(db,api,'{DOMAIN}',{plan},'{canonical}',dial,nil,payer,'{destination}')
if not contact then stream:write(cause);db:release();return end
local call=freeswitch.Session(contact)
if call:ready() then call:execute('sleep','{1000 if end_early else 7500}') end
if call:ready() then call:hangup('NORMAL_CLEARING') end
stream:write(claim.leg)
db:release()
"""
                path = scripts/('call-'+uuid.uuid4().hex+'.lua')
                path.write_text(body)
                path.chmod(0o644)
                result = api('lua '+path.name)
                if result == 'CALL_REJECTED':
                    return result
                # hangupCause() can still hold the originate result while the
                # async hangup runs. Observe the kill of this exact carrier UUID.
                assert str(uuid.UUID(result))==result, result
                for _ in range(25):
                    if end_early and api('uuid_exists '+result)=='false':
                        return 'ENDED'
                    log = (scripts.parent/'test.log').read_text(errors='replace')
                    if 'uuid_kill('+result+' ALLOTTED_TIMEOUT)' in log and api('uuid_exists '+result)=='false':
                        return 'ALLOTTED_TIMEOUT'
                    time.sleep(.05)
                raise AssertionError('The native timer did not end this call')

            started = time.monotonic()
            outcome = dial()
            duration = time.monotonic()-started
            assert outcome == 'ALLOTTED_TIMEOUT' and 2.5 <= duration <= 6.5, (outcome,duration)
            time.sleep(.2)
            assert sql('select used_seconds from v_pbx_user_minutes') == '60'
            assert sql('select count(*) from v_pbx_user_minute_alerts') == '3'
            assert dial() == 'CALL_REJECTED' and len(provider.invites) == 1
            assert dial(True) == 'CALL_REJECTED' and len(provider.invites) == 1
            assert sql('select count(*) from v_pbx_hosted_outbound_leases where finished_at is null') == '0'
            sql('update v_pbx_user_minutes set used_seconds=0; update v_pbx_hosted_call_plans set seconds_limit=3')
            outcome = dial(True)
            assert outcome == 'ALLOTTED_TIMEOUT', outcome
            time.sleep(.2)
            assert sql('select sum(charged_seconds) from v_pbx_hosted_outbound_leases') == '3'
            assert 1 <= int(sql('select used_seconds from v_pbx_user_minutes')) <= 5
            assert len(provider.invites) == 2 and dial(True) == 'CALL_REJECTED' and len(provider.invites)==2
            # Seed the final six seconds of a Voice 500 allowance. A real domestic
            # leg uses part, then a real international leg hits the same timer.
            account = config['users']['1000']
            del account['national_minutes'], account['international_minutes']
            account['combined_minutes'] = 500
            sql(f"""update v_pbx_restore set config='{json.dumps(config)}' where domain_uuid='{DOMAIN}';
                insert into v_pbx_user_minutes(domain_uuid,extension_uuid,owner_number,pool,period_start,limit_minutes,used_seconds)
                values ('{DOMAIN}','{EXTENSION}','1000','combined',openweb_user_minutes_period('Africa/Johannesburg'),500,29994)""")
            def combined_debit():
                for _ in range(25):
                    used = sql("select used_seconds from v_pbx_user_minutes where pool='combined' and lease_uuid is null")
                    if used:
                        return int(used)
                    time.sleep(.05)
                raise AssertionError('Combined lease not released after hangup')
            assert dial(shared=True, end_early=True) == 'ENDED'
            assert 29995 <= combined_debit() < 30000
            assert dial(shared=True, international=True) == 'ALLOTTED_TIMEOUT'
            assert combined_debit() == 30000
            assert sql("select count(*) from v_pbx_user_minute_alerts where pool='combined'") == '3'
            assert dial(shared=True) == dial(shared=True, international=True) == 'CALL_REJECTED'
            assert len(provider.invites) == 4
            print('PASS real FreeSWITCH loopback carrier, hooks, hosted cap, combined national and international debit, cutoff and refused redial.')
    finally:
        provider.close()


if __name__ == '__main__':
    main()
