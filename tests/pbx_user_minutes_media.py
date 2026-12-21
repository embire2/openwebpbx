"""End-to-end calls and per-user accounting on a network-isolated native switch."""
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import time
import uuid

from pbx_user_minutes_native import sql, isolated_switch, ROOT, DOMAIN, EXTENSION, GATEWAY
from sip_trunk_live import headers, audio_check
from pbx_v20_restore_native import SourcePhone, decoded_tone_check

if (os.environ.get('OPENWEBPBX_ISOLATED_TEST') != '1' or os.environ.get('PGHOST') != '127.0.0.1'
    or {name for _,name in socket.if_nameindex()} != {'lo'}
    or sql("select current_setting('data_directory')") != os.environ.get('PGDATA')):
    raise SystemExit('Use bash tests/pbx_user_minutes_lab.sh --media on a disposable host.')
if Path('/etc/openwebpbx-installation/onboarding-required').exists():
    raise SystemExit('Run on a separate build host. The native registration gate must remain intact.')

# The endpoints use real loopback SIP, a synthetic directory and distinct RTP tones.
# No external carrier or emergency service is reachable in the new network namespace.
CLOCK_MODE = os.environ.get('OPENWEBPBX_MINUTES_CLOCK_TEST')
REALM='minutes.lab.invalid'
DEST=('127.0.0.1',41824)
BACKUP=str(uuid.uuid4())
DID=str(uuid.uuid4())

class Phone(SourcePhone):
    def __init__(self, number, tone, provider=False, first=False):
        self.codes={}
        super().__init__(dict(number=number,auth=number,password=secrets.token_hex(14),tone_hz=tone,
                              local_provider=provider,first_provider=first),REALM)

    def media(self, pt=0):
        result = super().media(pt)
        self.sending = result
        return result

    def send_invite_response(self, reply, request, peer):
        if reply.startswith(b'SIP/2.0 200') and ';tag=' not in request['to']:
            self.socket.sendto(self.response(180,request),peer)
            time.sleep(.12)
        super().send_invite_response(reply,request,peer)

    def receive_response(self, text, peer):
        h=headers(text)
        if h.get('cseq','').endswith(' INVITE'):
            # On this fixture only, a caller may start sending RTP at Session Progress.
            if (CLOCK_MODE == '--clock-early' and self.aor == '100' and h['call-id'] not in self.dialogs
                    and text.startswith('SIP/2.0 183') and 'm=audio ' in text):
                self.sending['target'] = self.target(text)
                self.dialogs[h['call-id']] = self.sending
                self.sending['early_audio'] = True
            self.codes.setdefault(h['call-id'],[]).append(int(text.split(' ',2)[1]))
        super().receive_response(text,peer)

