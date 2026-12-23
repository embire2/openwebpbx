<?php
if(!isset($admin,$view,$key)||$view!=='voice'||$key==='new'){http_response_code(404);exit;}
$didListing=(new pbx_did_routes)->listing();$didTrunkRules=[];$didTrunkFallbacks=[];
foreach($didListing['rows'] as $entry){if((string)$entry['rule']['trunk_id']!==$key)continue;if(($entry['rule']['condition']??'')==='ForwardAll'||trim((string)$entry['rule']['number'])==='')$didTrunkFallbacks[]=$entry;else $didTrunkRules[]=$entry;}
$vcRecordingAvailable = in_array(PHP_OS_FAMILY,['Linux','Windows'],true);
$didTrunkRows=static function(array $entries)use($e,$row,$vcRecordingAvailable): array {
    $rows=[];foreach($entries as $entry){$rule=$entry['rule'];$current=$entry['current'];$current=is_array($current)?($current['label']??'Unavailable'):$current;
        $schedule=is_array($entry['current'])&&($entry['current']['slot']??'')==='callback'?'Call Me Back · all day':(!empty($rule['use_outside'])?'Office hours + closed-hours destination':'All day');
        if(!empty($rule['use_holiday'])&&(!is_array($entry['current'])||($entry['current']['slot']??'')!=='callback'))$schedule.=' · saved holiday route';
        $state=empty($rule['enabled'])?'Off':(empty($row['enabled'])?'Provider off':'Enabled');
        $cells=['<a href="?view=incoming&amp;edit='.$e($rule['rule_id']).'">'.$e((($rule['condition']??'')==='ForwardAll'||$rule['number']==='')?'Otherwise unassigned numbers':$rule['number']).'</a>',$e($current),$e($schedule),$e($state)];
        if ($vcRecordingAvailable) {
            $cells[] = !empty($rule['record_all_calls']) ? 'On' : 'Off';
        }
        $cells[] = '<a href="?view=incoming&amp;edit='.$e($rule['rule_id']).'">Edit incoming number</a>';
        $rows[] = $cells;
    }return $rows;
};
$didTrunkColumns = ['Current destination', 'Schedule', 'Incoming calls'];
if ($vcRecordingAvailable) {
    $didTrunkColumns[] = 'Record all calls';
}
$didTrunkColumns[] = '';
?>
<?php
$portaSummary=($row['host']??'')===pbx_porta_primary::HOST?$admin->primarySummary($key):null;
if($portaSummary!==null): ?>
<section class="trunk-incoming" id="porta-primary">
<h3>087 numbers on Porta Primary</h3>
<p><strong><?= (int)$portaSummary['available'] ?> of 10 in reserve</strong> · <?= (int)$portaSummary['assigned'] ?> assigned or held · <?= (int)$portaSummary['pending'] ?> pending · <?= (int)$portaSummary['review'] ?> need review</p>
<?php if($portaSummary['last_error']): ?><p role="alert">The latest stock check needs operator attention. Only verified numbers can be assigned.</p><?php endif; ?>
<details><summary>Numbers assigned or held for customers</summary>
<p><?= $e(implode(', ',$portaSummary['allocated_numbers'])?:'No numbers assigned yet.') ?></p></details>
<?php if($portaSummary['numbers']): ?>
<form method="post" class="setup-form">
<?php $csrf(); ?><input type="hidden" name="action" value="assign_primary"><input type="hidden" name="request_uuid" value="<?= $e(uuid()) ?>">
<label>Incoming 087 number<select name="preferred_did" required>
<?php foreach($portaSummary['numbers'] as $did): ?><option value="<?= $e($did) ?>"><?= $e('0'.substr($did,3)) ?></option><?php endforeach; ?>
</select></label>
<label>Ring this extension<select name="extension" required><option value="">Choose an extension</option>
<?php foreach($c['users'] as $number=>$person)if(!empty($person['enabled'])): ?><option value="<?= $e((string)$number) ?>"><?= $e($number.' · '.$person['name']) ?></option><?php endif; ?>
</select></label>
<button class="setup-button primary" type="submit">Assign number and start routing</button>
</form>
<?php endif; ?></section>
<?php endif; ?>
<section class="trunk-incoming" id="incoming-calls"><h3>Incoming numbers</h3><p>Choose where each number goes in the DID number wizard. Provider settings below do not select a destination.</p>
<div class="setup-actions">
    <a class="setup-button primary" href="?view=incoming&amp;edit=new&amp;trunk=<?= $e($key) ?>">Add DID Number</a>
    <a class="setup-button" href="?view=incoming">All DID Numbers</a>
    <?php if ($vcRecordingAvailable): ?>
        <a class="setup-button" href="<?= PROJECT_PATH ?>/app/pbx_vc_recordings/">VC Recordings</a>
    <?php endif; ?>
</div>
<div class="did-number-list"><?php $table(['DID Number', ...$didTrunkColumns], $didTrunkRows($didTrunkRules)); ?></div>
<?php if($didTrunkFallbacks): ?><details class="did-fallbacks"><summary>Fallback routes · <?= count($didTrunkFallbacks) ?></summary><p>Used for otherwise unassigned numbers on this provider.</p><?php $table(['Fallback', ...$didTrunkColumns], $didTrunkRows($didTrunkFallbacks)); ?></details><?php endif; ?>
<?php $didInventory=pbx_v20_restore::incomingNumbers($row);if($didInventory): ?><details class="did-fallbacks"><summary>Saved provider number inventory</summary><p><?= $e(implode(', ',$didInventory)) ?></p><p class="setup-hint">This provider list is shown for reference. Add or change incoming destinations through DID Numbers.</p></details><?php endif; ?>
</section><link rel="stylesheet" href="/app/pbx_setup/did-wizard.css?v=1">
