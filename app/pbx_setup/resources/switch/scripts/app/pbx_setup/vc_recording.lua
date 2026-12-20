local R={}

local function uuid(value)
    return type(value)=='string' and #value==36
        and value:match('^[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+$')
end

function R.caller_is_recorded(api,domain,id)
    if not uuid(id) then return false end
    local scope=(api:execute('uuid_getvar',id..' domain_uuid') or ''):gsub('%s+$','')
    if scope~=domain then return false end
    return (api:execute('uuid_getvar',id..' openweb_vc_recording') or ''):gsub('%s+$','')=='true'
end

function R.start(session)
    local id=session:getVariable('uuid')
    if not uuid(id) or not session:answered() or session:getVariable('openweb_vc_origin')~=id
      or session:getVariable('openweb_recording')=='true' then return end
    local path=session:getVariable('record_path')
    local name=session:getVariable('record_name')
    if not path or not path:match('/vc%-recordings$') or name~=id..'.wav' then return end
    session:setVariable('openweb_recording','true')
    session:setVariable('record_stereo','true')
    session:setVariable('recording_follow_transfer','true')
    session:execute('mkdir',path)
    session:execute('record_session',path..'/'..name)
end

function R.arm(session,root,realm,did)
    -- The service and the web reader use the same private, seven-day Windows spool.
    if package.config:sub(1,1)=='\\' then
        local data=os.getenv('ProgramData') or 'C:/ProgramData'
        root=data:gsub('\\','/'):gsub('/+$','')..'/OpenWebPBX/voice-chat'
    end
    local id=session:getVariable('uuid')
    if not uuid(id) or type(root)~='string' or root==''
      or type(realm)~='string' or not realm:match('^[%w][%w%.%-]*$') then
        error('Missing VC recording storage or call identity')
    end
    -- The marker follows the call to suppress user recording on callee legs.
    -- Only the admitted caller UUID may execute the recording hook.
    session:setVariable('openweb_vc_origin',id)
    session:execute('export','openweb_vc_recording=true')
    session:setVariable('record_path',root:gsub('[\\/]+$','')..'/'..realm..'/vc-recordings')
    session:setVariable('record_name',id..'.wav')
    if did and #did<=32 and did:match('^%+?%d+$') then session:setVariable('openweb_vc_did',did) end
    if session:answered() then R.start(session)
    else
        -- Recording in an unanswered channel starts media prematurely. Keep
        -- the hook local so it never runs in parallel on the callee legs.
        session:setVariable('execute_on_answer_openweb_vc','lua app.lua pbx_setup record_vc')
    end
end

return R