caller,callee,first,second=peers=[Phone('100',410),Phone('200',570),Phone('2110000001',720,True,True),Phone('2110000002',830,True)]
trunks=[('one',GATEWAY,first),('two',BACKUP,second)]
def prepare(base,scripts):
    shutil.copytree(ROOT/'app/pbx_setup/resources/switch/scripts/app',scripts/'app',dirs_exist_ok=True)
    realms = Path('app/xml_handler/resources/scripts/directory/contact_realms.lua')
    (scripts / realms).parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(ROOT / 'app/switch/resources/scripts' / realms, scripts / realms)
    (scripts/'route.lua').write_text("""
require 'resources.functions.config'
assert(loadfile(scripts_dir..'/app/pbx_setup/index.lua'))({'pbx_setup',argv[1],argv[2]})
""")
    path=base/'conf/freeswitch.xml'
    xml=path.read_text().replace('<load module="mod_commands"/>','<load module="mod_commands"/><load module="mod_dialplan_xml"/><load module="mod_tone_stream"/>')
    gateways=''.join(f'<gateway name="{g}"><param name="register" value="false"/><param name="proxy" value="127.0.0.1:{p.port}"/><param name="username" value="fixture"/><param name="password" value="{p.password}"/></gateway>' for n,g,p in trunks)
    users=''.join(f'<user id="{p.aor}"><params><param name="password" value="{p.password}"/></params></user>' for p in peers)
    routes=''
    for pattern,mode in [('100','user 100'),('200','user 200'),('0270000000','incoming '+DID),('[+]?[0-9]+','outbound 100')]:
        routes+=f'<extension name="rule"><condition field="destination_number" expression="^{pattern}$"><action application="set" data="domain_uuid={DOMAIN}"/><action application="set" data="hold_music=tone_stream://%(30000,0,995)"/><action application="lua" data="route.lua {mode}"/></condition></extension>'
    xml=xml.replace('<profile name="minute_test"><settings>',f'<profile name="minute_test"><gateways>{gateways}</gateways><domains><domain name="{REALM}" alias="true" parse="true"/></domains><settings><param name="dialplan" value="XML"/><param name="challenge-realm" value="{REALM}"/>')
    xml=xml.replace('value="PCMA"','value="PCMU,PCMA"').replace('name="disable-register" value="true"','name="disable-register" value="false"')
    xml=xml.replace('<section name="dialplan"></section><section name="directory"></section>',f'''<section name="dialplan"><context name="minute_test">{routes}</context><context name="{REALM}">{routes}</context></section>
<section name="directory"><domain name="{REALM}"><params><param name="dial-string" value="${{sofia_contact(${{dialed_user}}@${{dialed_domain}})}}"/></params><groups><group name="default"><users>{users}</users></group></groups></domain></section>''')
    xml=xml.replace('</section>', '''<configuration name="timezones.conf"><timezones><zone name="Africa/Johannesburg" value="SAST-2"/></timezones></configuration>
<configuration name="switch.conf"><settings><param name="rtp-start-port" value="19500"/><param name="rtp-end-port" value="19900"/></settings></configuration></section>''',1)
    path.write_text(xml)

