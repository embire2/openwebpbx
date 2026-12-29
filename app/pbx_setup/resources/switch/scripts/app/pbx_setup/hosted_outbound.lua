-- Hosted allowance applies only to PBXs explicitly enrolled in commerce.
local M={}

local function uuid(value)
    return type(value)=='string' and value:match('^[0-9a-f][0-9a-f]+%-[0-9a-f]+%-[0-9a-f]+%-[0-9a-f]+%-[0-9a-f]+$')
        and #value==36 and value:sub(9,9)=='-' and value:sub(14,14)=='-' and value:sub(19,19)=='-' and value:sub(24,24)=='-'
end

local function boolean(value)
    return value==true or value=='true' or value=='t' or value=='1'
end

local function read(db,sql,params)
    local row
    local ok=db:query(sql,params,function(v)row=v end)
    return row,ok
end

-- nil means a database or configuration error. false means a legacy PBX.
function M.plan(db,domain)
    if not uuid(domain) then return nil end
    local schema=read(db,"select to_regclass('v_pbx_hosted_call_plans') is not null as installed",{})
    if not schema then return nil end
    if not boolean(schema.installed) then return false end
    local plan,ok=read(db,[[select *, active and period_start<=clock_timestamp()
        and (period_end is null or period_end>clock_timestamp()) as usable
        from v_pbx_hosted_call_plans where domain_uuid=:domain]],{domain=domain})
    if not ok then return nil end
    if not plan then return false end
    plan.gateway_uuid=plan.uncapped_gateway_uuid
    if not plan.gateway_uuid or plan.gateway_uuid=='' then plan.gateway_uuid=plan.porta_gateway_uuid end
    if not uuid(plan.gateway_uuid) or not M.number(plan.caller_id_number)
      or not ({e164=true,international=true,national=true})[plan.number_format] then return nil end
    plan.usable=boolean(plan.usable)
    return plan
end

-- ICASA national geographic and public mobile/VoIP ranges. Service codes,
-- premium, shared-cost inbound services and international destinations are
-- outside this allowance.
function M.number(value)
    if type(value)~='string' or not value:match('^%+?%d+$') then return nil end
    local national
    if #value==10 and value:sub(1,1)=='0' then national=value:sub(2)
    elseif #value==11 and value:sub(1,2)=='27' then national=value:sub(3)
    elseif #value==12 and value:sub(1,3)=='+27' then national=value:sub(4)
    elseif #value==13 and value:sub(1,4)=='0027' then national=value:sub(5) end
    if not national or #national~=9
      or not (national:match('^[1-7]%d+$') or national:match('^8[1-47]%d+$')) then return nil end
    return '+27'..national
end

function M.international(value)
    if type(value)~='string' then return nil end
    local digits=value:match('^%+([1-9]%d+)$') or value:match('^00([1-9]%d+)$')
    if not digits or #digits<7 or #digits>15 or digits:sub(1,2)=='27' then return nil end
    return '+'..digits
end

local function approved_international(db,plan,domain,number)
    if not db or not uuid(domain) or not number or plan.gateway_uuid~=plan.porta_gateway_uuid then return false end
    local row=read(db,[[select openweb_hosted_outbound_route_budget(cast(:domain as uuid),
        cast(:gateway as uuid),:number) as seconds]],{domain=domain,gateway=plan.gateway_uuid,number=number})
    return row and (tonumber(row.seconds) or 0)>0
end

-- Apply user/department route checks before substituting the one carrier
-- provisioned for this hosted subscription. Tenant-supplied strip, prepend,
-- fallback and caller ID cannot override the allowance.
function M.apply(plan,config,rule,number,db,domain)
    if plan==false then return rule,number end
    if not plan or not plan.usable or not rule then return nil end
    local domestic=M.number(number)
    local canonical=domestic
    if not domestic then
        canonical=M.international(number)
        if not approved_international(db,plan,domain,canonical) then return nil end
    end
    local trunk_id
    for key,trunk in pairs(config.trunks or {}) do
        if trunk.enabled and trunk.gateway_uuid==plan.gateway_uuid then
            if trunk_id then return nil end
            trunk_id=tostring(key)
        end
    end
    if not trunk_id then return nil end
    local dialled=canonical
    if plan.number_format=='national' then dialled=domestic and '0'..canonical:sub(4) or '00'..canonical:sub(2)
    elseif plan.number_format=='international' then dialled=canonical:sub(2) end
    return {rule_id=rule.rule_id,name=rule.name,routes={{trunk_id=trunk_id,strip=0,prepend='',caller_id=plan.caller_id_number}}},dialled,canonical
