-- Synthetic runtime integration: no database, registrations or external calls.
local base='app/pbx_setup/resources/switch/scripts'
local count=0
local function check(value,message) count=count+1;assert(value,message) end
local function copy(value)
    if type(value)~='table' then return value end
    local result={};for key,item in pairs(value) do result[key]=copy(item) end;return result
end
local domain='00000000-0000-4000-a000-000000000009'
local gateway1='00000000-0000-4000-a000-000000000001'
local gateway2='00000000-0000-4000-a000-000000000002'
local profile={timeout=10,queue_status='1',available={},away={}}
local config={realm='fixture.example.invalid',timezone='UTC',users={
    ['100']={number='100',auth_id='auth100',extension_uuid='00000000-0000-4000-a000-000000000062',enabled=true,profile='Available',profiles={Available=profile},outbound_caller_id=''},
    ['200']={number='200',auth_id='auth200',extension_uuid='00000000-0000-4000-a000-000000000063',enabled=true,profile='Available',profiles={Available=profile}}},
    trunks={one={gateway_uuid=gateway1,main_number='+27210000001',caller_id='',host='provider-one.example.invalid',port=5060,codecs={'PCMA'},headers={FromUserPart='$OutboundCallerId',FromHostPart='$GWHostPort',RemotePartyIDCallingPartyUserPart='$OutboundCallerId'},source_field='ToUserPart',allowed_ips={'192.0.2.10'}},
        two={gateway_uuid=gateway2,main_number='+27210000002',caller_id='',host='provider-two.example.invalid',port=5060,codecs={'PCMU'},headers={FromUserPart='$OutboundCallerId',FromHostPart='$GWHostPort'}}},
    departments={{number='sales',name='Sales',members={{number='100',primary=true}},hours={type='AllHours'},breaks={periods={}},holidays={}}},
    outbound_rules={{prefix='0',lengths='10',ranges={},departments={'Sales'},routes={{trunk_id='one',strip=1,prepend='+27',caller_id='+27210000003'},{trunk_id='two',strip=1,prepend='+27',caller_id=''}}}},
    inbound_rules={{rule_id='incoming-one',trunk_id='one',condition='BasedOnDID',number='+27210000001',enabled=true,hours={type='AllHours'},office={type='Extension',number='200',external=''}}},
    ring_groups={},receptionists={},scripts={},queues={{number='300',uuid='fixture-queue',timeout=10,intro='',destination={type='Extension',number='200'},callback_mode='request',callback_prefix='',ring_timeout=10,wrap_up=2,members={{number='100',agent_uuid='00000000-0000-4000-a000-000000000077',status='LoggedIn'}}}}}
config.users['100'].queue_status='LoggedIn'
local function fixture()
    return {config=copy(config),active=true,gateways={
        [gateway1]={domain=domain,enabled='true',register='false',from_domain='provider-one.example.invalid',proxy='provider-one.example.invalid:5060',profile='external',register_transport='udp',state='NOREG'},
        [gateway2]={domain=domain,enabled='true',register='false',from_domain='provider-two.example.invalid',proxy='provider-two.example.invalid:5060',profile='external',register_transport='udp',state='NOREG'}},
        variables={domain_uuid=domain,destination_number='0123456789',sip_auth_username='auth100',sip_auth_realm=config.realm,uuid='00000000-0000-4000-a000-000000000010'},
        now=1000,api_calls={},waits={},responses={{cause='NORMAL_TEMPORARY_FAILURE',protocol='sip:503'},{cause='SUCCESS',protocol='sip:200'}},bridges={},bridge_timeouts={},transfers={},released=false}
