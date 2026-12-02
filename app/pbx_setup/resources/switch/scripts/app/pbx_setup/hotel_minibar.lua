-- Minibar intake from the authenticated housekeeping phone menu.
local minibar={}

local function context(args,room,stay)
    return {
        domain=args.domain,code=args.code,actor=args.actor,number=args.number,auth=args.auth,
        call=args.call,room=room,stay=stay
    }
end

function minibar.available(db,args,room,stay)
    if type(stay)~='string' or stay=='' then return false end
    local available=db:first_value([[select openweb_hotel_minibar_phone_available(
        :domain,:code,:actor,:number,:auth,:room,:stay
    )]],context(args,room,stay))
    return available=='yes'
end

function minibar.run(db,args,room,stay,ui)
    if not minibar.available(db,args,room,stay) then
        ui.play('changed')
        return
    end
    local item=ui.read('minibar-item',1,4,'^[0-9]{1,4}$','#')
    if item=='' then return end
    local quantity=ui.read('minibar-quantity',1,2,'^[1-9][0-9]?$','#')
    if quantity=='' then return end
    local ticket=ui.read('minibar-receipt',1,8,'^[0-9]{1,8}$','#')
    if ticket=='' then return end

    ui.play('minibar-review-item');ui.digits(item)
    ui.play('minibar-review-quantity');ui.digits(quantity)
    ui.play('minibar-review-receipt');ui.digits(ticket)
    if not ui.confirm() then return end

    local fields=context(args,room,stay)
    fields.item=item
    fields.quantity=quantity
    fields.ticket=ticket
    local result=db:first_value([[select openweb_hotel_minibar_phone_record(
        :domain,:code,:actor,:number,:auth,:room,:stay,:item,:quantity,:ticket,:call
    )]],fields)
    local prompts={saved=true,denied=true,changed=true,invalid=true}
    ui.play(prompts[result] and result or 'unavailable')
end

return minibar