def seed():
    profile=dict(timeout=10,queue_status='1',available={},away={})
    users={p.aor:dict(number=p.aor,name='User '+p.aor,auth_id=p.aor,extension_uuid=EXTENSION if i==0 else str(uuid.uuid4()),
                      enabled=True,profile='Available',profiles={'Available':profile},outbound_caller_id='') for i,p in enumerate([caller,callee])}
    users['100'].update(national_minutes=3,international_minutes=3)
    routes=[dict(trunk_id=n,strip=0,prepend='',caller_id='') for n,_,p in trunks]
    config=dict(realm=REALM,timezone='Africa/Johannesburg',users=users,
        trunks={n:dict(trunk_id=n,gateway_uuid=g,main_number='+27'+p.aor,caller_id='',host='127.0.0.1',port=p.port,codecs=['PCMA'],
                       headers={'FromUserPart':'$OutboundCallerId','FromHostPart':'$GWHostPort'},source_field='ToUserPart',allowed_ips=['127.0.0.1']) for n,g,p in trunks},
        departments=[dict(number='sales',name='Sales',members=[dict(number=u,primary=True) for u in users],
                          hours=dict(type='AllHours'),breaks=dict(periods=[]),holidays=[])],
        outbound_rules=[dict(prefix='',lengths='',ranges=[],departments=[],routes=routes)],
        inbound_rules=[dict(rule_id=DID,trunk_id='one',condition='BasedOnDID',number='0270000000',enabled=True,
                            hours=dict(type='AllHours'),office=dict(type='Extension',number='200',external=''))],
        ring_groups=[],receptionists=[],scripts=[],queues=[],calling_rules=dict(emergency_numbers=['112'],emergency_routes=routes))
    sql(f"""create table v_domains(domain_uuid uuid primary key, domain_name text, domain_enabled text);
    create table v_pbx_restore(domain_uuid uuid primary key,config jsonb);
    create table v_gateways(domain_uuid uuid,gateway_uuid uuid,enabled text,register text,from_domain text,from_user text,
          username text,proxy text,outbound_proxy text,register_transport text,profile text, auth_username text,password text,realm text,register_proxy text,codec_prefs text);
    create table v_pbx_service_entitlements(domain_uuid uuid,concurrent_calls int,extra_calls int,restore_hold boolean);
    create table v_pbx_services(domain_uuid uuid, tenant_uuid uuid);
    create table v_pbx_tenants(tenant_uuid uuid,enabled boolean);
    create table v_pbx_hotel_rooms(domain_uuid uuid,number text,occupied boolean,do_not_disturb boolean);
    create table v_pbx_cmb_services(service_uuid uuid,domain_uuid uuid,incoming_rule_uuid uuid,enabled boolean,prompt_state text);
    create table v_pbx_mobile_devices(device_uuid uuid,domain_uuid uuid,extension_uuid uuid,push_token text,push_project text,revoked_at timestamptz,expires_at timestamptz);
    create table v_pbx_mobile_push_config(singleton boolean, enabled boolean,project_id text);
    create table v_pbx_mobile_push_calls(request_uuid uuid,call_uuid uuid,device_uuid uuid,domain_uuid uuid,extension_uuid uuid,expires_at timestamptz,unique(call_uuid,device_uuid));
    insert into v_domains values('{DOMAIN}','{REALM}','true');
    insert into v_pbx_restore values('{DOMAIN}','{json.dumps(config)}');
    """)
    for n,g,p in trunks:
        sql(f"insert into v_gateways values('{DOMAIN}','{g}','true','false','127.0.0.1','','fixture','127.0.0.1:{p.port}','','udp','minute_test')")
    install=(ROOT/'app/pbx_setup/resources/install.sql').read_text()
    start=install.index('CREATE TABLE IF NOT EXISTS v_pbx_provider_attempts')
    sql(install[start:install.index(');',start)+2])
    sql((ROOT/'app/pbx_setup/resources/user-minutes.sql').read_text())
    sql((ROOT/'app/pbx_hosted/resources/call-policy.sql').read_text())

def wait_for(fn,why,t=4):
    start=time.monotonic()
    while time.monotonic()-start<t:
        if fn():return
        time.sleep(.08)
    raise AssertionError(why)

def ledger():
    return dict((k,int(v)) for k,v in (line.split('|') for line in sql('select pool,used_seconds from v_pbx_user_minutes').splitlines()))


def idle():
    wait_for(lambda:sql('select count(*) from v_pbx_user_minutes where lease_uuid is not null')=='0','A reservation was not released')
def verify_call(origin,target,number,hold=False):
    before=set(target.dialogs)
    call=origin.dial(number,DEST)
    assert call['code']==200, (number,call['code'],origin.codes.get(call['callid']))
    keys=set(target.dialogs)-before
    assert len(keys)==1
    incoming=target.dialogs[keys.pop()]
    # Do not count an initial burst of ringback packets as a sustained sample.
    wait_for(lambda: all(state[direction+'_last_at'] and
                         state[direction+'_last_at'] - state[direction+'_first_at'] >= 1
                         for state in (incoming,call['media']) for direction in ('sent','received')),
             'Incomplete two-way RTP sample')
    audio_check(call,target,before)
    assert 180 in origin.codes[call['callid']] or 183 in origin.codes[call['callid']],origin.codes
    def media():
        wait_for(lambda:all(len(a['decoded_pcm'])>=16000 for a in (call['media'],incoming)),'Missing audio')
        decoded_tone_check(call['media'],target.tone_hz)
        decoded_tone_check(incoming,origin.tone_hz)
    media()
    if hold:
        assert origin.hold(call,True)==200
        time.sleep(.4)
        incoming['decoded_pcm'].clear()
        wait_for(lambda:len(incoming['decoded_pcm'])>16000,'Missing hold audio')
        decoded_tone_check(incoming,995)
        assert origin.hold(call,False)==200
        time.sleep(.35)
        for state in (call['media'],incoming):state['decoded_pcm'].clear()
        media()
    origin.hangup(call)
    wait_for(lambda:incoming.get('ended'),'The answered peer remained active')
    idle()
    print('PASS call',number,'ring, answer, decoded two-way audio',', hold and resume' if hold else '',ledger(),flush=True)
