local M={}
local collections={Queue='queues',RingGroup='ring_groups',IVR='receptionists',RoutePoint='scripts'}

-- A future target may have been disabled or removed since the schedule was saved.
local function available(dest,config)
    if type(dest)~='table' then return false end
    local kind,number=dest.type,dest.number
    if kind=='None' then return number=='' end
    if kind=='External' then
        local external=dest.external
        return type(external)=='string' and external:match('^%+?%d+$') and #external:gsub('^%+','')<=32
    end
    if type(number)~='string' or #number<2 or #number>10 or not number:match('^%d+$') then return false end
    if kind=='Extension' or kind=='VoiceMail' then
        local user=config.users[number]
        return user and user.enabled==true and (kind=='Extension' or user.voicemail_enabled==true)
    end
    local collection=collections[kind]
    if not collection then return false end
    for _,target in ipairs(config[collection] or {}) do
        if tostring(target.number)==number then
            return target.enabled~=false and (kind~='RoutePoint' or target.kind=='pin_menu')
        end
    end
    return false
end

function M.current(rule,config,now)
    if type(rule.scheduled_routes)~='table' then return nil end
    for _,window in ipairs(rule.scheduled_routes) do
        if type(window)=='table' and type(window.starts_at)=='number' and type(window.ends_at)=='number'
          and now>=window.starts_at and now<window.ends_at and available(window.destination,config) then
            return window.destination
        end
    end
    return nil
end
return M
