-- Managed-route regression checks with synthetic configuration and no network.
local dir='app/pbx_setup/resources/switch/scripts/app/pbx_setup/'
local hosted=dofile(dir..'hosted_outbound.lua')
local policy=dofile(dir..'policy.lua')
local domain='01000000-0000-4000-8000-000000000000'
local porta='02000000-0000-4000-8000-000000000000'
local vox='03000000-0000-4000-8000-000000000000'
local legacy='04000000-0000-4000-8000-000000000000'
local plan={porta_gateway_uuid=porta,usable='t',number_format='national',caller_id_number='+27871234567'}
local db={}
function db:query(sql, params, callback)
    if sql:find('to_regclass',1,true) then callback({installed='t'})
    elseif params.domain==domain and plan then callback(plan) end
    return true
end
local config={users={},departments={},trunks={
    porta={gateway_uuid=porta,enabled=true},
    vox={gateway_uuid=vox,enabled=true},
    other={gateway_uuid=legacy,enabled=true},
},outbound_rules={{
    name='Ordinary south africa',rule_id='test',prefix='0',lengths='10',ranges={},departments={},
    routes={{trunk_id='other',strip=1,prepend='+44',caller_id='+442012345678'}},
}}}

for _,number in ipairs({'0821234567','27821234567','+27821234567','0027821234567'}) do
    local rule,dialled,resolved,canonical=hosted.route(db,policy,config,domain,number,'200')
    assert(resolved.gateway_uuid==porta and dialled=='0821234567' and canonical=='+27821234567')
    assert(rule.rule_id=='test' and #rule.routes==1)
    local route=rule.routes[1]
    assert(route.trunk_id=='porta' and route.strip==0 and route.prepend=='' and route.caller_id=='+27871234567')
end
for _,number in ipairs({'0801234567','0861234567','0891234567','0901234567','112','*111#','00442012345678','+442012345678'}) do
    assert(not hosted.route(db,policy,config,domain,number,'200'),number)
end
plan.uncapped_gateway_uuid=vox
plan.usable='t'
plan.number_format='international'
local rule,dialled=hosted.route(db,policy,config,domain,'0871234567','200')
assert(rule.routes[1].trunk_id=='vox' and dialled=='27871234567')
config.trunks.vox.enabled=false
plan.usable='t'
assert(not hosted.route(db,policy,config,domain,'0871234567','200'))
config.trunks.vox.enabled=true
plan.usable='f'
assert(not hosted.route(db,policy,config,domain,'0871234567','200'))
rule,dialled=hosted.route(db,policy,config,'05000000-0000-4000-8000-000000000000','0821234567','200')
assert(rule.routes[1].trunk_id=='other' and dialled=='0821234567')
print('PASS hosted route format, pinned carrier/CLI, tenant isolation, disabled plan and service-number refusal')
