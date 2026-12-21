-- Durable callback and hotel wake-up delivery. Invoked only through the local call engine.
require 'resources.functions.config'
local Database=require 'resources.functions.database'
local json=require 'resources.functions.lunajson'
local P=loadfile(scripts_dir..'/app/pbx_setup/policy.lua')()
local attempts=loadfile(scripts_dir..'/app/pbx_setup/provider_attempts.lua')()
local registered=loadfile(scripts_dir..'/app/pbx_setup/registered.lua')()
local Q=loadfile(scripts_dir..'/app/pbx_setup/core_queue.lua')()
local queue_runtime=loadfile(scripts_dir..'/app/pbx_setup/queue_runtime.lua')()
local agent_contact=loadfile(scripts_dir..'/app/pbx_setup/core_agent_contact.lua')()
local mobile_contact=loadfile(scripts_dir..'/app/pbx_setup/mobile_contact.lua')()
local hosted_outbound=loadfile(scripts_dir..'/app/pbx_setup/hosted_outbound.lua')()
local contact_realms=loadfile(scripts_dir..'/app/xml_handler/resources/scripts/directory/contact_realms.lua')()
local db=Database.new('system')
local api=freeswitch.API()
local id=argv and argv[1] or ''
if not id:match('^[a-f0-9%-]+$') or #id~=36 then db:release();return end
local job,config,call,reserved_user,reserved_queue,owned_realms
local function internal_target() return job.internal_target=='true' or job.internal_target=='t' end
local function query(sql,params,callback) return db:query(sql,params,callback) end
local function clock(zone)
    local value=api:execute('strftime_tz',(zone or 'UTC')..' %w_%H:%M_%Y-%m-%d')
    local d,t,date=value:match('^(%d)_(%d%d:%d%d)_(%d%d%d%d%-%d%d%-%d%d)')
    if not d then error('Clock unavailable') end
    return tonumber(d),t,date
end
local function finish(state,result,delay)
    query([[update v_pbx_jobs set state=:state,last_result=:result,due_at=now()+(:delay * interval '1 second'),
      lease_until=null,agent_number=null,updated_at=now() where job_uuid=:id and call_uuid=:call and state in ('starting','calling')]],
      {state=state,result=result,delay=delay or 60,id=id,call=job.call_uuid})
end
local function retry(result,delay)
    finish(tonumber(job.attempts)>=tonumber(job.max_attempts) and 'failed' or 'waiting',result,delay or 60)
end
local function active()
    local yes=false
    query("select 1 as ok from v_pbx_jobs where job_uuid=:id and call_uuid=:call and state='calling'",{id=id,call=job.call_uuid},function() yes=true end)
    return yes
end
local function user_free(u,push)
    if not u or not u.enabled then return false end
    local mobile=job.kind=='callback' and mobile_contact.available(db,api,P,job.domain_uuid,config,u,P.profile(config,u.number,clock))
    if not registered(db,api,P,job.domain_uuid,u,config.realm) and not push and not mobile then return false end
    local ok,channels=pcall(json.decode,api:execute('show','channels as json'))
    if not ok then return false end
    return P.user_busy(channels,u,config.realm,nil,owned_realms)==false
end
local function gateway_contact(number,agent,route)
    local trunk=config.trunks[tostring(route.trunk_id)]
    if not trunk or type(trunk.gateway_uuid)~='string' or #trunk.gateway_uuid~=36 or not trunk.gateway_uuid:match('^[a-fA-F0-9%-]+$') then return nil end
    local native
    query('select enabled,register,from_domain,from_user,username,proxy,outbound_proxy,register_transport,profile from v_gateways where domain_uuid=:domain and gateway_uuid=:id',
        {domain=job.domain_uuid,id=trunk.gateway_uuid},function(row) native=row end)
    if not native or not P.gateway_available(native,api:execute('sofia','status gateway '..trunk.gateway_uuid)) then return nil end
    return P.outbound_leg(trunk,route,number,config.users[tostring(agent)],tostring(agent),job.domain_uuid,config.realm,native,config)
