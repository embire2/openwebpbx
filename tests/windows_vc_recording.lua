-- Exercise the Windows path and answer hook on either build host.
local id='5c2bba83-508f-445d-a4b0-920d5b01aceb'
local root='C:\\ProgramData'
local env=setmetatable({package={config='\\'},os={getenv=function(k) assert(k=='ProgramData');return root end}},{__index=_G})
local recording=assert(loadfile('app/pbx_setup/resources/switch/scripts/app/pbx_setup/vc_recording.lua','t',env))()
local picked=false
local vars={uuid=id}
local calls={}
local s={
    getVariable=function(_,key) return vars[key] end,
    setVariable=function(_,key,value) vars[key]=value end,
    answered=function() return picked end,
    execute=function(_,key,value) calls[#calls+1]={key,value} end,
}
recording.arm(s,'C:/ProgramData/OpenWebPBX/storage/recordings','pilot.example.test','0123456789')
local dir='C:/ProgramData/OpenWebPBX/voice-chat/pilot.example.test/vc-recordings'
assert(vars.record_path==dir and vars.record_name==id..'.wav')
assert(vars.openweb_vc_did=='0123456789' and vars.execute_on_answer_openweb_vc)
assert(#calls==1 and calls[1][1]=='export')
recording.start(s)
assert(#calls==1)
picked=true
recording.start(s)
recording.start(s)
assert(#calls==3 and calls[2][1]=='mkdir' and calls[2][2]==dir)
assert(calls[3][1]=='record_session' and calls[3][2]==dir..'/'..id..'.wav')
assert(not pcall(recording.arm,s,'C:/ProgramData','../another','123'))
print('PASS Windows VC path, ring-before-record, single recording and realm validation')