end

function M.route(db,policy,config,domain,number,owner,emergency)
    local plan=M.plan(db,domain)
    local rule=emergency or policy.outbound(config,number,owner)
    if plan and not emergency and not rule then
        local canonical=M.number(number)
        if canonical then
            rule=policy.outbound(config,'0'..canonical:sub(4),owner)
              or policy.outbound(config,canonical,owner)
              or policy.outbound(config,canonical:sub(2),owner)
        else
            canonical=M.international(number)
            if canonical then
                rule=policy.outbound(config,canonical,owner) or policy.outbound(config,'00'..canonical:sub(2),owner)
            end
        end
    end
    local result, dialled, canonical=M.apply(plan,config,rule,number,db,domain)
    return result,dialled,plan,canonical
end

local function strip(value)
    return (value or ''):gsub('%s+$','')
end

-- Use the user's dial string before a provider strips prefixes or adds its
-- own country code. Both ways of dialling South Africa are national.
function M.pool(number)
    if type(number)~='string' or not number:match('^%+?[%d*#]+$') then return nil end
    if number:sub(1,3)=='+27' or number:sub(1,4)=='0027' then return 'national' end
    if number:sub(1,2)=='00' or number:sub(1,1)=='+' then
        return 'international'
    end
    return 'national'
end

-- There is one native hangup hook on a provider leg. Both independent
-- ledgers share server-generated IDs and the shorter answer timer wins.
local function finish(db,api,d,l,b,scope)
    local params={d=d,l=l,b=b}
    local hosted,user=true,true
    if scope~='user' then
        hosted=read(db,[[select openweb_hosted_outbound_finish(cast(:d as uuid),cast(:l as uuid),cast(:b as uuid)) as finished]],params)
    end
    if scope=='user' or scope=='both' then
        user=read(db,[[select openweb_user_minutes_finish(cast(:d as uuid),cast(:l as uuid),cast(:b as uuid)) as finished]],params)
        api:execute('sched_del','openweb-hosted-'..l)
    end
    return hosted~=nil and user~=nil
end