end
local function outbound(number,agent,q)
    if internal_target() then
        local u=config.users[number]
        if u and u.enabled then
            local contact=registered(db,api,P,job.domain_uuid,u,config.realm)
            return contact and {{contact=contact}} or nil
        end
        return nil
    end
    -- An inbound caller ID must never be able to reach an internal extension or feature code.
    number=(q.callback_prefix or '')..number
    if not number:match('^%+?%d+$') then return nil end
    local rule,dialled,plan,canonical=hosted_outbound.route(db,P,config,job.domain_uuid,number,agent)
    if not rule then return nil end
    local routes={}
    local usable=false
    for _,r in ipairs(rule.routes) do
        routes[#routes+1]={number=dialled,route=r,agent=agent,plan=plan,canonical=canonical,dialled=number}
        if gateway_contact(dialled,agent,r) then usable=true end
    end
    if usable then return routes end
end
local function deliver()
    query([[select j.*,r.config from v_pbx_jobs j join v_pbx_restore r using(domain_uuid)
      join v_domains d using(domain_uuid) where j.job_uuid=:id and j.state='starting' and j.expires_at>now() and d.domain_enabled='true'
      and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid) where s.domain_uuid=j.domain_uuid and not t.enabled)]],{id=id},function(r) job=r;config=json.decode(r.config) end)
    if not job then return end
    if not dofile(scripts_dir..'/app/pbx_onboarding/gate.lua').allowed(db,job.domain_uuid)then finish('waiting','Tenant registration is required',300);return end
    owned_realms=contact_realms.realms(db,job.domain_uuid,config.realm)
    if not P.realm_config(config,owned_realms) then finish('cancelled','PBX phone domain is unavailable');return end
    local q,agent,routes
    if job.kind=='callback' then
        q=P.find(config.queues,job.queue_number)
        if not q or (q.callback_mode or ((tonumber(q.callback) or -1)>=0 and 'request' or 'disabled'))=='disabled' then finish('cancelled','Queue callbacks are off');return end
        if not P.callback_open(config,q,clock) then retry('Waiting for office hours',60);return end
        local new_agents=queue_runtime.ensure(api,config,q,job.domain_uuid,function(u)
            return '[leg_timeout='..q.ring_timeout..',domain_uuid='..job.domain_uuid..',domain_name='..config.realm..']user/'..u.auth_id..'@'..config.realm
        end)
        -- Keep live callers ahead of callbacks. Callbacks are claimed in their original request order.
        local members=api:execute('callcenter_config','queue list members '..q.number..'@'..config.realm)
        if members:sub(1,4)=='-ERR' then retry('Waiting for the queue',15);return end
        local live_waiting=members:find('|Waiting|',1,true) or members:find('|Trying|',1,true)
        if q.callback_order=='original_position' then
            if Q.live_first(db,api,job.domain_uuid,q.number,id) then retry('Waiting for an earlier caller',5);return end
        elseif live_waiting then retry('Waiting for an agent',15);return end
        for _,m in ipairs(q.members) do
            local u=config.users[tostring(m.number)]
            local profile=u and P.profile(config,m.number,clock)
            if P.queue_member_status(u,m,profile,false)=='Available' and user_free(u,agent_contact.push(db,job.domain_uuid,u)) then
                if new_agents[m.agent_uuid] then api:execute('callcenter_config',"agent set status "..m.agent_uuid.." 'Available'") end
                local details=api:execute('callcenter_config','agent list '..m.agent_uuid)
                if P.agent_available(details,m.agent_uuid,os.time()) then
                    routes=outbound(job.target_number,tostring(m.number),q)
                    if routes then agent=u;break end
                end
            end
        end
        if not agent then retry('Waiting for an available agent and call route',30);return end
    else
        local room
        query('select occupied,stay_uuid from v_pbx_hotel_rooms where domain_uuid=:domain and number=:number',{domain=job.domain_uuid,number=job.target_number},function(r) room=r end)
        if not room or (room.occupied~='t' and room.occupied~='true') then finish('cancelled','Room is checked out');return end
        if job.hotel_stay_uuid and job.hotel_stay_uuid~='' and job.hotel_stay_uuid~=room.stay_uuid then
            finish('cancelled','Wake-up belongs to a previous stay');return
        end
        agent=config.users[job.target_number]
        if not user_free(agent) then retry('Room phone unavailable',60);return end
    end
    local claimed=false
    query([[update v_pbx_jobs set state='calling',agent_number=:agent,attempts=attempts+1,lease_until=now()+interval '5 minutes',updated_at=now()
      where job_uuid=:id and call_uuid=:call and state='starting' and not exists
      (select 1 from v_pbx_jobs other where other.domain_uuid=:domain and other.agent_number=:agent and other.state in ('starting','calling') and other.job_uuid<>:id)
      returning attempts]],{agent=agent.number,id=id,call=job.call_uuid,domain=job.domain_uuid},function(r) job.attempts=r.attempts;claimed=true end)
    if not claimed then retry('Waiting for an agent',15);return end
    reserved_user=agent;reserved_queue=q
    for _,queue in ipairs(config.queues) do for _,m in ipairs(queue.members) do
        if tostring(m.number)==tostring(agent.number) then api:execute('callcenter_config',"agent set status "..m.agent_uuid.." 'On Break'") end
    end end
    -- Each registered device needs its own call UUID. Assigning a common originate UUID
    -- to multiple contacts makes the second device fail before it can ring.
    local vars='rtp_secure_media=optional:AES_CM_128_HMAC_SHA1_80,originate_timeout=30,domain_uuid='..job.domain_uuid..',domain_name='..config.realm..',ignore_early_media=true,origination_caller_id_name='..(job.kind=='callback' and 'Queue Callback' or 'Wake-up Call')..',origination_caller_id_number='..(q and q.number or agent.number)
    -- Resolve the current registration at delivery time. A cached directory dial-string
    -- may still point to a phone's previous port after it reconnects.
    local live_contact=registered(db,api,P,job.domain_uuid,agent,config.realm)
    if q and (agent_contact.push(db,job.domain_uuid,agent) or mobile_contact.enabled(agent,P.profile(config,agent.number,clock))) then live_contact=agent_contact.dial(job.domain_uuid,config.realm,agent,q,nil,id) end
    if not live_contact then retry('Phone reconnected; retrying');return end
    vars=vars..',presence_id='..agent.auth_id..'@'..config.realm..',sip_invite_domain='..config.realm
    call=freeswitch.Session('{'..vars..'}'..live_contact)
    if not call:ready() then retry(job.kind=='callback' and 'Agent did not answer' or 'Room did not answer');return end
    -- Parallel phone offers are one job. Reserve once on the actual answered
    -- agent channel, before offering the customer's onward leg.
    if not dofile(scripts_dir..'/app/pbx_setup/capacity.lua').admit(call,db,job.domain_uuid)then retry('PBX simultaneous call allowance reached',30);return end
    local answered_uuid=call:getVariable('uuid')
    query("update v_pbx_jobs set call_uuid=:new where job_uuid=:id and call_uuid=:old and state='calling'",{new=answered_uuid,id=id,old=job.call_uuid})
    job.call_uuid=answered_uuid
    if not active() then call:hangup();return end
    if job.kind=='wakeup' then
        local digit=call:playAndGetDigits(1,1,3,7000,'','phrase:openweb_wakeup','silence_stream://100','1',2000)
        if digit=='1' then finish('completed','Wake-up confirmed') else retry('Wake-up was not confirmed') end
    else
        call:setVariable('hangup_after_bridge','false');call:setVariable('continue_on_fail','true')
        call:setVariable('openweb_call_internal',internal_target() and 'true' or 'false')
        call:setVariable('call_direction',internal_target() and 'local' or 'outbound')
        call:setVariable('openweb_scope_origin',agent.number);call:setVariable('openweb_scope_target',internal_target() and job.target_number or agent.number)
        call:execute('lua','app.lua pbx_setup record_user '..agent.number)
        call:setVariable('call_timeout','45')
        local connected=false
        for _,candidate in ipairs(routes) do
            if not call:ready() or not active() then break end
            -- Recheck the tenant-owned native gateway after the agent answers:
            -- it may have disconnected or been switched off while ringing.
            local contact=candidate.contact or gateway_contact(candidate.number,candidate.agent,candidate.route)
            local observation=not candidate.contact and attempts.begin(db,api,call,job.domain_uuid,config.trunks[tostring(candidate.route.trunk_id)],agent.number,candidate.number,contact~=nil) or nil
            contact=attempts.contact(observation,contact)
            if contact then
                local claim,rejection
                if not candidate.contact then call:setVariable('provider_uuid',config.trunks[tostring(candidate.route.trunk_id)].gateway_uuid) end
                if candidate.contact then contact='[rtp_secure_media=optional:AES_CM_128_HMAC_SHA1_80,domain_uuid='..job.domain_uuid..',domain_name='..config.realm..',origination_caller_id_name=Queue Callback]'..contact end
                contact=P.track_answer(contact,call:getVariable('uuid'))
                if not contact then break end
                if not candidate.contact then
                    local payer=config.users[tostring(candidate.agent)]
                    if not payer or not payer.enabled then retry('Callback extension unavailable');return end
                    contact,claim,rejection=hosted_outbound.prepare(db,api,job.domain_uuid,candidate.plan,candidate.canonical,contact,
                        observation and observation.leg,payer,candidate.dialled)
                    if not contact then
                        attempts.finish(db,observation,rejection or 'CALL_REJECTED',nil,nil,false,call:ready(),false)
                        if call:ready() then call:hangup('NORMAL_CLEARING') end
                        retry('Hosted outbound call allowance unavailable');return
                    end
                end
                contact=contact:gsub('^%[','[leg_timeout=45,',1)
                call:setVariable('originate_disposition','')
                call:setVariable('bridge_hangup_cause','')
                call:setVariable('last_bridge_proto_specific_hangup_cause','')
                call:setVariable('sip_invite_failure_status','')
                call:setVariable('openweb_provider_answered','false')
                call:execute('bridge',contact)
                hosted_outbound.done(db,api,claim)
                local cause=call:getVariable('originate_disposition')
                local answered;cause,answered=P.provider_result(cause,call:getVariable('last_bridge_proto_specific_hangup_cause'),call:getVariable('openweb_provider_answered'),call:getVariable('bridge_hangup_cause'))
                local retry=call:ready() and active() and not answered and P.failover(cause,call:getVariable('last_bridge_proto_specific_hangup_cause'),call:getVariable('openweb_provider_answered'),call:getVariable('sip_invite_failure_status'))
                attempts.finish(db,observation,cause,call:getVariable('last_bridge_proto_specific_hangup_cause'),call:getVariable('sip_invite_failure_status'),answered,call:ready(),retry)
                if answered then connected=true;break end
                if not retry then break end
            end
        end
        if connected then finish('completed','Connected') else retry('Caller did not answer or no provider route was available') end
    end
    if call:ready() then call:hangup() end
end
local ok=pcall(deliver)
if not ok then
    if call and call:ready() then call:hangup() end
    if job then retry('Call could not be completed') end
    freeswitch.consoleLog('ERR','[OpenWeb PBX] Background call failed; request retained.\n')
end
-- Release the agent after wrap-up, even when a call failed or was cancelled.
if config and reserved_user then
    -- Reload current settings: an administrator may have changed status during this call.
    query('select config from v_pbx_restore where domain_uuid=:domain',{domain=job.domain_uuid},function(r) config=json.decode(r.config) end)
    local u=config.users[tostring(reserved_user.number)]
    for _,q in ipairs(config.queues) do for _,m in ipairs(q.members) do
        if tostring(m.number)==tostring(reserved_user.number) then
            local p=u and P.profile(config,m.number,clock)
            local status=P.queue_member_status(u,m,p,false)
            api:execute('callcenter_config','agent set ready_time '..m.agent_uuid..' '..(os.time()+(reserved_queue and reserved_queue.wrap_up or 2)))
            api:execute('callcenter_config',"agent set status "..m.agent_uuid.." '"..status.."'")
        end
    end end
end
db:release()
