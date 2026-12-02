-- Room wake-ups and authorized housekeeping phone calls. The normal outbound
-- dispatcher supplies the authenticated, same-PBX SIP identity.
local Hotel={}

local days={monday=true,tuesday=true,wednesday=true,thursday=true,friday=true,saturday=true,sunday=true}
local statuses={['1']='clean',['2']='dirty',['3']='inspected',['4']='maintenance'}

function Hotel.available_number(config,policy,number,caller)
    if type(number)~='string' or not number:match('^%*88%d%d%d$') or policy.emergency(config,number) then return false end
    local rule=policy.outbound(config,number,caller)
    if rule then
        for prefix in (rule.prefix..','):gmatch('(.-),') do
            prefix=prefix:match('^%s*(.-)%s*$')
            if prefix:sub(1,1)=='*' and number:sub(1,#prefix)==prefix then return false end
        end
    end
    return true
end

function Hotel.run(session,db,domain,actor,actor_number,code,sound_root)
    local auth=session:getVariable('sip_auth_username')
    local call_id=session:getVariable('uuid')
    if not auth or auth~=actor.auth_id or not call_id
        or not call_id:match('^[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+%-[a-f0-9]+$') or #call_id~=36 then
        return false
    end

    local args={domain=domain,code=code,actor=actor.extension_uuid,number=actor_number,auth=auth,call=call_id}
    local menu,lookup_error=db:first_value([[select openweb_hotel_phone_access(:domain,:code,:actor,:number,:auth)]],args)
    if lookup_error then session:hangup('NORMAL_TEMPORARY_FAILURE');return true end
    if not menu or menu=='' then return false end
    if menu~='wake' and menu~='housekeeping' then session:hangup('CALL_REJECTED');return true end

    local function prompt(name) return sound_root..'/openwebpbx/hotel-phone/'..name..'.wav' end
    local function play(name) if session:ready() then session:streamFile(prompt(name)) end end
    local function digits(value)
        if type(value)~='string' or not value:match('^%d+$') then return end
        for digit in value:gmatch('.') do play('digit-'..digit) end
    end
    local function read(name,min,max,pattern,terminators)
        if not session:ready() then return '' end
        -- Keep a keypad field open for its pound terminator at the valid limit.
        -- The field's anchored pattern still rejects an extra digit.
        local capture_max=terminators=='#' and min<max and max+1 or max
        return session:playAndGetDigits(min,capture_max,2,8000,terminators or '',prompt(name),prompt('invalid'),pattern,2500) or ''
    end
    local function confirm()
        if not session:ready() then return false end
        session:flushDigits()
        return read('confirm',1,1,'^[12]$')=='1' and session:ready()
    end
    local function action(operation,room,value,expected,stay)
        args.operation=operation;args.room=room;args.value=value or ''
        args.expected=expected or '';args.stay=stay or ''
        return db:first_row([[select * from openweb_hotel_phone_action(
           :domain,:code,:actor,:number,:auth,:operation,:room,:value,:expected,:stay,:call
        )]],args) or {outcome='unavailable'}
    end
    local function feedback(row)
        local known={denied=true,vacant=true,unknown_room=true,invalid=true,changed=true,unavailable=true,
            no_wake=true,in_progress=true,already_set=true,saved=true,cancelled=true}
        play(known[row.outcome] and row.outcome or 'unavailable')
    end
    local function say_time(row)
        if days[row.local_day] then play(row.local_day) end
        digits(row.local_digits)
    end

    session:answer()
    session:setVariable('playback_terminators','none')
    if menu=='wake' then
        local existing=action('review',actor_number)
        if existing.outcome~='no_wake' and existing.outcome~='wake_found' and existing.outcome~='in_progress' then
            feedback(existing)
        else
            local choice=read('wake-menu',1,1,'^[1230]$')
            if choice=='1' then
                local clock=read('wake-time',4,4,'^([01][0-9]|2[0-3])[0-5][0-9]$','#')
                if clock~='' then
                    local quote=action('quote',actor_number,clock)
                    if quote.outcome=='wake_quote' then
                        play('wake-proposed');say_time(quote)
                        if confirm() then feedback(action('schedule',actor_number,clock,quote.ticket,quote.stay)) end
                    else feedback(quote) end
                end
            elseif choice=='2' or choice=='3' then
                local row=action('review',actor_number)
                if row.outcome=='wake_found' or row.outcome=='in_progress' then
                    play('wake-existing');say_time(row)
                    if row.outcome=='in_progress' then feedback(row)
                    elseif choice=='3' then
                        play('wake-cancel')
                        if confirm() then feedback(action('cancel',actor_number,'',row.ticket,row.stay)) end
                    end
                else feedback(row) end
            end
        end
    else
        local room=read('housekeeping-room',2,10,'^[0-9]{2,10}$','#')
        if room~='' then
            local row=action('room',room)
            if row.outcome=='room_found' then
                play('room');digits(room)
                local load_minibar=loadfile(scripts_dir..'/app/pbx_setup/hotel_minibar.lua')
                local minibar=load_minibar and load_minibar()
                local show_minibar=minibar and minibar.available(db,args,room,row.stay)
                local status=read(show_minibar and 'housekeeping-menu-minibar' or 'housekeeping-menu',
                    1,1,show_minibar and '^[123450]$' or '^[12340]$')
                if show_minibar and status=='5' then
                    minibar.run(db,args,room,row.stay,{play=play,read=read,digits=digits,confirm=confirm})
                elseif statuses[status] then
                    play(statuses[status])
                    if confirm() then feedback(action('status',room,status,row.ticket,row.stay)) end
                end
            else feedback(row) end
        end
    end
    if session:ready() then session:hangup('NORMAL_CLEARING') end
    return true
end

return Hotel
