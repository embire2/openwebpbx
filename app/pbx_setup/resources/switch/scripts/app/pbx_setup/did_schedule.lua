local M={}
function M.current(rule,config,now)
    if type(rule.scheduled_routes)~='table' then return nil end
    for _,window in ipairs(rule.scheduled_routes) do
        if type(window)=='table' and type(window.starts_at)=='number' and type(window.ends_at)=='number'
          and now>=window.starts_at and now<window.ends_at then
            local dest=window.destination
            if type(dest)=='table' then
                local number=dest.number
                if dest.type=='Extension' and type(number)=='string' and number:match('^%d+$')
                  and #number>=2 and #number<=10 and (config.users[number] or {}).enabled==true then
                    return dest
                end
                local external=dest.external
                if dest.type=='External' and type(external)=='string' and external:match('^%+?%d+$') and #external:gsub('^%+','')<=32 then
                    return dest
                end
            end
        end
    end
    return nil
end
return M
