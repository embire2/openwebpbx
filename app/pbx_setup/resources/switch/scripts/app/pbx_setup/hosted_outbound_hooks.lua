-- Invoked only as native answer and hangup hooks on an admitted provider leg.
require 'resources.functions.config'
local Database=require 'resources.functions.database'
local hosted=loadfile(scripts_dir..'/app/pbx_setup/hosted_outbound.lua')()
local args=argv or {}
local db=Database.new('system')
local ok,admitted=pcall(hosted.hook,args[1],session,db,freeswitch.API(),args[2],args[3],args[4],args[5])
db:release()
if not ok or not admitted then
    if args[1]=='answer' and session and session:ready() then session:hangup('NORMAL_TEMPORARY_FAILURE') end
    freeswitch.consoleLog('ERR','[OpenWeb PBX] An outbound accounting hook failed.\n')
end