def real_time_check():
    """No edits to recorded time, balances or alerts. Exercise two real 60-second budgets."""
    import subprocess
    sql("""CREATE TABLE v_email_queue(email_queue_uuid uuid primary key,domain_uuid uuid,hostname text,
        email_date timestamptz,email_from text,email_to text,email_subject text,email_body text,email_status text);
        UPDATE v_pbx_restore SET config=jsonb_set(config, '{users,100}', config#>'{users,100}' ||
            '{"national_minutes":1,"international_minutes":1,"email":"minutes@sample.invalid"}'::jsonb);""")

    def mail(expected=None):
        php = """
            require 'resources/functions.php';
            require 'resources/classes/pbx_user_minutes.php';
            $db = new PDO(getenv('OPENWEBPBX_TEST_PG_DSN'), 'postgres');
            echo pbx_user_minutes::queueAlerts($db);
        """
        count = subprocess.check_output(['php','-r',php], cwd=ROOT, text=True, timeout=5)
        if expected is not None:
            assert count == str(expected), (count, expected)
        totals = sql("""SELECT pool,string_agg(threshold::text,',' ORDER BY threshold)
            FROM v_pbx_user_minute_alerts a JOIN v_email_queue q ON a.queue_uuid=q.email_queue_uuid
            WHERE q.email_to='minutes@sample.invalid' AND a.domain_uuid=q.domain_uuid
            GROUP BY pool ORDER BY pool""")
        return dict(x.split('|') for x in totals.splitlines())

    calls = []
    for destination in ('0027820000106', '+441234560108'):
        before = set(first.dialogs)
        result = caller.dial(destination, DEST)
        assert result['code'] == 200, result['code']
        assert bool(result['media'].get('early_audio')) == (CLOCK_MODE == '--clock-early')
        added = set(first.dialogs) - before
        assert len(added) == 1
        calls.append((result, first.dialogs[added.pop()], time.monotonic()))
    wait_for(lambda: sql('SELECT count(*) FROM v_pbx_user_minutes WHERE answered_at IS NOT NULL') == '2',
             'Provider answer hook did not write both balances')
    starts = sql("""SELECT pool,extract(epoch FROM clock_timestamp()-answered_at)
        FROM v_pbx_user_minutes ORDER BY pool""")
    sample = time.monotonic()
    timers = {key:sample-float(age) for key,age in (row.split('|') for row in starts.splitlines())}
    print('Both calls connected, start offsets', [round(sample-timers[k], 2) for k in ('national','international')], flush=True)
    # Ignore pre-answer ringback when matching answered RTP.
    time.sleep(.55)
    for call, other, _ in calls:
        call['media']['decoded_pcm'].clear()
        other['decoded_pcm'].clear()
    for call, other, _ in calls:
        wait_for(lambda: all(len(x['decoded_pcm']) >= 16000 for x in (call['media'],other)), 'No audio')
        decoded_tone_check(call['media'], first.tone_hz)
        decoded_tone_check(other, caller.tone_hz)
    assert ledger() == {'national':0, 'international':0}
    for dest in ('+27820000106', '00441234560108'):
        assert caller.dial(dest, DEST)['code'] >= 400
    assert len(first.invites) == 2 and not second.invites
    assert mail(0) == {}
    # Answer times differ. Check the live worker at each call's own thresholds.
    durations = {}
    events = sorted((origin+offset,pool,threshold) for pool,origin in timers.items()
                    for offset,threshold in ((48.5,80),(57.5,95),(60.8,100)))
    legs = dict(zip(('national','international'),calls))
    for when,pool,threshold in events:
        time.sleep(max(0, when - time.monotonic()))
        call, other, _ = legs[pool]
        if threshold < 100:
            assert not call['media'].get('ended') and not other.get('ended')
        else:
            wait_for(lambda: call['media'].get('ended') and other.get('ended'), 'Expected server cutoff', 3)
            durations[pool] = round(other['received_last_at']-timers[pool], 3)
            assert 58 <= durations[pool] < 63, durations
        sent = mail()
        assert sent.get(pool) == {80:'80', 95:'80,95', 100:'80,95,100'}[threshold], (pool,threshold,sent)
        print('Verified threshold', pool, threshold, 'queued', sent, flush=True)
    idle()
    print('Both calls ended at', durations, 'seconds. Monthly usage', ledger(), flush=True)
    assert ledger() == {'national':60, 'international':60}
    mail(0)
    for dest in ('0820000105','+441234560108'):
        assert caller.dial(dest, DEST)['code'] >= 400
    assert len(first.invites) == 2 and not second.invites
    print('PASS two 60-second calls on the same extension, six alerts, no double spending or redial.', flush=True)


