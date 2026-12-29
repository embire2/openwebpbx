<?php
if(!isset($admin,$view,$key)||$view!=='users'){http_response_code(404);exit;}
$complete=$key==='';
if($complete){
    $receipt=$_SESSION['pbx_user_created']??null;
    $number=is_string($_GET['created']??null)?$_GET['created']:'';
    $user=$c['users'][$number]??null;
    if(!$receipt||$receipt['domain']!==$_SESSION['domain_uuid']||$receipt['actor']!==$_SESSION['user_uuid']
        ||$receipt['number']!==$number||empty($user['enabled'])||$receipt['extension_uuid']!==$user['extension_uuid']){
        echo '<p role="alert">This setup is unavailable. Open <a class="admin-link" href="?view=users">Users</a> to choose an extension.</p>';
        return;
    }
}
?>
<link rel="stylesheet" href="/app/pbx_setup/user-wizard.css?v=1">
<div class="user-wizard">
<div class="admin-toolbar">
    <h2>User Setup Wizard</h2>
    <?php if(!$complete): ?><a class="admin-link" href="?view=users&amp;edit=new&amp;classic=1">Use classic form</a><?php endif; ?>
</div>
<ol class="setup-steps" aria-label="User setup progress">
    <?php foreach(['User','Incoming DID','Voicemail','Review','Provisioning'] as $i=>$step): ?>
    <li <?= $complete?($i===4?'class="active" aria-current="step"':'class="complete"'):'' ?>><span><?= $i+1 ?></span><?= $e($step) ?></li>
    <?php endforeach; ?>
</ol>
<?php if($complete): ?>
    <div class="setup-message" role="status">
        <strong><?= $e($user['name']) ?> · Extension <?= $e($number) ?></strong>
        <p><?= $e($receipt['notice']) ?></p>
        <?php if($receipt['did']): ?>Assigned <?= $e($receipt['did']) ?> to this extension for incoming calls.<?php endif; ?>
        Outgoing calls follow the default outbound rules.
    </div>
    <h3>OpenWebPBX provisioning</h3>
    <ol class="user-instructions"><?php foreach($receipt['steps'] as $instruction): ?><li><?= $e($instruction) ?></li><?php endforeach; ?></ol>
    <p>Share the reusable QR code or setup file only with this user. For a desk phone, open Phone Provisioning and choose <strong>Show Phone Details</strong>.</p>
    <div class="setup-actions">
        <a class="setup-button" href="https://openwebpbx.com/#downloads" target="_blank" rel="noopener noreferrer">Download Free Phone</a>
        <a class="setup-button primary" href="/app/pbx_mobile/?extension=<?= $e($number) ?>">Connect Free Phone · QR code</a>
        <a class="setup-button" href="?view=users&amp;edit=<?= $e($number) ?>#provisioning">Phone Provisioning</a>
        <?php if(!empty($user['voicemail_enabled'])): ?><a class="setup-button" href="/app/pbx_greetings/?source=text&amp;category=voicemail&amp;target=<?= $e($number) ?>">Set voicemail greeting</a><?php endif; ?>
    </div>
    <div class="setup-wizard-footer"><a class="admin-link" href="?view=users">Back to Users</a><a class="setup-button" href="?view=users&amp;edit=new">Add another user</a></div>
</div>
<?php return;endif;

