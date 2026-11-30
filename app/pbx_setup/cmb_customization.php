<?php
if(!isset($s,$cmbAction,$e,$select,$input,$check)||!is_array($s)||empty($s['service_uuid']))return;
$callbackTrunks=[''=>'Use normal outgoing call rules'];foreach($c['trunks']??[] as $trunk)if(!empty($trunk['enabled'])&&is_uuid($trunk['gateway_uuid']??''))$callbackTrunks[$trunk['gateway_uuid']]=$trunk['name'];
if(!empty($s['callback_gateway_uuid'])&&!isset($callbackTrunks[$s['callback_gateway_uuid']]))$callbackTrunks[$s['callback_gateway_uuid']]='Saved trunk is unavailable — choose another';
$scriptRows=[];foreach($cmb['scripts']??[] as $row)if($row['service_uuid']===$s['service_uuid'])$scriptRows[$row['step']]=$row;
$voiceChoices=[];
foreach(pbx_prompt_voices::all() as $voiceKey=>$voice)$voiceChoices[$voiceKey]=$voice['name'].' · '.$voice['group'];
?>
<section id="cmb-callback-trunk"><h3>Callback SIP trunk</h3>
<form method="post" class="setup-form"><?php $cmbAction('save_callback_trunk',['service_uuid'=>$s['service_uuid']]);$select('callback_gateway_uuid','Use this trunk to call the client back',$callbackTrunks,$s['callback_gateway_uuid']??''); ?><p class="setup-hint">This choice applies only to the call back to your client. Their onward call uses the existing outside-call rules. Incoming routes, provider settings and other calls are preserved. If the chosen trunk is unavailable, the callback does not switch to a different provider.</p><button class="setup-button primary">Save callback trunk</button></form></section>
<section id="cmb-scripts"><h3>Voice prompts</h3>
<p>Type what callers should hear and choose a voice for each step. Use <code>{companyname}</code> to speak the company name. The current recording stays active until its replacement is ready.</p>
<form method="post" class="setup-form"><?php $cmbAction('save_scripts',['service_uuid'=>$s['service_uuid']]); ?>
<?php foreach(pbx_cmb_scripts::DEFAULTS as $step=>$default):$custom=$scriptRows[$step]??null; ?>
<div><label for="cmb-script-<?= $e($step) ?>"><strong><?= $e(pbx_cmb_scripts::LABELS[$step]) ?></strong></label><textarea id="cmb-script-<?= $e($step) ?>" name="script_<?= $e($step) ?>" rows="3" required style="width:100%;box-sizing:border-box"><?= $e($custom['script_text']??$default) ?></textarea>
<?php $select('voice_'.$step,'Voice',$voiceChoices,$custom['voice_key']??'keoma'); ?>
<p class="setup-hint"><?= !$custom?'Default script':$e(match($custom['state']){'ready'=>'Recording ready','failed'=>'Preparation failed. Previous recording remains active.','cancelled','archived'=>'Preparation unavailable. Previous recording remains active.',default=>'Preparing recording. Previous recording remains active.'}) ?></p><details><summary>Currently active script</summary><p><?= $e($custom&&$custom['state']==='ready'?$custom['prepared_script']:(($custom['active_state']??'')==='ready'?$custom['active_script']:str_replace('{companyname}',$s['name'],$default))) ?></p></details><details><summary>Show default script</summary><p><?= $e(str_replace('{companyname}',$s['name'],$default)) ?></p></details></div>
<?php endforeach; ?><p class="setup-hint">Speed dial: enter 1–9 then # to call a saved number. Enter a slot, *, the full number and # to save it (for example 1*0317102222#). Enter 1*0# to clear slot 1. You can include these instructions in the number prompt above.</p><button class="setup-button primary">Generate prompt recordings</button></form>
<form method="post" class="setup-form"><?php $cmbAction('reset_scripts',['service_uuid'=>$s['service_uuid']]);$check('confirm_reset','Restore the default scripts for every step'); ?><button class="setup-button">Reset Default Scripts</button><p class="setup-hint">Recordings remain in Greetings. Resetting selects the original system prompts and the company callback greeting; it does not overwrite recorded audio.</p></form></section>