def run():
    seed()
    with isolated_switch(prepare) as (scripts,api):
        for p in peers:
            res=p.register(DEST,expires=300)
            assert res['code']==200,(p.aor,res['code'])
        if CLOCK_MODE in ('--clock','--clock-early'):
            try:
                real_time_check()
            finally:
                for pending in caller.outgoing:
                    if not pending['media'].get('ended'):
                        caller.hangup(pending)
            return
        verify_call(caller,callee,'200')
        verify_call(first,callee,'0270000000')
        assert ledger()=={}
        assert caller.dial('0820000102',DEST)['code']==486
        idle()
        assert len(first.invites)==1 and not second.invites and ledger()=={'national':0}
        verify_call(caller,second,'0820000101',hold=True)
        assert len(first.invites)==2 and len(second.invites)==1
        assert sql("select count(*) from v_pbx_provider_attempts where dialled_number='0820000101' and will_retry") == '1'
        assert ledger()['national']>=2
        for number,pool in [('+27820000105','national'),('0027820000106','national'),('00442070000107','international'),('+441234560108','international')]:
            prev=ledger()
            verify_call(caller,first,number)
            now=ledger()
            assert now[pool]>prev.get(pool,0)
            assert all(now[k]==prev[k] for k in prev if k!=pool)
        assert len(second.invites)==1

        # A forwarded outside call spends the destination extension's minutes.
        # In particular, the internal origin has no finite policy of its own.
        routing = dict(enabled=True, office=dict(type='External', external='0820000115'),
                       outside=dict(type='External', external='0820000115'))
        sql(f"update v_pbx_restore set config=jsonb_set(config,'{{users,100,office_routing}}','{json.dumps(routing)}')")
        prev = ledger()
        verify_call(callee, first, '100')
        assert ledger()['national'] > prev['national']
        assert ledger()['international'] == prev['international']
        assert sql('select distinct owner_number from v_pbx_user_minutes') == '100'
        sql('update v_pbx_user_minutes set used_seconds=180')
        prior=len(first.invites)
        for number in ('0820000109','+441234560110'):
            assert caller.dial(number,DEST)['code']>=400
        assert callee.dial('100', DEST)['code'] >= 400
        assert len(first.invites)==prior and len(second.invites)==1
        verify_call(caller,callee,'200')
        verify_call(caller,first,'112')
        verify_call(callee,first,'0820000111')
        assert ledger()=={'national':180,'international':180}
        print('PASS: native authentication, busy release, single failover, forwarded ownership, exhausted categories, internal, synthetic emergency and unlimited user.')

try:
    run()
finally:
    for p in peers:p.close()