-- If the engine loses a channel before its hook runs, verify absence on the
-- local FreeSWITCH engine before releasing the slot. A recently offered call
-- may not have created its leg yet and must retain its reservation.
local function reap(db,api,domain,user,pool)
    local gone={}
    local sql,params,scope
    if user then
        sql=[[select lease_uuid,leg_uuid from v_pbx_user_minutes
            where domain_uuid=:domain and extension_uuid=:extension
            and (pool=:pool or pool='combined' or :pool='combined')
            and lease_uuid is not null and (answered_at is not null or reserved_at<clock_timestamp()-interval '3 minutes')]]
        params={domain=domain,extension=user.extension_uuid,pool=pool}
        scope='user'
    else
        sql=[[select lease_uuid,leg_uuid from v_pbx_hosted_outbound_leases
            where domain_uuid=:domain and finished_at is null
            and (answered_at is not null or created_at<clock_timestamp()-interval '3 minutes')]]
        params={domain=domain}
    end
    local ok=db:query(sql,params,function(row)
        if uuid(row.lease_uuid) and uuid(row.leg_uuid)
          and strip(api:execute('uuid_exists',row.leg_uuid))=='false' then gone[#gone+1]=row end
    end)
    if not ok then return false end
    for _,row in ipairs(gone) do finish(db,api,domain,row.lease_uuid,row.leg_uuid,scope) end
    return true
end

local function rejection(answer)
    if not answer then return 'NORMAL_TEMPORARY_FAILURE' end
    return answer.decision=='busy' and 'NORMAL_CIRCUIT_CONGESTION' or 'CALL_REJECTED'
end

function M.prepare(db,api,domain,plan,number,contact,leg_id,user,dialled)
    local pool=user and M.pool(dialled)
    if user and not pool then return nil,nil,'CALL_REJECTED' end
    -- Use one lease and one answer timer for either type of outside call.
    -- Zero is an enforced block, and an absent combined limit keeps split rules.
    if user and user.combined_minutes~=nil then pool='combined' end
    if user and user[pool..'_minutes']==nil then user=nil end
    if plan==false and not user then return contact end
    local canonical=M.number(number) or M.international(number)
    if (plan~=false and (not plan or not uuid(plan.gateway_uuid) or not canonical or canonical~=number))
      or (user and (not uuid(user.extension_uuid) or not tostring(user.number):match('^%d+$')))
      or not uuid(domain) or type(contact)~='string' or contact:sub(1,1)~='[' then return nil,nil,'CALL_REJECTED' end
    local prefix=contact:match('[%[, ]origination_uuid=([a-f0-9%-]+)[,%]]')
    if prefix and leg_id and prefix~=leg_id then return nil,nil,'CALL_REJECTED' end
    local leg=prefix or leg_id or strip(api:execute('create_uuid',''))
    local lease=strip(api:execute('create_uuid',''))
    if not uuid(leg) or not uuid(lease) or (plan and not reap(db,api,domain))
      or (user and not reap(db,api,domain,user,pool)) then return nil,nil,'NORMAL_TEMPORARY_FAILURE' end
    if plan then
        local answer=read(db,[[select * from openweb_hosted_outbound_reserve(cast(:domain as uuid),
            cast(:lease as uuid),cast(:leg as uuid),cast(:gateway as uuid),:number)]],
            {domain=domain,lease=lease,leg=leg,gateway=plan.gateway_uuid,number=number})
        if not answer or answer.decision~='admitted' then return nil,nil,rejection(answer) end
    end
    if user then
        local answer=read(db,[[select * from openweb_user_minutes_reserve(cast(:domain as uuid),
            cast(:extension as uuid),:owner,:pool,cast(:lease as uuid),cast(:leg as uuid))]],
            {domain=domain,extension=user.extension_uuid,owner=tostring(user.number),pool=pool,lease=lease,leg=leg})
        if not answer or answer.decision~='admitted' then
            if plan then finish(db,api,domain,lease,leg) end
            return nil,nil,rejection(answer)
        end
    end
    -- Only server-owned identifiers enter these native hooks. The timer runs
    -- on the answered carrier channel, even for a previously answered A-leg.
    local scope=user and (plan and 'both' or 'user') or nil
    local args=domain..' '..lease..' '..leg..(scope and ' '..scope or '')
    local variables=(prefix and '' or 'origination_uuid='..leg..',')
        .."execute_on_answer_openweb_hosted='lua app/pbx_setup/hosted_outbound_hooks.lua answer "..args.."',"
        .."api_hangup_hook='lua app/pbx_setup/hosted_outbound_hooks.lua finish "..args.."',"
    return (contact:gsub('^%[','['..variables,1)),{domain=domain,lease=lease,leg=leg,scope=scope}
end

function M.done(db,api,claim)
    if claim and strip(api:execute('uuid_exists',claim.leg))=='false' then
        finish(db,api,claim.domain,claim.lease,claim.leg,claim.scope)
    end
end

local function budget(response,maximum,allow_unlimited)
    if not response or not boolean(response.confirmed) then return nil end
    if allow_unlimited and (response.allowed_seconds==nil or response.allowed_seconds=='') then return math.huge end
    local seconds=tonumber(response.allowed_seconds)
    if not seconds or seconds<1 or seconds>maximum or seconds%1~=0 then return nil end
    return seconds
end

function M.hook(action,session,db,api,domain,lease,leg,scope)
    if not uuid(domain) or not uuid(lease) or not uuid(leg)
      or (scope~=nil and scope~='user' and scope~='both') then return false end
    if action=='finish' then return finish(db,api,domain,lease,leg,scope) end
    if action~='answer' or not session or session:getVariable('uuid')~=leg
      or session:getVariable('domain_uuid')~=domain then return false end
    if session:getVariable('openweb_hosted_answered')==lease then return true end
    local params={d=domain,l=lease,b=leg}
    local seconds=math.huge
    if scope~='user' then
        local response=read(db,[[select * from openweb_hosted_outbound_answer(cast(:d as uuid),cast(:l as uuid),
            cast(:b as uuid))]],params)
        seconds=budget(response,30000,true)
        if not seconds then return false end
    end
    if scope then
        local response=read(db,[[select * from openweb_user_minutes_answer(cast(:d as uuid),cast(:l as uuid),
            cast(:b as uuid))]],params)
        local remaining=budget(response,999999*60,false)
        if not remaining then return false end
        seconds=math.min(seconds,remaining)
    end
    if seconds~=math.huge then
        local task=api:execute('sched_api','+'..seconds..' openweb-hosted-'..lease..' uuid_kill '..leg..' ALLOTTED_TIMEOUT')
        if type(task)~='string' or not task:match('^%+OK') then return false end
    end
    session:setVariable('openweb_hosted_answered',lease)
    return true
end

return M
