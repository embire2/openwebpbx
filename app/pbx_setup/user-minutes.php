<?php
if (!isset($admin,$showMinutes,$row,$key) || !$showMinutes) { http_response_code(404); exit; }
$minuteStatus=$key==='new' ? null : $admin->extensionSettings('minutes',(string)$key,[],false);
$minuteTime=static fn(int $seconds): string=>sprintf('%d min %02d sec',intdiv($seconds,60),$seconds%60);
?>
<div data-panel="minutes">
    <h3>Monthly calling minutes</h3>
    <p>Choose one allowance shared by national and international calls, or set a separate limit for each.
        For Voice 500, choose a shared allowance and enter 500. Enter 0 to block calls covered by a limit.</p>
    <?php foreach (['combined','national','international'] as $pool):
        $field=$pool.'_minutes';
        $combined=$pool==='combined';
        $limit=$row[$field]??null;
        $usage=$minuteStatus['usage'][$pool]??null; ?>
        <section data-minute-pool="<?= $pool ?>">
            <div class="setup-fields">
                <?php $select($field.'_mode',$combined?'Allowance type':pbx_user_minutes::LABELS[$pool],
                    $combined?['unlimited'=>'Separate national and international limits','limited'=>'One shared allowance']:
                        ['unlimited'=>'Default - Unlimited','limited'=>'Set minutes'],
                    $limit===null?'unlimited':'limited','data-minute-mode');
                $input($field,$combined?'Shared minutes per month':'Minutes per month',$limit??'','number',
                    'min="0" max="'.pbx_user_minutes::MAX.'" step="1" inputmode="numeric"'); ?>
            </div>
            <?php if ($usage && $limit!==null): ?>
            <p data-minute-usage>
                <strong><?= $e($minuteTime($usage['remaining_seconds'])) ?> left</strong> · <?= $e($minuteTime($usage['used_seconds'])) ?> used
                <?= $usage['in_use']?' · Call in progress':'' ?>
            </p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    <p class="setup-hint">Usage resets at midnight on the first of the month in <?= $e($c['timezone']??'UTC') ?>.
        Switching allowance types replaces the limits and keeps each type’s usage for the month.</p>
    <p class="setup-hint">Calls starting with +27 or 0027 count as national. Other numbers starting with + or 00 count as international.
        All other outside numbers count as national. Internal and configured emergency calls use no minutes.</p>
    <p class="setup-hint">The user receives email at 80%, 95% and 100% of each allowance. Enter their email on General.
        One outside call at a time can use each limited allowance. Provider and PBX limits still apply.</p>
</div>