end
local function environment(f)
    local s={variables=f.variables,alive=true}
    function s:ready()return self.alive end
    function s:answered()return f.answered==true end
    function s:getVariable(key)return self.variables[key]end
    function s:setVariable(key,value)self.variables[key]=value end
    function s:hangup(cause)f.hangup=cause;self.alive=false end
    function s:answer()
        f.answers=(f.answers or 0)+1;f.answered=true
        if self.variables.execute_on_answer_openweb_record=='lua app.lua pbx_setup record_user' then
            assert(loadfile(base..'/app/pbx_setup/index.lua','t',f.env))({'pbx_setup','record_user'})
        end
        if self.variables.execute_on_answer_openweb_vc=='lua app.lua pbx_setup record_vc' then
            assert(loadfile(base..'/app/pbx_setup/index.lua','t',f.env))({'pbx_setup','record_vc'})
        end
    end
    function s:streamFile()end
    function s:playAndGetDigits(min,max,tries,timeout,terminators,prompt,bad,regex,var,digit_timeout)
        if prompt=='phrase:openweb_callback_intro' then
            f.intro_reads=(f.intro_reads or 0)+1;f.intro_args={min,max,tries,timeout,terminators,prompt,bad,regex,var,digit_timeout}
            f.intro_visit_state={self.variables.cc_agent_bridged,self.variables.cc_agent_found,self.variables.cc_exit_key,self.variables.cc_exit_keys}
            local delay=f.intro_delay or 0;local budget=f.scheduled_seconds or delay
            f.now=f.now+math.min(delay,budget);return delay>=budget and 'D' or f.intro_digit or ''
        end
        f.prompt_timeout=timeout;f.now=f.now+(f.prompt_delay or 0);return f.answer_digit or '1'
    end
    function s:transfer(number,_,realm)f.transfers[#f.transfers+1]={number=number,realm=realm}end
    function s:execute(application,data)
        if application=='callcenter' then
            f.waits[#f.waits+1]={seconds=f.scheduled_seconds,cursor=self.variables.cc_last_agent_tier_position,exit_keys=self.variables.cc_exit_keys}
            if f.wait_error then error('Injected native failure') end
            f.now=f.now+(f.wait_answer and 2 or f.scheduled_seconds)
            if f.wait_answer then self.variables.cc_agent_bridged='true' end
        elseif application=='phrase' and data=='openweb_callback_intro' then f.now=f.now+(f.intro_delay or 0)
        elseif application=='record_session' then f.recordings=(f.recordings or 0)+1;f.recorded_path=data;f.premature_recording=not f.answered
        elseif application=='export' and data=='openweb_vc_recording=true' then self.variables.openweb_vc_recording='true'
        elseif application=='lua' and data=='app.lua voicemail' then
            f.voicemail={id=self.variables.voicemail_id,action=self.variables.voicemail_action,domain=self.variables.domain_uuid,realm=self.variables.domain_name}
        elseif application=='bridge' then
            f.bridges[#f.bridges+1]=data
            f.bridge_timeouts[#f.bridges]=self.variables.call_timeout
            f.bridge_ignore_early_media=f.bridge_ignore_early_media or {}
            f.bridge_ignore_early_media[#f.bridges]=self.variables.ignore_early_media
            f.bridge_audio=f.bridge_audio or {}
            f.bridge_audio[#f.bridges]={ringback=self.variables.ringback,transfer_ringback=self.variables.transfer_ringback,hold_music=self.variables.hold_music}
            local response=f.responses[#f.bridges] or {cause='NO_ANSWER',protocol='sip:408'}
            f.now=f.now+(response.delay or 0)
            self.variables.originate_disposition=response.cause
            self.variables.last_bridge_proto_specific_hangup_cause=response.protocol
            self.variables.sip_invite_failure_status=response.received or ''
            self.variables.bridge_hangup_cause=response.bridge_cause or ''
            if response.answered then self.variables.openweb_provider_answered='true' end
            if response.answered or response.cause=='SUCCESS' then self:answer() end
            if response.disconnect then self.alive=false end
        end
    end
    local db={}
    function db:query(sql,params,callback)
        if type(params)=='function' then callback,params=params,{} end
        if sql:find("to_regclass('v_pbx_sip_domains')",1,true)then callback({relation=f.owned_aliases and 'v_pbx_sip_domains' or nil})
        elseif sql:find("to_regclass('v_pbx_onboarding_policy')",1,true) then callback({installed=false})
        elseif sql:find("to_regclass('v_pbx_hosted_call_plans')",1,true) then callback({installed=false})
        elseif sql:find('from v_pbx_user_minutes',1,true) then return not f.minutes_offline
        elseif sql:find('openweb_user_minutes_reserve',1,true) then
            f.minute_request=params;callback({decision=f.minute_result or 'exhausted'});return true
        elseif sql:find('from v_domains d where',1,true)then
            if params.domain==f.config.realm then callback({domain_uuid=domain,domain_name=f.config.realm,domain_enabled=f.active and 'true' or 'false',suspended='false'})end
        elseif sql:find('select a.sip_domain',1,true)then for _,alias in ipairs(f.owned_aliases or {})do callback({sip_domain=alias})end
        elseif sql:find('r.config,(d.domain_enabled',1,true) then callback({config='fixture-config',allowed=f.active})
        elseif sql:find('select service_uuid from v_pbx_cmb_services',1,true) then
            if f.did_callback then callback({service_uuid='00000000-0000-4000-a000-000000000086'}) end
        elseif sql:find('from v_call_center_agents',1,true) then if not f.native_foreign then callback({ok=1})end
        elseif sql:find('select 1 as ok from v_pbx_jobs',1,true) and sql:find('agent_number=:number',1,true) then if f.reserved then callback({ok=1})end
        elseif sql:find('insert into v_pbx_queue_tickets',1,true) then
            if not f.capacity_full then callback({joined=f.now}) end
        elseif sql:find('update v_pbx_queue_tickets',1,true) then
            if sql:find("set state='callback'",1,true) then f.queue_callback=(f.queue_callback or 0)+1 else f.queue_finished=(f.queue_finished or 0)+1 end
        elseif sql:find('insert into v_pbx_jobs',1,true) then if not f.callback_refused then f.callback_created=params;callback({job_uuid=params.id}) end
        elseif sql:find('select 1 as ok from v_pbx_jobs',1,true) and sql:find('target_number=:target',1,true) then f.callback_lookup=params;if f.callback_existing then callback({ok=1}) end
        elseif sql:find('from v_gateways',1,true) then
            local native=f.gateways[params.id]
            if native and native.domain==(params.domain or params.d) and callback then
                -- A real SELECT cannot provide omitted native gateway fields.
                local columns=assert(sql:match('^select ([%w_,]+) from v_gateways'))
                local row={};for field in columns:gmatch('[%w_]+') do row[field]=native[field] end
                callback(row)
            end
        elseif sql:find('insert into v_pbx_mobile_push_calls',1,true) then
            f.wake_targets=f.wake_targets or {};f.wake_targets[#f.wake_targets+1]=params.extension
            if f.push_configured then callback({request_uuid='fixture-wake'}) end
        elseif sql:find('from v_pbx_mobile_devices',1,true) then
            if sql:find("c.project_id='webpush'",1,true) then if f.push_configured and params.domain==domain then callback({ok=1}) end
            elseif f.mobile_active and params.domain==domain then callback({extension_uuid='mobile-fixture-extension'}) end
        elseif sql:find("set result='calling'",1,true) then if f.audit_claim then callback({audit_uuid=params.id}) end
        elseif sql:find('set result=:result',1,true) then f.audit_result=params.result
        elseif sql:find('select 1 as ok from v_pbx_jobs where job_uuid',1,true) and sql:find('lease_until>now()',1,true) then if f.callback_claim then callback({ok=1}) end
        elseif sql:find('select r.config,d.domain_name from v_pbx_restore',1,true) then
            assert(sql:find("d.domain_enabled='true'",1,true) and sql:find('not t.enabled',1,true),'Enabled domain and tenant guard missing')
            if f.active then callback({config='fixture-config',domain_name=f.config.realm}) end
        elseif sql:find('select r.config from v_pbx_restore',1,true) then
            if f.active then callback({config='fixture-config'}) end
        elseif sql:find('select j.*,r.config',1,true) then
            if f.active then
                f.job={job_uuid='00000000-0000-4000-a000-000000000030',domain_uuid=domain,call_uuid='00000000-0000-4000-a000-000000000031',kind='callback',queue_number='300',target_number='0123456789',internal_target='false',attempts=0,max_attempts=3,config='fixture-config'}
                callback(f.job)
            end
        elseif sql:find("set state='calling'",1,true) then if callback then callback({attempts=1}) end
        elseif sql:find("state='calling'",1,true) and sql:find('select 1 as ok',1,true) then if callback then callback({ok=1}) end
        elseif sql:find('set state=:state',1,true) then f.job_state=params.state
        elseif sql:find('select config from v_pbx_restore',1,true) then callback({config='fixture-config'})
        elseif sql:find('insert into v_pbx_media',1,true) then
            f.recording_rows=f.recording_rows or {};f.recording_rows[#f.recording_rows+1]=params
        end
    end
    function db:release()f.released=true end
    local api={}
    function api:execute(command,data)
        f.api_calls[#f.api_calls+1]={command=command,data=data}
        if command=='create_uuid' then return '00000000-0000-4000-a000-000000000088'
        elseif command=='sched_api' then f.scheduled_seconds=tonumber(data:match('^%+(%d+)'));return f.schedule_error and '-ERR' or '+OK Added: 8'
        elseif command=='sofia' then
            local id=data:match('status gateway (.+)')
            local native=f.gateways[id]
            return native and ('State\t'..native.state..'\nStatus\t'..(native.status or 'UP')..'\n') or '-ERR Gateway not found'
        elseif command=='sofia_contact' then return f.offline and 'error/user_not_registered' or 'sofia/internal/sip:fixture@127.0.0.1:15060'
        elseif command=='show' then return 'fixture-channels'
        elseif command=='strftime_tz' then return f.clock or '1_09:00_2026-10-05'
        elseif command=='uuid_exists' then return f.source_gone and 'false' or 'true'
        elseif command=='uuid_getvar' then
            if data:match(' domain_uuid$') then return f.source_foreign and '00000000-0000-4000-a000-000000000099' or domain end
            if data:match(' queue_extension$') then return f.source_queue or '300' end
            return f.variables[data:match(' ([^ ]+)$')] or '_undef_'
        elseif command=='callcenter_config' and data:match('^agent list ') then
            return 'name|state|status|ready_time|last_bridge_end|wrap_up_time|external_calls_count|\n00000000-0000-4000-a000-000000000077|Waiting|Available|0|0|0|0|'
        end
        return '+OK'
    end
    local fake_os=setmetatable({time=function()return f.now end},{__index=os})
    local env=setmetatable({os=fake_os,session=s,scripts_dir=base,storage_dir='/nonexistent-fixture-storage',recordings_dir='/fixture recordings',argv={'00000000-0000-4000-a000-000000000030'}},{__index=_G})
    env.io=setmetatable({open=function(path,...)
        if path:match('/onboarding%-required$') then return nil,'Fixture has no installation marker',2 end
        return io.open(path,...)
    end},{__index=io})
    f.env=env
    -- Nested helpers must share this isolated runtime environment as well.
    env.loadfile=function(path)if path:find('/directory/contact_realms.lua',1,true)then path='app/switch/resources/scripts/app/xml_handler/resources/scripts/directory/contact_realms.lua'end;return loadfile(path,'t',env)end
    env.dofile=function(path)return env.loadfile(path)()end
    env.require=function(name)
        if name=='resources.functions.database' then return {new=function()return db end} end
        if name=='resources.functions.lunajson' then return {decode=function(value)return value=='fixture-channels' and (f.channels or {rows={}}) or f.config end,encode=function(value)f.output=value;return 'fixture-output'end} end
        if name=='resources.functions.config' then return {} end
        error('Unexpected dependency '..name)
    end
    env.freeswitch={API=function()return api end,consoleLog=function(_,message)f.log=message end,Session=function(dial)f.agent_dial=dial;return s end}
    env.stream={write=function()end}
    return env
end
local function run(f,mode,key)
    local env=environment(f)
    assert(loadfile(base..'/app/pbx_setup/index.lua','t',env))({'pbx_setup',mode or 'outbound',key})
    assert(f.released,'Database connection was not released')
end
local f=fixture();run(f)
check(#f.bridges==2 and f.bridges[1]:find(gateway1,1,true) and f.bridges[2]:find(gateway2,1,true),'Provider503 retries ordered backup route')
check(f.bridges[1]:find('origination_caller_id_number=+27210000003',1,true) and f.bridges[2]:find('origination_caller_id_number=+27210000002',1,true),'Ordinary backup route does not inherit failed caller ID')
check(f.bridges[1]:find('absolute_codec_string=^^:PCMA',1,true) and f.bridges[2]:find('absolute_codec_string=^^:PCMU',1,true),'Each actual bridge receives its provider codec')
check(f.bridges[2]:find('/+27123456789',1,true),'Backup provider receives rewritten number')
-- The owner is resolved by the real routing script. Fixtures stop before
-- any real provider, including the configured synthetic emergency route.
for number,pool in pairs({['+27123456789']='national',['0027123456789']='national',['0123456789']='national',
    ['27123456789']='national',['0044123456789']='international',['+44123456789']='international'}) do
    f=fixture();f.config.users['100'].national_minutes=0;f.config.users['100'].international_minutes=0
    f.config.outbound_rules[1].prefix='';f.config.outbound_rules[1].lengths=''
    f.variables.destination_number=number;run(f)
    check(#f.bridges==0 and f.hangup=='CALL_REJECTED' and f.minute_request.pool==pool
        and f.minute_request.owner=='100' and f.minute_request.extension==config.users['100'].extension_uuid,
        'Minute classification precedes provider rewrite for '..number)
    for _,limit in ipairs({0,500}) do
        f=fixture();f.config.users['100'].combined_minutes=limit
        f.config.outbound_rules[1].prefix='';f.config.outbound_rules[1].lengths=''
        f.variables.destination_number=number;run(f)
        check(#f.bridges==0 and f.hangup=='CALL_REJECTED' and f.minute_request.pool=='combined'
            and f.minute_request.owner=='100' and f.minute_request.extension==config.users['100'].extension_uuid,
            'Combined pool refuses exhausted '..number..' before any provider attempt')
    end
end
f=fixture();f.config.users['100'].combined_minutes=500;f.minute_result='admitted';run(f)
check(#f.bridges==2 and f.bridges[1]:find('hosted_outbound_hooks.lua answer',1,true)
    and f.bridges[2]:find('hosted_outbound_hooks.lua finish',1,true) and f.minute_request.pool=='combined',
    'Both primary and fallback carrier legs use combined accounting')
f=fixture();f.config.users['100'].combined_minutes=500;f.minutes_offline=true;run(f)
check(#f.bridges==0 and f.hangup=='NORMAL_TEMPORARY_FAILURE','Combined metering outage fails closed')
f=fixture();f.config.users['100'].combined_minutes=0;f.config.calling_rules={emergency_numbers={'112'},emergency_routes={{trunk_id='one'}}}
f.variables.destination_number='112';run(f)
check(#f.bridges==1 and not f.minute_request and f.variables.openweb_emergency_call=='true','Combined limit exempts configured emergency routes')
f=fixture();f.config.users['100'].combined_minutes=0;run(f,'user','200')
check(#f.bridges==1 and not f.minute_request,'Combined limit exempts internal destinations')
f=fixture();f.config.users['100'].national_minutes=10;f.minutes_offline=true;run(f)
check(#f.bridges==0 and f.hangup=='NORMAL_TEMPORARY_FAILURE','Metering outage fails closed for capped users')
f=fixture();f.config.users['100'].international_minutes=0;run(f)
check(#f.bridges==2 and not f.minute_request,'Another category remains unlimited during provider fallback')
f=fixture();f.config.users['100'].national_minutes=0;f.config.calling_rules={emergency_numbers={'112'},emergency_routes={{trunk_id='one'}}}
f.variables.destination_number='112';run(f)
check(#f.bridges==1 and not f.minute_request and f.variables.openweb_emergency_call=='true','Configured emergency routing is exempt')
f=fixture();f.config.users['100'].national_minutes=0;f.config.users['200'].national_minutes=0;run(f,'user','200')
check(#f.bridges==1 and not f.minute_request,'An internal call never reserves outside minutes')
f=fixture();f.config.users['100'].national_minutes=0;f.config.users['100'].extension_uuid=nil;run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Missing identity cannot bypass a finite user allowance')
f=fixture();f.config.users['100'].national_minutes=2;f.minute_result='admitted';run(f)
check(f.bridges[1]:find('hosted_outbound_hooks.lua answer',1,true) and f.bridges[1]:find(' user',1,true),
    'A standalone PBX with a finite limit installs its carrier hooks')
for _, inherited in ipairs({'0','1','3600'}) do
    f=fixture();f.variables.call_timeout=inherited;f.variables.originate_timeout='1';f.variables.progress_timeout='1';run(f)
    check(#f.bridges==2 and f.bridge_timeouts[1]=='60' and f.bridge_timeouts[2]=='60'
        and f.bridges[1]:find('{openweb_scope_origin=100,openweb_scope_target=100,originate_timeout=60,progress_timeout=60}[leg_timeout=60,',1,true)
        and f.bridges[2]:find('{openweb_scope_origin=100,openweb_scope_target=100,originate_timeout=60,progress_timeout=60}[leg_timeout=60,',1,true),
        'Inherited user timeout '..inherited..' cannot shorten or remove the bounded provider window')
end
f=fixture();f.config.users['100'].profiles.Available.timeout=1;f.config.users['100'].profiles.Available.available.NoAnswer={internal_inactive=true,all={type='External',number='',external='0123456789'}}
f.responses={{cause='NO_ANSWER',protocol='sip:408'},{cause='SUCCESS',protocol='sip:200'}};run(f,'user','100')
check(#f.bridges==2 and f.bridge_timeouts[1]=='1' and f.bridges[1]:find('leg_timeout=1]user/',1,true)
    and f.bridge_timeouts[2]=='60' and f.bridges[2]:find('{openweb_scope_origin=100,openweb_scope_target=100,originate_timeout=60,progress_timeout=60}[leg_timeout=60,',1,true),
    'No-answer external forwarding keeps the user ring timeout and gives the provider an independent window')
for _,code in ipairs({403,503}) do
    f=fixture();f.responses[1]={cause='SUCCESS',protocol='sip:'..code,received=tostring(code),bridge_cause=code==403 and 'CALL_REJECTED' or 'NORMAL_TEMPORARY_FAILURE'};run(f)
    check(#f.bridges==2 and f.bridges[2]:find(gateway2,1,true),'Early media then '..code..' cannot hide the final provider failure')
    f=fixture();f.responses[1]={cause='SUCCESS',protocol='sip:'..code,received=tostring(code),bridge_cause='NORMAL_CLEARING',answered=true};run(f)
    check(#f.bridges==1,'Actually answered call with later '..code..' cannot be duplicated')
end
f=fixture();f.config.outbound_rules[1].routes={f.config.outbound_rules[1].routes[1]};f.responses[1]={cause='SUCCESS',protocol='sip:403',received='403',bridge_cause='CALL_REJECTED'};run(f)
check(#f.bridges==1 and f.hangup=='CALL_REJECTED','A lone rejected provider stays rejected without inventing fallback')
f=fixture();f.responses[1]={cause='USER_BUSY',protocol='sip:486'};run(f)
check(#f.bridges==1 and f.hangup=='USER_BUSY','Busy stops provider fallback')
f=fixture();f.responses[1]={cause='NO_USER_RESPONSE',protocol='sip:408'};run(f)
check(#f.bridges==1,'No-response does not redial another provider')
f=fixture();f.responses[1]={cause='ORIGINATOR_CANCEL',protocol='sip:487',disconnect=true};run(f)
check(#f.bridges==1,'Caller cancellation does not redial another provider')
f=fixture();f.responses[1]={cause='SUCCESS',protocol='sip:200'};run(f)
check(#f.bridges==1,'Answered call is not duplicated')
f=fixture();f.responses[1]={cause='NORMAL_CLEARING',protocol='sip:503',answered='123'};run(f)
check(#f.bridges==1 and f.bridges[1]:find("api_on_answer='uuid_setvar ",1,true),'Actual-answer callback blocks provider retry even if disposition differs')
f=fixture();f.gateways[gateway1].register='true';f.gateways[gateway1].state='FAIL_WAIT';run(f)
check(#f.bridges==1 and f.bridges[1]:find(gateway2,1,true),'Failed registration is skipped before first originate')
f=fixture();f.gateways[gateway1].domain='00000000-0000-4000-a000-000000000099';run(f)
check(#f.bridges==1 and f.bridges[1]:find(gateway2,1,true),'Foreign tenant gateway cannot be used')
f=fixture();f.active=false;run(f)
check(#f.bridges==0 and f.hangup=='UNALLOCATED_NUMBER','Disabled domain or suspended tenant cannot route')
f=fixture();f.variables.sip_auth_username=nil;run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Unauthenticated caller cannot dial an outbound rule directly')
f=fixture();f.variables.sip_auth_realm='foreign.example.invalid';run(f)
check(#f.bridges==0,'Foreign authentication realm cannot satisfy a local user restriction')
f=fixture();f.config.outbound_rules[1].routes={};f.config.outbound_rules[2]={prefix='0',lengths='',routes={{trunk_id='two',strip=1,prepend='+27'}}};run(f)
check(#f.bridges==0,'Blocking first rule does not fall through to a later matching rule')
f=fixture();f.variables.sip_network_ip='192.0.2.10';f.variables.sip_to_user='27210000001';f.variables.sip_req_user='27210000009';run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200' and f.variables.openweb_provider_origin=='true','Selected To DID routes within tenant and remains provider-origin')
check(not f.variables.openweb_vc_recording and not f.recordings,'Existing DIDs are never automatically recorded')
local function scheduledFixture(now)
    local result=fixture()
    result.now=now
    result.variables.sip_network_ip='192.0.2.10'
    result.variables.sip_to_user='27210000001'
    local rule=result.config.inbound_rules[1]
    rule.scheduled_routes={
        {starts_at=1000,ends_at=1060,destination={type='Extension',number='100',external=''}},
        {starts_at=1060,ends_at=1120,destination={type='External',number='',external='0123456789'}}
    }
    result.config.outbound_rules[1].departments={}
    result.responses={{cause='SUCCESS',protocol='sip:200'}}
    return result
end
f=scheduledFixture(999);run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200','Dated route does not start ahead of time')
f=scheduledFixture(1000);f.config.inbound_rules[1].record_all_calls=true;run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='100' and f.variables.openweb_vc_recording=='true','Scheduled extension takes over at its start with VC policy intact')
f=scheduledFixture(1060);run(f,'incoming','incoming-one')
check(#f.transfers==0 and #f.bridges==1 and f.bridges[1]:find(gateway1..'/+27123456789',1,true),'Scheduled external destination uses normal outbound handling')
f=scheduledFixture(1120);run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200' and #f.bridges==0,'Dated route returns to regular handling at its end')
f=scheduledFixture(1000);f.config.users['100'].enabled=false;run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200','Unavailable scheduled extension falls back to normal destination')
local function scheduledTarget(kind,number)
    local result=scheduledFixture(1000)
    result.config.inbound_rules[1].scheduled_routes[1].destination={type=kind,number=number,external=''}
    return result
end
for _,target in ipairs({
    {'Queue','queues','300'}, {'RingGroup','ring_groups','400'},
    {'IVR','receptionists','500'}, {'RoutePoint','scripts','600'}
}) do
    local kind,collection,number=table.unpack(target)
    f=scheduledTarget(kind,number)
    local object={number=number}
    if kind=='RoutePoint' then object.kind='pin_menu' end
    f.config[collection]={object}
    run(f,'incoming','incoming-one')
    check(#f.transfers==1 and f.transfers[1].number==number and f.transfers[1].realm==config.realm,
        'Scheduled '..kind..' transfers within the PBX')
    f=scheduledTarget(kind,number)
    object.enabled=false
    f.config[collection]={object}
    run(f,'incoming','incoming-one')
    check(#f.transfers==1 and f.transfers[1].number=='200','Disabled scheduled '..kind..' falls back')
end
f=scheduledTarget('IVR','300');run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200','A queue cannot replace a missing scheduled IVR')
f=scheduledTarget('RoutePoint','600');f.config.scripts={{number='600',kind='unavailable'}};run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200','Unavailable scheduled script falls back')
f=scheduledTarget('VoiceMail','100');f.config.users['100'].voicemail_enabled=true;run(f,'incoming','incoming-one')
check(f.voicemail and f.voicemail.id=='100' and f.voicemail.action=='save' and f.voicemail.domain==domain,
    'Scheduled voicemail uses the selected mailbox in this PBX')
f=scheduledTarget('VoiceMail','100');f.config.users['100'].voicemail_enabled=false;run(f,'incoming','incoming-one')
check(#f.transfers==1 and f.transfers[1].number=='200' and not f.voicemail,'Disabled scheduled mailbox falls back')
f=scheduledTarget('None','');run(f,'incoming','incoming-one')
check(#f.transfers==0 and #f.bridges==0 and f.hangup=='NORMAL_CLEARING','Scheduled End Call stops normal routing')
f=scheduledFixture(1000);f.variables.sip_network_ip='192.0.2.11';run(f,'incoming','incoming-one')
check(#f.transfers==0 and #f.bridges==0 and f.hangup=='CALL_REJECTED','Schedule cannot bypass provider authorization')
f=scheduledFixture(1000);f.did_callback=true;run(f,'incoming','incoming-one')
check(#f.transfers==0 and #f.bridges==0 and f.hangup=='NORMAL_TEMPORARY_FAILURE','Active Call Me Back still owns the DID')

for _,user_records in ipairs({false,true}) do
    f=fixture();f.variables.sip_network_ip='192.0.2.10';f.variables.sip_to_user='27210000001'
    f.config.inbound_rules[1].record_all_calls=true;f.config.users['200'].record_calls=user_records
    run(f,'incoming','incoming-one')
    check(not f.answered and not f.recordings and not f.recording_rows and #f.transfers==1,
        'VC arms without answering the provider or opening a file before the destination rings')
    check(f.variables.openweb_vc_did=='+27210000001' and f.variables.openweb_vc_recording=='true',
        'VC retains the admitted DID and marks only the authorized call')
    f.responses={{cause='SUCCESS',protocol='sip:200'}}
    run(f,'user','200')
    check(f.recordings==1 and not f.recording_rows and not f.premature_recording
        and f.recorded_path=='/fixture recordings/'..f.config.realm..'/vc-recordings/'..f.variables.uuid..'.wav',
        'VC overrides both user preference values and records exactly once under the caller CDR')
    local env=environment(f)
    assert(loadfile(base..'/app/pbx_setup/index.lua','t',env))({'pbx_setup','record_vc'})
    check(f.recordings==1,'Repeated VC answer hook is idempotent')
end
f=fixture();f.variables.sip_network_ip='192.0.2.11';f.variables.sip_to_user='27210000001';f.config.inbound_rules[1].record_all_calls=true
run(f,'incoming','incoming-one')
check(not f.variables.openweb_vc_recording and not f.recordings,'A rejected provider cannot arm VC recording')
f=fixture();f.answered=true;f.config.users['200'].record_calls=true
f.variables.openweb_recording_parent='00000000-0000-4000-a000-000000000011'
local env=environment(f)
local api=env.freeswitch.API()
local execute=api.execute
function api:execute(command,data)
    if data==f.variables.openweb_recording_parent..' openweb_vc_recording' then return 'true' end
    return execute(self,command,data)
end
assert(loadfile(base..'/app/pbx_setup/index.lua','t',env))({'pbx_setup','record_user','200'})
check(not f.recordings and not f.recording_rows,'A shared queue agent skips its user recording on a VC call')
f.source_foreign=true
assert(loadfile(base..'/app/pbx_setup/index.lua','t',env))({'pbx_setup','record_user','200'})
check(f.recordings==1 and #f.recording_rows==1,'Foreign queue caller marker cannot suppress a user recording')
f=fixture();f.variables.sip_network_ip='192.0.2.11';f.variables.sip_to_user='27210000001';run(f,'incoming','incoming-one')
check(#f.transfers==0 and f.hangup=='CALL_REJECTED','Foreign provider IP blocked in runtime')
f=fixture();f.variables.sip_network_ip='192.0.2.10';f.variables.sip_to_user='27210000009';f.variables.destination_number='27210000001';run(f,'incoming','incoming-one')
check(#f.transfers==0,'Native destination cannot override the selected To DID')
f=fixture();f.variables.openweb_provider_origin='true';f.variables.caller_id_number='0990000000';f.variables.sip_auth_username='auth100'
f.config.users['100'].profiles.Available.away={External={outside_inactive=true,all={type='External',number='',external='0123456789'}}};run(f,'user','100')
check(#f.bridges==2,'External forwarding uses forwarding owner department rather than external caller')
f=fixture();f.variables.openweb_provider_origin='true';run(f,'voicemail_login')
check(f.hangup=='CALL_REJECTED','Provider origin cannot become internal by spoofing an auth username after transfer')
local function job(f)assert(loadfile(base..'/app/pbx_setup/jobs.lua','t',environment(f)))();assert(f.released,'Job connection not released')end
f=fixture();job(f)
check(f.agent_dial and #f.bridges==2 and f.job_state=='completed','Agent-first callback retries provider503 and connects')
check(f.bridges[1]:find('origination_caller_id_number=+27210000003',1,true) and f.bridges[2]:find('origination_caller_id_number=+27210000002',1,true),'Callback provider fallback resets route identity')
f=fixture();f.responses[1]={cause='USER_BUSY',protocol='sip:486'};job(f)
check(#f.bridges==1 and f.job_state=='waiting','Busy callback retains bounded job retry without immediate provider fallback')
f=fixture();f.responses[1]={cause='SUCCESS',protocol='sip:200'};job(f)
check(#f.bridges==1 and f.job_state=='completed','Answered callback is not duplicated')
f=fixture();f.gateways[gateway1].enabled='false';job(f)
check(#f.bridges==1 and f.bridges[1]:find(gateway2,1,true),'Callback skips a disabled first provider')
f=fixture();f.gateways[gateway1].enabled='false';f.gateways[gateway2].enabled='false';job(f)
check(not f.agent_dial and #f.bridges==0 and f.job_state=='waiting','Callback waits without ringing an agent when no provider route exists')
f=fixture();for _,trunk in pairs(f.config.trunks) do trunk.headers.ContactUser='$OutboundCallerId' end;run(f)
check(#f.bridges==2 and f.bridges[1]:find('sip_contact_user=+27210000003',1,true) and f.bridges[2]:find('sip_contact_user=+27210000002',1,true),'Ordinary dynamic Contact changes with provider fallback')
check(f.bridges[1]:find(']sofia/external/',1,true) and f.bridges[2]:find(']sofia/external/',1,true),'Dynamic contacts use validated native profile legs')
f=fixture();for _,trunk in pairs(f.config.trunks) do trunk.headers.ContactUser='$OutboundCallerId' end;job(f)
check(#f.bridges==2 and f.job_state=='completed' and f.bridges[2]:find('sip_contact_user=+27210000002',1,true),'Callbacks apply dynamic Contact on backup provider')
f=fixture();f.variables.sip_network_ip='192.0.2.10';f.variables.sip_to_user='27210000001';f.variables.sip_gateway=gateway2;run(f,'incoming','incoming-one')
check(#f.transfers==0 and f.hangup=='CALL_REJECTED','Native gateway binding cannot select another trunk incoming DID')
f=fixture();f.config.users['100'].record_calls=true;f.config.users['100'].record_external_only=true;run(f)
check(f.recordings==1 and #f.recording_rows==1 and f.recording_rows[1].owner=='100','Authenticated outside call records with external-only preference and no duplicate recording')
f=fixture();f.config.users['200'].record_calls=true;f.config.users['200'].record_external_only=true;run(f,'user','200')
check(not f.recordings,'Internal call does not record a recipient with external-only preference')
f=fixture();f.config.users['100'].record_calls=true;f.config.users['200'].record_calls=true
f.responses={{cause='SUCCESS',protocol='sip:200'}};run(f,'user','200')
check(f.recordings==1 and #f.recording_rows==1 and f.recording_rows[1].owner=='100'
    and f.variables.openweb_scope_target=='200' and f.variables.openweb_route_depth=='1',
    'Actual full routing script starts first-owner recording on answer without changing target scope or consuming routing depth')
f=fixture();f.config.users['100'].record_calls=true;f.responses={{cause='NO_ANSWER',protocol='sip:408'}};run(f,'user','200')
check(not f.recordings and not f.recording_rows,
    'Actual full routing script leaves no recording or phantom media row after an unanswered call')
f=fixture();f.responses[1]={cause='NORMAL_CLEARING',protocol='sip:503',answered=true};job(f)
check(#f.bridges==1 and f.job_state=='completed','Answered callback completes without a later duplicate job retry')
f=fixture();f.responses[1]={cause='NO_USER_RESPONSE',protocol='sip:480',received='480'};run(f)
check(#f.bridges==2,'Actual provider480 retries despite Sofia NO_USER_RESPONSE cause')
f=fixture();f.responses[1]={cause='ORIGINATOR_CANCEL',protocol='sip:487',received='487'};run(f)
check(#f.bridges==2,'Actual provider487 retries when the caller remains connected')
f=fixture();f.responses[1]={cause='RECOVERY_ON_TIMER_EXPIRE',protocol='sip:408'};run(f)
check(#f.bridges==1,'Locally generated no-response408 does not redial another provider')
f=fixture();f.responses[1]={cause='RECOVERY_ON_TIMER_EXPIRE',protocol='sip:408',received='408'};job(f)
check(#f.bridges==2 and f.job_state=='completed','Received provider408 retries callback through backup route')
f=fixture();f.mobile_active=true;f.config.users['100'].extension_uuid='mobile-fixture-extension';f.variables.sip_auth_username='owm-0123456789abcdef0123456789abcdef';run(f)
check(#f.bridges==2,'Active mobile credentials use the original user outgoing policy')
f=fixture();f.variables.sip_auth_username='owm-0123456789abcdef0123456789abcdef';run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Removed mobile credentials cannot call even when configuration has no matching extension UUID')
f=fixture();f.mobile_active=true;f.config.users['100'].extension_uuid='other-extension';f.variables.sip_auth_username='owm-0123456789abcdef0123456789abcdef';run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Mobile credentials cannot assume a different configured user')
local function mailbox_fixture()
    local item=fixture()
    item.config.users['200'].voicemail_enabled=true
    for _,reason in ipairs({'NotRegistered','NoAnswer','Busy'}) do
        item.config.users['200'].profiles.Available.available[reason]={internal_inactive=true,all={type='VoiceMail',number='200'}}
    end
    return item
end
f=mailbox_fixture();f.offline=true;run(f,'user','200')
check(#f.bridges==0 and f.answers==1 and f.voicemail and f.voicemail.id=='200' and f.voicemail.action=='save',
    'Offline extension starts the native voicemail recording action instead of answering and immediately returning')
check(f.voicemail.domain==domain and f.voicemail.realm==config.realm,'Voicemail keeps the called tenant domain')
local voicemail_call=f.voicemail
for _,cause in ipairs({'NO_ANSWER','USER_BUSY'}) do
    f=mailbox_fixture();f.responses={{cause=cause,protocol='sip:480'}};run(f,'user','200')
    check(#f.bridges==1 and f.voicemail and f.voicemail.action=='save' and f.voicemail.id=='200',
        cause..' forwarding reaches the called user mailbox recording action')
end
f=mailbox_fixture();f.config.users['200'].voicemail_enabled=false;f.offline=true;run(f,'user','200')
check(not f.voicemail and not f.answers and f.hangup=='NO_ANSWER','Disabled voicemail is not answered or recorded')
f=fixture();f.config.users['100'].voicemail_enabled=true;run(f,'voicemail_login')
check(f.voicemail and f.voicemail.action=='check' and f.voicemail.id=='100','Mailbox login retains the native own-mailbox management action without a PIN')

-- Run the actual native dispatcher, replacing database/audio/filesystem I/O.
-- This catches a producer/consumer action mismatch rather than merely asserting
-- the wrapper string. No recordings, notifications or database rows are created.
local function native_voicemail(call)
    local result={greetings=0,recordings=0,inserts=0,notifications=0,emails=0}
    local vars={voicemail_id=call.id,voicemail_action=call.action,domain_uuid=call.domain,domain_name=call.realm,
        uuid='00000000-0000-4000-a000-000000000040',caller_id_name='Synthetic Caller',caller_id_number='100'}
    local s={}
    function s:ready()return true end
    function s:getVariable(key)return vars[key]end
    function s:setVariable(key,value)vars[key]=value end
    function s:answer()end
    function s:sleep()end
    function s:execute()end
    function s:setInputCallback()end
    local db={}
    function db:query(sql,params,callback)
        if sql:find('INSERT INTO v_voicemail_messages',1,true) then
            assert(params.domain_uuid==call.domain and params.voicemail_uuid=='00000000-0000-4000-a000-000000000041','Wrong voicemail destination')
            result.inserts=result.inserts+1
        elseif sql:find('FROM v_voicemails',1,true) and sql:find('voicemail_enabled = true',1,true) then
            assert(not sql:find('voicemail_password',1,true),'Native mailbox lookup still reads a retired PIN')
            assert(params.domain_uuid==call.domain and params.voicemail_id==call.id,'Wrong mailbox lookup')
            callback({voicemail_uuid='00000000-0000-4000-a000-000000000041',voicemail_mail_to='',voicemail_local_after_forward='true'})
        elseif sql:find('SELECT voicemail_id FROM',1,true) then callback({voicemail_id=call.id})
        end
    end
    function db:release()result.released=true end
    local fake_os=setmetatable({time=function()return f.now end},{__index=os})
    local env=setmetatable({os=fake_os,session=s,argv={'voicemail'},debug={},temp_dir='/nonexistent-fixture-storage',os={remove=function()error('Unexpected filesystem deletion')end}}, {__index=_G})
    env.freeswitch={API=function()return {execute=function(_,cmd)return cmd=='strepoch' and '123' or 'fixture-time'end}end,consoleLog=function()end}
    env.settings=function()return {switch={voicemail={dir='/nonexistent-fixture-storage'}},voicemail={storage_type={text='file'}}}end
    env.play_greeting=function()result.greetings=result.greetings+1 end
    env.record_message=function()result.recordings=result.recordings+1;env.message_length=5;env.start_epoch=123 end
    env.file_size=function()return 8000 end
    env.file_exists=function()return false end
    env.mkdir=function()end
    env.message_waiting=function()result.notifications=result.notifications+1 end
    env.send_email=function()result.emails=result.emails+1 end
    env.require=function(name)
        if name=='resources.functions.database' then return {new=function()return db end}end
        if name:match('^resources%.functions%.') or name:match('^app%.voicemail%.resources%.functions%.') then return {} end
        error('Unexpected native voicemail dependency '..name)
    end
    assert(loadfile('app/switch/resources/scripts/app/voicemail/index.lua','t',env))()
    return result
end
local saved=native_voicemail(voicemail_call)
check(saved.greetings==1 and saved.recordings==1,'Routed offline voicemail executes the actual native greeting and recording dispatcher')
check(saved.inserts==1 and saved.notifications==1 and saved.emails==1 and saved.released,
    'Native voicemail recording reaches message indexing and notification dispatch without live I/O')
local invalid=copy(voicemail_call);invalid.action='leave';local ignored=native_voicemail(invalid)
check(ignored.greetings==0 and ignored.recordings==0 and ignored.inserts==0 and ignored.released,
    'Regression fixture reproduces the old unsupported action returning without a greeting or message')
local function plan(f,number)
    local env=environment(f);env.argv={domain,'100',number or '0123456789'}
    assert(loadfile(base..'/app/pbx_setup/core_call_plan.lua','t',env))();return f.output
end
f=fixture();local explanation=plan(f)
check(explanation.registered and explanation.provider=='one' and explanation.routes[1].number=='+27123456789','First-call plan uses ordinary caller restrictions, registration and rewritten provider route')
f=fixture();f.gateways[gateway1].enabled='false';check(plan(f).provider=='two','First-call plan identifies available ordered backup rather than disabled primary')
f=fixture();check(plan(f,'300').error~=nil,'First-call test cannot call an internal queue as an outside number')
f=fixture();f.config.calling_rules={emergency_numbers={'112'},emergency_routes={{trunk_id='one'}}};check(plan(f,'112').error~=nil,'First-call wizard rejects emergency numbers')
f=fixture();f.active=false;check(plan(f).error~=nil,'Suspended tenant cannot produce a first-call plan')
local function first_test(f)
    local env=environment(f);env.argv={domain,'one','100','0123456789','00000000-0000-4000-a000-000000000061'}
    assert(loadfile(base..'/app/pbx_setup/core_call_test.lua','t',env))()
end
f=fixture();first_test(f);check(not f.agent_dial,'First-call worker cannot execute an unclaimed or replayed audit request')
f=fixture();f.audit_claim=true;first_test(f)
check(f.agent_dial and f.agent_dial:find('absolute_timeout=180',1,true) and f.agent_dial:find('}sofia/',1,true) and f.audit_result=='finished','First-call worker bounds lifetime and calls one registered phone before ordinary outbound handling')
f=fixture();f.audit_claim=true;f.gateways[gateway1].enabled='false';first_test(f);check(not f.agent_dial and f.audit_result=='failed','Changed provider selection prevents first-call worker ringing a phone')
local function dynamic_provider()
    local value=fixture();value.config.trunks.one.headers.ContactUser='$OutboundCallerId'
    value.config.outbound_rules[1].routes={value.config.outbound_rules[1].routes[1]}
    value.gateways[gateway1].register='true';value.gateways[gateway1].state='REGED'
    value.gateways[gateway1].from_user='fixture-auth';value.gateways[gateway1].username='fixture-auth'
    value.gateways[gateway1].outbound_proxy='edge.example.invalid:5060'
    return value
end
f=dynamic_provider();explanation=plan(f)
check(explanation.provider=='one' and explanation.routes[1].available and not explanation.error,
    'Read-only plan accepts owned REGED dynamic-Contact provider with native routing fields')
f=dynamic_provider();f.audit_claim=true;first_test(f)
check(f.agent_dial and f.audit_result=='finished',
    'Claimed first-call worker accepts the same dynamic-Contact provider as ordinary runtime')
for _,from_user in ipairs({'fixture-from',''}) do
    f=dynamic_provider();f.config.trunks.one.headers.FromUserPart='$AuthID';f.gateways[gateway1].from_user=from_user
    check(plan(f).provider=='one','Dynamic-Contact plan retains native From identity or username fallback')
    f.audit_claim=true;first_test(f)
    check(f.agent_dial and f.audit_result=='finished','Dynamic-Contact worker retains native authenticated From identity')
end
for _,invalid in ipairs({'disabled','foreign','unregistered','down','missing_proxy','missing_profile','bad_transport','invalid_auth'}) do
    local function broken()
        local value=dynamic_provider();local native=value.gateways[gateway1]
        if invalid=='disabled' then native.enabled='false'
        elseif invalid=='foreign' then native.domain='00000000-0000-4000-a000-000000000099'
        elseif invalid=='unregistered' then native.state='NOREG'
        elseif invalid=='down' then native.status='DOWN'
        elseif invalid=='missing_proxy' then native.proxy=nil
        elseif invalid=='missing_profile' then native.profile=nil
        elseif invalid=='bad_transport' then native.register_transport='invalid'
        else value.config.trunks.one.headers.FromUserPart='$AuthID';native.from_user='';native.username='invalid auth' end
        return value
    end
    f=broken();explanation=plan(f)
    check(not explanation.provider and explanation.routes[1].available==false and explanation.error,
        'Dynamic-Contact plan refuses '..invalid..' native provider')
    f=broken();f.audit_claim=true;first_test(f)
    check(not f.agent_dial and f.audit_result=='failed',
        'Dynamic-Contact worker refuses '..invalid..' before ringing a phone')
end
f=dynamic_provider();f.audit_claim=true;f.config.users['100'].enabled=false;first_test(f)
check(not f.agent_dial and f.audit_result=='failed','Dynamic-Contact worker retains enabled caller requirement')
f=dynamic_provider();f.audit_claim=true;f.active=false;first_test(f)
check(not f.agent_dial and f.audit_result=='failed','Dynamic-Contact worker retains active tenant requirement')
local function after_hours(flag)
    local value=fixture();value.clock='1_19:07_2026-10-19'
    local target=value.config.users['200'];value.config.users['200']=nil;value.config.users['1050']=target
    target.number='1050';target.auth_id='auth1050';target.auto_status='3';target.internal_after_hours=flag;target.voicemail_enabled=false
    target.hours={hours={type='OfficeHours'},office='ProceedWithNoExceptions..',outside='ProceedWithNoExceptions..',holiday='ProceedWithNoExceptions..',['break']='ProceedWithNoExceptions..'}
    target.profiles.Available.name='Available';target.profiles.Available.disable_ring_groups=false
    for _,status in ipairs({'Away','Do Not Disturb','Out of office'}) do
        target.profiles[status]={name=status,timeout=20,disable_ring_groups=true,available={},away={
            Internal={outside_inactive=true,all={type='VoiceMail',number='1050'}},
            External={outside_inactive=true,all={type='VoiceMail',number='1050'}}}}
    end
    local department=value.config.departments[1];department.members[#department.members+1]={number='1050',primary=true}
    department.hours={type='SpecificHours',periods={{day=1,start='08:00',['end']='17:00'}}}
    value.responses={{cause='SUCCESS',protocol='sip:200'}}
    return value
end
-- Explicit company office-hour routes use the same actual run_user entry as ordinary calls.
local function company_routing(flag)
    local value=after_hours(flag)
    value.config.users['1050'].office_routing={enabled=true,
        office={type='Extension',number='100',external=''},outside={type='None',number='',external=''}}
    return value
end
f=company_routing(false);f.clock='1_09:00_2026-10-19';run(f,'user','1050')
check(#f.transfers==1 and f.transfers[1].number=='100' and #f.bridges==0,'Open office uses the explicitly selected user destination before normal ringing')
f=company_routing(false);run(f,'user','1050')
check(#f.transfers==0 and #f.bridges==0 and f.hangup=='NORMAL_CLEARING','Closed office uses its separate end-call destination')
f=company_routing(true);run(f,'user','1050')
check(#f.bridges==1 and f.bridges[1]:find('user/auth1050@',1,true),'Existing authenticated internal after-hours exception still rings with explicit company routing enabled')
f=company_routing(true);f.variables.openweb_provider_origin='true';run(f,'user','1050')
check(#f.bridges==0 and f.hangup=='NORMAL_CLEARING','Provider-origin calls cannot bypass explicit closed-office routing')
f=company_routing(false);f.config.users['1050'].office_routing.enabled=false;run(f,'user','1050')
check(#f.bridges==0 and f.hangup=='NO_ANSWER','Disabling explicit company routes restores the exact legacy after-hours behavior')
f=company_routing(false);f.config.departments[1].hours={type='SpecificHours',periods={{day=1,start='22:00',['end']='02:00'}}};f.clock='2_01:30_2026-10-20';run(f,'user','1050')
check(#f.transfers==1 and f.transfers[1].number=='100','Actual user route follows an overnight company schedule into the next day')
f=company_routing(false);f.config.departments[1].hours={type='SpecificHours',periods={{day=1,start='22:00',['end']='02:00'}}};f.clock='2_02:00_2026-10-20';run(f,'user','1050')
check(#f.transfers==0 and f.hangup=='NORMAL_CLEARING','Actual overnight route closes exactly at the end boundary')
f=company_routing(false);f.config.departments[1].hours={type='AllHours',periods={}};run(f,'user','1050')
check(#f.transfers==1 and f.transfers[1].number=='100','Deleting company hours to Always Open selects the saved in-office destination')
f=company_routing(false);f.config.departments={};run(f,'user','1050')
check(#f.bridges==1 and f.bridges[1]:find('user/auth1050@',1,true),'A removed company membership does not strand an otherwise available user')
for _,preference in ipairs({{}, {flag=false},{flag='true'},{flag=1}}) do
    f=after_hours(preference.flag);run(f,'user','1050')
    check(#f.bridges==0 and f.hangup=='NO_ANSWER','Default, false or nonboolean preference retains original1050 after-hours voicemail-disabled refusal')
end
f=after_hours(true);run(f,'user','1050')
check(#f.bridges==1 and f.bridges[1]:find('user/auth1050@',1,true) and not f.voicemail,
    'Authenticated direct internal call rings opted-in1050 after hours despite automatic status and disabled voicemail')
for _,origin in ipairs({'raw_caller_id','provider_transfer','foreign_realm','disabled_auth_user'}) do
    f=after_hours(true);f.variables.openweb_call_internal='true';f.variables['sip_h_X-OpenWeb-Internal']='true'
    if origin=='raw_caller_id' then f.variables.sip_auth_username=nil;f.variables.caller_id_number='100'
    elseif origin=='provider_transfer' then f.variables.openweb_provider_origin='true'
    elseif origin=='foreign_realm' then f.variables.sip_auth_realm='foreign.example.invalid'
    else f.config.users['100'].enabled=false end
    run(f,'user','1050')
    check(#f.bridges==0 and f.hangup=='NO_ANSWER','Untrusted '..origin..' cannot bypass external after-hours policy with caller/header hints')
end
for _,status in ipairs({'Away','Do Not Disturb'}) do
    f=after_hours(true);f.config.users['1050'].profile=status;run(f,'user','1050')
    check(#f.bridges==0 and f.hangup=='NO_ANSWER','Direct-internal opt-in preserves manual '..status..' forwarding')
end
f=after_hours(true);f.config.users['1050'].profile='Away';f.config.users['1050'].mobile_temporary={target='Away',previous='Available',expires=f.now+60};run(f,'user','1050')
check(#f.bridges==0 and f.hangup=='NO_ANSWER','Direct-internal opt-in preserves an active temporary status')
f=after_hours(true);f.config.users['1050'].profile='Away';f.config.users['1050'].mobile_temporary={target='Away',previous='Available',expires=f.now-1};run(f,'user','1050')
check(#f.bridges==1 and f.bridges[1]:find('user/auth1050@',1,true),'Expired temporary status restores Available and then permits opted-in direct internal ringing')
f=after_hours(true);f.config.users['1050'].hours.outside='Extension.100.';run(f,'user','1050')
check(#f.bridges==0 and f.transfers[1] and f.transfers[1].number=='100','Explicit user office route still precedes the internal automatic-profile exception')
f=after_hours(true);f.config.ring_groups={{number='400',uuid='fixture-group',strategy='RingAll',timeout=10,members={{number='1050'}},destination={type='VoiceMail',number='1050'}}};run(f,'group','400')
check(#f.bridges==0 and f.hangup=='NO_ANSWER','Ring-group member selection keeps ordinary after-hours profile despite direct-internal opt-in')
f=after_hours(true);f.config.departments[1].members[#f.config.departments[1].members+1]={number='300',primary=true};f.config.queues[1].hours={hours={type='OfficeHours'},outside='VoiceMail.1050.'};run(f,'queue','300')
check(#f.bridges==0 and #f.waits==0 and f.hangup=='NO_ANSWER','Queue office route remains closed before any waiting or agent offer')
local ordinary_outbound
for _,flag in ipairs({false,true}) do
    f=after_hours(flag);f.variables.sip_auth_username='auth1050';run(f)
    check(#f.bridges==1 and f.bridges[1]:find('sofia/gateway/',1,true),'The opted-in users own outbound call still follows the ordinary gateway path')
    if flag then check(f.bridges[1]==ordinary_outbound,'Preference changes no outbound leg or provider identity') else ordinary_outbound=f.bridges[1] end
end
local function agent(f)
    f.config.users['100'].extension_uuid='00000000-0000-4000-a000-000000000062'
    f.variables.openweb_agent_number='100';f.variables.openweb_queue_number='300';f.variables.loopback_leg=f.variables.loopback_leg or 'B'
    f.variables.other_loopback_leg_uuid='00000000-0000-4000-a000-000000000063';f.variables.openweb_queue_source=f.variables.openweb_queue_source or '00000000-0000-4000-a000-000000000064'
    assert(loadfile(base..'/app/pbx_setup/core_agent.lua','t',environment(f)))()
end
f=fixture();f.push_configured=true;agent(f)
check(#f.bridges==1 and #f.wake_targets==1 and f.wake_targets[1]==f.config.users['100'].extension_uuid,'Native queue wrapper wakes and rings only the selected assigned agent')
check(f.bridges[1]:find('user/auth100@',1,true) and not f.voicemail and f.variables.openweb_mobile_wake_targets==f.config.users['100'].extension_uuid,'Selected queue delivery keeps cancellable target identity and bypasses user voicemail forwarding')
for _,change in ipairs({'source_foreign','source_gone'}) do f=fixture();f[change]=true;agent(f);check(#f.bridges==0 and not f.wake_targets,'Queue wrapper rejects '..change..' source before any push') end
f=fixture();f.source_queue='999';agent(f);check(#f.bridges==0,'Queue wrapper rejects another queue caller')
f=fixture();f.variables.loopback_leg='A';agent(f);check(#f.bridges==0,'Ordinary SIP or wrong loopback leg cannot invoke selected-agent delivery')
f=fixture();f.config.users['100'].profiles.Available.away={External={all={type='VoiceMail',number='100'}}};f.config.users['100'].profiles.Available.queue_status='0';agent(f);check(#f.bridges==0 and not f.voicemail,'Explicit queue logout prevents stale selected-agent delivery')
f=fixture();f.config.users['100'].profiles.Available.away={External={all={type='VoiceMail',number='100'}}};f.config.users['100'].queue_status='LoggedOut';agent(f);check(#f.bridges==1 and not f.voicemail,'Explicit profile login rings the queue phone directly without personal forwarding')
f=fixture();f.config.queues[1].members[1].supervisor_break=true;agent(f);check(#f.bridges==0 and not f.wake_targets,'Supervisor break prevents selected-agent push')
f=fixture();f.variables.openweb_callback_job='00000000-0000-4000-a000-000000000030';agent(f);check(#f.bridges==0,'Expired or unclaimed callback cannot wake an agent')
f=fixture();f.variables.openweb_callback_job='00000000-0000-4000-a000-000000000030';f.callback_claim=true;agent(f);check(#f.bridges==1,'Current owned callback lease allows selected-agent delivery')
f=fixture();f.variables.cc_member_session_uuid='00000000-0000-4000-a000-000000000065';agent(f)
check(f.bridges[1]:find(f.variables.cc_member_session_uuid,1,true) and not f.bridges[1]:find(f.variables.openweb_queue_source,1,true),'Queue answer accounting uses native selected member rather than stale shared contact caller')
f=fixture();f.variables.cc_member_session_uuid='invalid';agent(f);check(#f.bridges==0,'Invalid native selected member never falls back to a stale shared caller')
local contact_module=assert(loadfile(base..'/app/pbx_setup/core_agent_contact.lua'))()
local dial=contact_module.dial(domain,config.realm,{number='100'},{number='300',ring_timeout=10},'${uuid}',nil,'${openweb_call_internal}')
check(dial and dial:find('openweb_queue_source=${uuid}',1,true) and dial:find('openweb_call_internal=${openweb_call_internal}',1,true),'Shared push contact defers caller identity and recording origin to native member expansion')
check(not contact_module.dial(domain,config.realm,{number='100'},{number='300',ring_timeout=10},'${arbitrary}'),'Native contact refuses arbitrary variable interpolation')
f=fixture();f.config.ring_groups={{number='400',uuid='fixture-group',strategy='Hunt',timeout=7,members={{number='100'},{number='200'}},destination={type='Extension',number='200'}}};f.responses={{cause='NO_ANSWER'},{cause='SUCCESS'}};f.variables.call_timeout='1';run(f,'group','400')
check(#f.bridges==2 and f.bridges[1]:find('user/auth100@',1,true) and f.bridges[2]:find('user/auth200@',1,true),'Ordered ring group reaches the next member only after the first unanswered attempt')
check(f.bridge_timeouts[1]=='7' and f.bridge_timeouts[2]=='7' and #f.transfers==0,'Ordered ring group keeps each bounded ring window and stops after answer')
f=fixture();f.config.ring_groups={{number='400',uuid='fixture-group',strategy='RingAll',timeout=9,members={{number='100'},{number='200'}},destination={type='Extension',number='200'}}};f.variables.call_timeout='1';f.responses={{cause='SUCCESS'}};run(f,'group','400')
check(#f.bridges==1 and f.bridges[1]:find('user/auth100@',1,true) and f.bridges[1]:find(',[',1,true) and f.bridges[1]:find('user/auth200@',1,true) and f.bridge_timeouts[1]=='9','Simultaneous ring group shares one bounded attempt despite inherited timeout')
for _,already_answered in ipairs({false,true}) do
    f=fixture();f.answered=already_answered;f.variables.ringback='local_stream://old-ringback';f.variables.transfer_ringback='local_stream://openweb';f.variables.hold_music='custom-hold-music';f.variables.ignore_early_media='false'
    f.config.ring_groups={{number='400',uuid='fixture-group',strategy='RingAll',timeout=9,members={{number='100'},{number='200'}},destination={type='Queue',number='300'}}}
    f.responses={{cause='NO_ANSWER'}};f.capacity_full=true;run(f,'group','400')
    local audio=f.bridge_audio[1]
    check(audio.ringback:find('400,450',1,true) and audio.transfer_ringback==audio.ringback,'Direct and already answered ring-group offers replace inherited music with ringing')
    check(f.bridge_ignore_early_media[1]=='true' and audio.hold_music=='custom-hold-music','A member cannot replace group ringing with early-media music; held-call music remains unchanged')
    check(f.variables.ringback=='local_stream://old-ringback' and f.variables.transfer_ringback=='local_stream://openweb' and f.variables.ignore_early_media=='false','No-answer destination receives the original media policy after a group offer')
end
f=fixture();f.channels={rows={{uuid='busy-leg',presence_id='auth200@'..config.realm}}};f.config.users['200'].profiles.Available.available.Busy={internal_inactive=true,all={type='Extension',number='100'}};run(f,'user','200')
check(#f.bridges==0 and f.transfers[1].number=='100','PBX busy detection forwards before originating a second call')
f=fixture();f.channels={rows={{uuid='busy-leg',presence_id='auth200@'..config.realm}}};f.config.users['200'].profiles.Available.busy_detection='UsePhoneStatus';f.responses={{cause='SUCCESS'}};run(f,'user','200')
check(#f.bridges==1,'Phone-status busy detection leaves call waiting/rejection to the handset')
for _,mode in ipairs({'disabled','request','offer'})do
 f=fixture();f.config.queues[1].callback_mode=mode;f.config.queues[1].callback_after=3;run(f,'queue','300')
 check(f.now==1010 and f.transfers[1].number=='200','Queue '..mode..' falls back at the original ten-second deadline')
 check(f.queue_finished==1 and f.variables.openweb_queue_limit_token=='' and f.variables.cc_exit_keys=='','Queue '..mode..' leaves one finished visit and no live guard')
 if mode=='offer' then check(#f.waits==2 and f.waits[1].seconds==3 and f.waits[2].seconds==7,'Declined callback offer cannot restart the native max wait')end
end
f=fixture();f.config.queues[1].callback_mode='automatic';f.config.queues[1].callback_after=3;run(f,'queue','300')
check(f.now==1003 and f.callback_created and f.callback_created.target=='100' and f.hangup=='NORMAL_CLEARING','Automatic callback is saved at the timed offer deadline')
f=fixture();f.config.queues[1].callback_mode='offer';f.config.queues[1].callback_after=8;f.prompt_delay=2;run(f,'queue','300')
check(f.prompt_timeout==2000 and f.now==1010 and #f.waits==1,'Callback prompt is capped by the original remaining wait budget')
f=fixture();f.config.queues[1].callback_mode='disabled';f.wait_answer=true;run(f,'queue','300')
check(f.now==1002 and #f.transfers==0 and f.hangup=='NORMAL_CLEARING','Answered queue call completes without timeout forwarding')
f=fixture();f.wait_error=true;run(f,'queue','300')
check(f.queue_finished==1 and f.variables.openweb_queue_limit_token=='' and f.hangup=='NORMAL_TEMPORARY_FAILURE','Native queue exception cancels its scheduled guard and closes the durable visit')
f=fixture();f.capacity_full=true;run(f,'queue','300');check(#f.waits==0 and f.transfers[1].number=='200','Full queue routes without starting any agent or timer')
f=fixture();f.config.queues[1].strategy='HuntRandomStart';f.config.queues[1].polling_mode='random_start';f.config.queues[1].callback_mode='offer';f.config.queues[1].callback_after=3;run(f,'queue','300')
check(#f.waits==2 and f.waits[1].cursor==f.waits[2].cursor and f.variables.cc_last_agent_tier_position=='','Random-start cursor belongs to one caller and survives callback slices until cleanup')
local function guard(f)
 local env=environment(f);assert(loadfile(base..'/app/pbx_setup/index.lua','t',env))({'pbx_setup','queue_limit',domain,'300',f.variables.uuid,'00000000-0000-4000-a000-000000000088'})
 for _,v in ipairs(f.api_calls)do if v.command=='uuid_recv_dtmf' then return v end end
end
f=fixture();f.variables.openweb_queue_limit_token='00000000-0000-4000-a000-000000000088';f.variables.openweb_queue_waiting='true';check(guard(f).data==f.variables.uuid..' D','Scheduled deadline exits only the owned currently waiting caller')
for _,change in ipairs({'source_foreign','source_gone','answered','found','stale'})do
 f=fixture();f.variables.openweb_queue_limit_token='00000000-0000-4000-a000-000000000088';f.variables.openweb_queue_waiting='true'
 if change=='answered' then f.variables.cc_agent_bridged='true' elseif change=='found' then f.variables.cc_agent_found='true' elseif change=='stale' then f.variables.openweb_queue_limit_token='old-visit' else f[change]=true end
 check(not guard(f),'Scheduled guard refuses '..change..' caller')
end
f=fixture();f.config.queues[1].callback_mode='automatic';f.config.queues[1].callback_after=3;f.intro_delay=4;run(f,'queue','300');check(f.now==1004 and f.callback_created and #f.waits==0,'An introduction crossing the callback threshold saves the due job before starting another wait')
f=fixture();f.intro_digit='2';f.intro_delay=2;run(f,'queue','300')
check(f.callback_created and f.callback_created.target=='100' and f.callback_created.internal=='true' and f.callback_created.request=='call/'..f.variables.uuid and f.hangup=='NORMAL_CLEARING' and #f.waits==0,'Early invitation key uses the owned internal caller and existing durable request path')
check(f.intro_args[1]==1 and f.intro_args[2]==1 and f.intro_args[3]==1 and f.intro_args[4]==1 and f.intro_args[5]=='D' and f.intro_args[7]=='' and f.intro_args[8]=='^2$' and f.intro_args[9]=='' and f.intro_args[10]==1,'Invitation uses one bounded native digit read without a separate post-prompt listening window')
check(f.queue_callback==1 and f.queue_finished==1 and f.variables.openweb_queue_limit_token=='' and f.variables.cc_exit_keys=='','Early callback marks one callback visit and clears its live deadline guard')
for _,digit in ipairs({'','9','D'})do
 f=fixture();f.intro_digit=digit;f.intro_delay=4;run(f,'queue','300')
 check(not f.callback_created and f.now==1010 and #f.waits==1 and f.waits[1].seconds==6,'No or invalid invitation key '..digit..' preserves the original queue deadline')
end
for _,reason in ipairs({'disabled','invalid_caller'})do
 f=fixture();f.intro_digit='2'
 if reason=='disabled' then f.config.queues[1].callback_mode='disabled' else f.variables.sip_auth_username=nil;f.variables.caller_id_number='anonymous' end
 run(f,'queue','300');check(not f.callback_created and not f.intro_reads,'Invitation cannot create a callback for '..reason)
end
f=fixture();f.intro_digit='2';f.callback_refused=true;f.intro_delay=2;run(f,'queue','300')
check(not f.callback_created and f.now==1010 and f.transfers[1].number=='200','Refused callback capacity continues through the bounded normal queue fallback')
f=fixture();f.intro_digit='2';f.callback_refused=true;f.callback_existing=true;run(f,'queue','300')
check(not f.callback_created and f.callback_lookup.domain==domain and f.callback_lookup.queue=='300' and f.callback_lookup.target=='100' and f.hangup=='NORMAL_CLEARING','Early duplicate request reuses only the same owned queue target without a second insert')
f=fixture();f.intro_delay=12;f.intro_digit='2';f.variables.cc_agent_bridged='true';f.variables.cc_agent_found='true';f.variables.cc_exit_key='2';f.variables.cc_exit_keys='old';run(f,'queue','300')
check(f.intro_visit_state[1]=='false' and f.intro_visit_state[2]=='false' and f.intro_visit_state[3]=='' and f.intro_visit_state[4]=='','Invitation guard starts with this queue visit flags, clearing a stale earlier bridge and exit')
check(not f.callback_created and f.now==1010 and #f.waits==0 and f.transfers[1].number=='200','An overlong introduction terminates at the original deadline without saving a late key')
local queue_runtime=assert(loadfile(base..'/app/pbx_setup/queue_runtime.lua'))()
local calls={};local native={execute=function(_,_,data)
 calls[#calls+1]=data
 if data:match('^agent list ')then return 'name|state|status|\n'..config.queues[1].members[1].agent_uuid..'|Receiving|On Break|'end
 if data:match('^tier add ')then return '-ERR Tier already exist!\n'end
 if data:match('^queue list tiers ')then return 'queue|agent|state|level|position\n300@'..config.realm..'|'..config.queues[1].members[1].agent_uuid..'|Active Inbound|1|1\n+OK\n'end
 return '+OK'
end}
queue_runtime.ensure(native,config,config.queues[1],domain,function()error('Existing contact must stay intact')end)
local mutation=false;for _,v in ipairs(calls)do if v:match('^queue load')or v:match('^agent set')or v:match('^agent add')then mutation=true end end
check(not mutation,'Queue initialization preserves existing active/paused agent contact, state, metrics and wrap-up')
calls={};native.execute=function(_,_,data)
 calls[#calls+1]=data
 if data:match('^agent list ')then return '-ERR Agent not found!'end
 if data:match('^agent add ')then return '-ERR Agent already exist!'end
 if data:match('^tier add ')then return '-ERR Tier already exist!'end
 if data:match('^queue list tiers ')then return 'queue|agent|state|level|position\n300@'..config.realm..'|'..config.queues[1].members[1].agent_uuid..'|Ready|1|1\n+OK\n'end
 return '+OK'
end
local created=queue_runtime.ensure(native,config,config.queues[1],domain,function()error('Concurrent winner owns initialization')end)
check(not next(created) and #calls==4,'Concurrent creation winner is never overwritten or globally reloaded')
local function status_sync(f)
 local env=environment(f);env.argv={domain,'100'};assert(loadfile(base..'/app/pbx_setup/mobile_state.lua','t',env))()
 local status;for _,v in ipairs(f.api_calls)do if v.command=='callcenter_config' then status=v.data end end;return status
end
f=fixture();f.config.users['100'].queue_status='LoggedOut';check(status_sync(f):find("'Available'",1,true),'Periodic status synchronization honors explicit profile queue login')
f=fixture();f.config.queues[1].members[1].status='LoggedOut';check(status_sync(f):find("'Logged Out'",1,true),'Periodic profile login never rejoins a queue the user left')
f=fixture();f.config.queues[1].members[1].supervisor_break=true;check(status_sync(f):find("'On Break'",1,true),'Periodic synchronization preserves supervisor pause')
f=fixture();f.reserved=true;check(status_sync(f):find("'On Break'",1,true),'Periodic synchronization preserves a callback reservation')
f=fixture();f.active=false;check(status_sync(f):find("'Logged Out'",1,true),'Suspension always wins over explicit profile queue login')
f=fixture();f.native_foreign=true;check(not status_sync(f),'Periodic synchronization never changes a foreign native agent UUID')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.responses={{cause='SUCCESS'}};run(f,'user','100')
check(#f.bridges==1 and f.bridges[1]:find('user/auth100@',1,true) and f.bridges[1]:find('pbx_setup mobile 100',1,true),'Personal RingMyMobile parallels the registered phone with a guarded mobile leg')
f=fixture();f.offline=true;f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.responses={{cause='SUCCESS'}};run(f,'user','100')
check(#f.bridges==1 and not f.bridges[1]:find('user/auth100@',1,true) and f.bridges[1]:find('pbx_setup mobile 100',1,true),'Mobile-only personal delivery bypasses NotRegistered forwarding when an ordinary route is healthy')
f=fixture();f.offline=true;f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.gateways[gateway1].enabled='false';f.gateways[gateway2].enabled='false';run(f,'user','100')
check(#f.bridges==0,'Offline mobile-only user never sends a call through disabled providers')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.config.ring_groups={{number='400',uuid='group',strategy='Hunt',timeout=8,members={{number='100'}},destination={type='None'}}};f.responses={{cause='SUCCESS'}};run(f,'group','400')
check(f.bridges[1]:find('user/auth100@',1,true) and f.bridges[1]:find('pbx_setup mobile 100',1,true),'Each ordered group member rings its phone and mobile together')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';run(f,'queue','300')
local wrapped=false;for _,v in ipairs(f.api_calls)do if v.data and v.data:find('agent set contact',1,true) and v.data:find('core_agent.lua',1,true)then wrapped=true end end
check(wrapped,'Queue RingMyMobile uses only the selected-agent wrapper, even without Web Push')
f=fixture();f.offline=true;f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';agent(f)
check(#f.bridges==1 and not f.voicemail and f.bridges[1]:find('pbx_setup mobile 100',1,true),'Selected queue mobile-only delivery bypasses personal voicemail')
f=fixture();f.variables.call_timeout='1';agent(f);check(f.bridge_timeouts[1]=='10','Selected-agent ringing overrides an inherited caller timeout')
for _,change in ipairs({'wrong_leg','source_foreign','source_gone','disabled'})do
 f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.variables.loopback_leg='B';f.variables.other_loopback_leg_uuid='00000000-0000-4000-a000-000000000063';f.variables.openweb_mobile_source='00000000-0000-4000-a000-000000000064';f.variables.openweb_mobile_timeout='9'
 if change=='wrong_leg'then f.variables.loopback_leg='A' elseif change=='disabled'then f.config.users['100'].enabled=false else f[change]=true end
 run(f,'mobile','100');check(#f.bridges==0,'Mobile helper rejects '..change..' before provider dialing')
end
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.variables.loopback_leg='B';f.variables.other_loopback_leg_uuid='00000000-0000-4000-a000-000000000063';f.variables.openweb_mobile_source='00000000-0000-4000-a000-000000000064';f.variables.openweb_mobile_timeout='9';run(f,'mobile','100')
check(#f.bridges==2 and f.bridge_timeouts[1]=='9' and f.bridge_timeouts[2]=='9','Mobile helper uses ordinary ordered provider failover within one bounded ringing window')
f=fixture();f.owned_aliases={'phone.fixture.invalid'};f.config.sip_domains={'phone.fixture.invalid'};f.variables.sip_auth_realm='phone.fixture.invalid';run(f)
check(#f.bridges==2 and f.variables.call_direction=='outbound','Database-owned alias authenticates the canonical user and preserves ordinary outbound policy')
f=fixture();f.owned_aliases={'phone.fixture.invalid'};f.config.sip_domains={'foreign.fixture.invalid'};run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Unowned saved alias cannot authorize any contact or call')
f=fixture();f.owned_aliases={'phone.fixture.invalid'};f.variables.sip_auth_realm='foreign.fixture.invalid';run(f)
check(#f.bridges==0 and f.hangup=='CALL_REJECTED','Foreign authentication realm never grants canonical outbound identity')
f=fixture();f.owned_aliases={'phone.fixture.invalid'};f.config.sip_domains={'phone.fixture.invalid'};f.channels={rows={{uuid='owned-alias-leg',presence_id='auth200@phone.fixture.invalid'}}};f.config.users['200'].profiles.Available.available.Busy={internal_inactive=true,all={type='Extension',number='100'}};run(f,'user','200')
check(#f.bridges==0 and f.transfers[1].number=='100','Busy detection includes the exact database-owned alias identity')
f=fixture();f.owned_aliases={'phone.fixture.invalid'};f.channels={rows={{uuid='foreign-leg',presence_id='auth200@foreign.fixture.invalid'}}};f.responses={{cause='SUCCESS'}};run(f,'user','200')
check(#f.bridges==1,'Foreign alias presence cannot make an owned phone busy')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.config.users['100'].profiles.Available.available.NoAnswer={internal_inactive=true,all={type='Extension',number='200'}};f.responses={{cause='NO_ANSWER',protocol='sip:480'}};run(f,'user','100')
check(f.bridge_ignore_early_media[1]=='true' and f.transfers[1].number=='200','Mobile loopback early media never counts as a personal answer or suppresses NoAnswer forwarding')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.config.ring_groups={{number='400',uuid='group',strategy='Hunt',timeout=8,members={{number='100'}},destination={type='Extension',number='200'}}};f.responses={{cause='NO_ANSWER'}};run(f,'group','400')
check(f.bridge_ignore_early_media[1]=='true' and f.transfers[1].number=='200','Group mobile candidate remains unanswered until its actual provider leg answers')
f=fixture();f.offline=true;f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';agent(f)
check(f.bridge_ignore_early_media[1]=='true','Selected-agent mobile early media cannot seize the queue call before an actual phone answer')
check(f.bridges[1]:find('presence_id=auth100@'..config.realm,1,true),'Mobile-only leg carries its canonical target identity for busy detection')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.channels={rows={{uuid='existing-mobile-leg',presence_id='auth100@'..config.realm}}};agent(f)
check(#f.bridges==0,'Selected agent never starts mobile delivery during an unrelated canonical busy call')
f=fixture();f.channels={rows={{uuid='00000000-0000-4000-a000-000000000063',presence_id='auth100@'..config.realm},{uuid=f.variables.uuid,presence_id='auth100@'..config.realm}}};agent(f)
check(#f.bridges==1,'Selected-agent callback ignores only its own validated loopback legs for busy detection')
f=fixture();f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789';f.variables.loopback_leg='B';f.variables.other_loopback_leg_uuid='00000000-0000-4000-a000-000000000063';f.variables.openweb_mobile_source='00000000-0000-4000-a000-000000000064';f.variables.openweb_mobile_timeout='9';f.responses={{cause='NORMAL_TEMPORARY_FAILURE',protocol='sip:503',delay=3},{cause='SUCCESS'}};run(f,'mobile','100')
check(f.bridge_timeouts[1]=='9' and f.bridge_timeouts[2]=='6' and f.bridge_ignore_early_media[1]=='true','Mobile provider failover uses only the original remaining ring window and waits for a real answer')
for _,change in ipairs({'foreign','disabled','emergency','invalid-mobile'})do
 f=fixture();f.offline=true;f.config.users['100'].profiles.Available.ring_mobile=true;f.config.users['100'].mobile='0123456789'
 if change=='foreign'then f.gateways[gateway1].domain='00000000-0000-4000-a000-000000000099';f.gateways[gateway2].domain='00000000-0000-4000-a000-000000000099'
 elseif change=='disabled'then f.config.users['100'].enabled=false
 elseif change=='emergency'then f.config.calling_rules={emergency_numbers={'0123456789'},emergency_routes={{trunk_id='one'}}}
 else f.config.users['100'].mobile='0123456789,sofia/foreign'end
 run(f,'user','100');check(#f.bridges==0,'Automatic mobile delivery refuses '..change..' before any provider originate')
end
print('PASS: '..count..' synthetic call, routing, first-call wizard and selected-agent wake runtime checks')