try{$options=(new pbx_user_wizard($admin))->options();}
catch(PDOException){echo '<p class="setup-message error" role="alert">Setup is unavailable. Refresh the page and try again.</p></div>';return;}
catch(RuntimeException|InvalidArgumentException|DomainException|OutOfBoundsException $ex){echo '<p class="setup-message error" role="alert">'.$e($ex->getMessage()).'</p></div>';return;}
$wizardPosted=$wizardPosted??false;
$value=static fn(string $field,string $default=''):string=>$wizardPosted&&is_string($_POST[$field]??null)?$_POST[$field]:$default;
$request=$value('request_uuid');
if(!is_uuid($request))$request=$options['request_uuid'];
$suggested=$options['suggested_number'];
$departments=[''=>'None']+array_map($departmentName,array_column($options['departments'],'name','number'));
$numbers=$options['porta_available']?$options['available_087']:[];
$didModes=['none'=>'No incoming DID'];
if($numbers)$didModes+=['auto'=>'Assign the next available 087 number','select'=>'Choose an 087 number'];
$mode=$value('did_mode','none');
if(!isset($didModes[$mode]))$didModes=[''=>'Choose an available option']+$didModes;
?>
<script src="/app/pbx_setup/user-wizard.js?v=2" defer></script>
<form method="post" class="setup-form" data-user-wizard>
    <?php $csrf(); ?>
    <input type="hidden" name="action" value="create_user">
    <input type="hidden" name="wizard_domain" value="<?= $e($_SESSION['domain_uuid']) ?>">
    <input type="hidden" name="request_uuid" value="<?= $e($request) ?>">
    <section data-user-step>
        <h3 tabindex="-1">User details</h3>
        <p>Leave the extension blank for automatic assignment. Use the classic form for separate national and international limits or other advanced options.</p>
        <div class="setup-fields">
        <?php
            $input('name','Name',$value('name'),'text','required maxlength="120" pattern=".*\S.*"');
            $input('number','Extension',$value('number'),'text','inputmode="numeric" pattern="[0-9]{2,10}" maxlength="10" placeholder="Automatic'.($suggested!==''?' · '.$e($suggested).' suggested':'').'"');
            $input('email','Email',$value('email'),'email','maxlength="254"');
            $input('mobile','Mobile number',$value('mobile'),'tel','maxlength="32" pattern="\+?[0-9]{1,32}"');
            $select('department','Department',$departments,$value('department'));
            $input('combined_minutes','Shared calling minutes per month',$value('combined_minutes'),'number',
                'min="0" max="'.pbx_user_minutes::MAX.'" step="1" inputmode="numeric" placeholder="Unlimited"');
        ?>
        </div>
        <p class="setup-hint">National and international calls share this allowance. Enter 500 for Voice 500, 0 to block both or leave blank for unlimited minutes. A positive limit requires an email address for alerts.</p>
        <?php $check('send_welcome','Send a welcome email with the private setup file and reusable QR code',$value('send_welcome')==='1'); ?>
    </section>
    <section data-user-step>
        <h3 tabindex="-1">Incoming DID</h3>
        <?php if($numbers): ?>
            <p>Assign a direct number on the Porta Primary SIP trunk at BizVoIP for incoming calls only. It will ring this extension.</p>
        <?php else: ?>
            <p class="setup-message warning"><?= $options['porta_available']?'No 087 numbers are available.':'Porta Primary is unavailable for this PBX.' ?> You can add the user without a DID.</p>
        <?php endif; ?>
        <div class="setup-fields">
        <?php
            $select('did_mode','DID assignment',$didModes,$mode,'required');
            if($numbers)$select('preferred_did','Number to assign',[''=>'Choose a number']+array_combine($numbers,$numbers),$value('preferred_did'));
        ?>
        </div>
        <noscript><?php if($numbers): ?><p>Choose a number only when selecting a specific 087 number.</p><?php endif; ?></noscript>
        <p>Outgoing calls follow the PBX’s default outbound rules.</p>
    </section>
    <section data-user-step>
        <h3 tabindex="-1">Voicemail</h3>
        <?php $check('voicemail_enabled','Enable voicemail',!$wizardPosted||$value('voicemail_enabled')==='1'); ?>
        <div class="setup-fields">
        <?php
            $input('timeout','Ring time (seconds)',$value('timeout','20'),'number','required min="1" max="600"');
            $select('voicemail_email','Voicemail email',['None'=>'Do not send email','Notification'=>'Email notification','Attachment'=>'Attach voicemail','AttachmentAndDelete'=>'Attach and delete voicemail'],$value('voicemail_email','None'));
        ?>
        </div>
        <p>Notifications and recordings go to the email address in User details. You can set a greeting after creating the user.</p>
        <button type="button" class="setup-button" data-user-email hidden>Add email address</button>
    </section>
    <section data-user-step>
        <h3 tabindex="-1">Review your settings</h3>
        <dl class="setup-review" hidden>
        <?php foreach(['name'=>'Name','number'=>'Extension','department'=>'Department','mobile'=>'Mobile','email'=>'Email','send_welcome'=>'Welcome email','did_mode'=>'Incoming DID','outgoing'=>'Outgoing calls','combined_minutes'=>'Shared minutes per month','timeout'=>'Ring time','voicemail_email'=>'Voicemail'] as $field=>$label): ?>
            <div><dt><?= $e($label) ?></dt><dd data-user-review="<?= $field ?>"></dd></div>
        <?php endforeach; ?>
        </dl>
        <p>Creating the user enables the extension and assigns any selected DID. OpenWebPBX provisioning instructions follow.</p>
    </section>
    <div class="setup-wizard-footer">
        <a class="admin-link" href="?view=users">Cancel</a>
        <div>
            <button type="button" class="setup-button" data-user-back hidden>Back</button>
            <button type="button" class="setup-button primary" data-user-next hidden>Continue</button>
            <button type="submit" class="setup-button primary">Create user</button>
        </div>
    </div>
</form>
</div>
