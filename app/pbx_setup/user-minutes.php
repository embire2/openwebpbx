<?php
if (!isset($admin,$showMinutes,$row,$key) || !$showMinutes) { http_response_code(404); exit; }
$minuteStatus=$key==='new' ? null : $admin->extensionSettings('minutes',(string)$key,[],false);
$minuteTime=static fn(int $seconds): string=>sprintf('%d min %02d sec',intdiv($seconds,60),$seconds%60);
?>
<div data-panel="minutes">
    <h3>Monthly calling minutes</h3>
    <p>Each allowance renews on the first day of the month at midnight in <?= $e($c['timezone']??'UTC') ?>.
        Changing a limit keeps this month’s usage. Enter 0 to block that category.</p>
    <?php foreach (pbx_user_minutes::LABELS as $pool=>$minuteLabel):
        $field=$pool.'_minutes';
        $limit=$row[$field]??null;
        $usage=$minuteStatus['usage'][$pool]??null; ?>
        <section data-minute-pool>
            <div class="setup-fields">
                <?php $select($field.'_mode',$minuteLabel,['unlimited'=>'Default - Unlimited','limited'=>'Set minutes'],
                    $limit===null?'unlimited':'limited','data-minute-mode');
                $input($field,'Minutes per month',$limit??'','number','min="0" max="'.pbx_user_minutes::MAX.'" step="1" inputmode="numeric"'); ?>
            </div>
            <?php if ($usage && $limit!==null): ?>
            <p>
                <strong><?= $e($minuteTime($usage['remaining_seconds'])) ?> left</strong> · <?= $e($minuteTime($usage['used_seconds'])) ?> used
                <?= $usage['in_use']?' · Call in progress':'' ?>
            </p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <p class="setup-hint">Calls starting with +27 or 0027 count as national. Other numbers starting with + or 00 count as international.
        All other outside numbers count as national. Internal and configured emergency calls use no minutes.</p>
    <p class="setup-hint">The user receives email at 80%, 95% and 100% of each allowance. Enter their email on General.
        One outside call at a time can use each limited allowance. Provider and PBX limits still apply.</p>
</div>
