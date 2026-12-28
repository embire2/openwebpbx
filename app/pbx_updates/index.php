<?php
require_once dirname(__DIR__,2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';
$updates = new pbx_updates;
if (!$updates->canView()) { http_response_code(403); exit('Access denied.'); }
header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
$error = ''; $notice = ''; $tenant = is_string($_GET['tenant'] ?? null) ? $_GET['tenant'] : '';
try {
    $tenants = $updates->tenants();
    if ($tenant === '' && $tenants) $tenant = $tenants[0]['tenant_uuid'];
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!(new token)->validate('/app/pbx_updates/index.php')) { http_response_code(403); throw new DomainException('Your form expired. Refresh this page.'); }
        $action = $_POST['action'] ?? '';
        if ($action === 'save_instance') { $updates->saveInstance($_POST); $notice = 'Server update settings saved.'; }
        elseif ($action === 'save_client_minimum') { $updates->saveClientMinimumVersion($_POST); $notice = 'Minimum Android release saved for every directly installed phone on this instance.'; }
        elseif ($action === 'save_tenant') { $updates->saveTenant($tenant, $_POST); $notice = 'Android update settings saved for this tenant.'; }
        elseif (is_string($action) && in_array($action, ['check','download','install'], true)) {
            $updates->request($action);
            $notice = $action === 'install'
                ? 'Update requested. Installation waits for a verified download and idle calls.'
                : 'Request queued. The update service will report progress below.';
        }
        else throw new InvalidArgumentException('Choose an update action.');
    }
    $phonePolicy = $tenant !== '' ? $updates->tenantPolicy($tenant) : null;
    $clientMinimum = $updates->clientMinimumVersion();
    $serverPolicy = $updates->instanceAdmin() ? $updates->instancePolicy() : null;
    $status = $updates->instanceAdmin() ? $updates->status() : null;
} catch (DomainException $e) { http_response_code(403); $error = $e->getMessage(); }
catch (InvalidArgumentException|OverflowException $e) { http_response_code(400); $error = $e->getMessage(); }
catch (Throwable) { http_response_code(503); $error = 'Updates are not ready. Ask your instance administrator to finish installing the update service.'; }
$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$formToken = (new token)->create('/app/pbx_updates/index.php');
$csrf = static function() use($e,$formToken) { echo '<input type="hidden" name="'.$e($formToken['name']).'" value="'.$e($formToken['hash']).'">'; };
$document['title'] = 'Software Updates'; require_once PROJECT_ROOT.'/resources/header.php';
?>
<link rel="stylesheet" href="/app/pbx_setup/setup.css?v=4">
<link rel="stylesheet" href="/app/pbx_updates/updates.css?v=1">
<script src="/app/pbx_updates/updates.js?v=3" defer></script>
<main class="pbx-setup">
<header class="setup-heading"><div><span class="setup-eyebrow">OPENWEB PBX</span><h1>Software Updates</h1><p>Keep your server and phones up to date.</p></div><a class="setup-button" href="/tenantadmin/">Tenant Admin</a></header>
<?php if ($error): ?><div class="setup-message error" role="alert"><?= $e($error) ?></div><?php endif; ?>
<?php if ($notice): ?><div class="setup-message" role="status"><?= $e($notice) ?></div><?php endif; ?>
<?php if (isset($status,$serverPolicy)): $controls = $status['server_controls'] ?? null; ?>
<section class="setup-card" data-update-status data-update-version="<?= $e($status['installed_version']) ?>"><h2>Server update</h2>
<?php if ($controls !== null): ?>
<p><strong>Installed version:</strong> <span data-update-version><?= $e($status['installed_version']) ?></span></p>
<p><strong>Available release:</strong> <span data-update-available><?= $e($controls['offered_version'] ?: ($controls['up_to_date'] ? 'Up to date' : 'Awaiting a verified offer')) ?></span></p>
<?php else: ?>
<p><strong>Installed:</strong> <span data-update-version><?= $e($status['installed_version']) ?></span><span data-update-available><?php if ($status['available_version']): ?> · Available: <?= $e($status['available_version']) ?><?php endif; ?></span></p>
<?php endif; ?>
<p role="status" data-update-message><?= $e($status['message']) ?></p>
<?php if ($controls !== null): ?>
<p class="setup-hint" data-update-reported <?= $status['checked_at'] === '' ? 'hidden' : '' ?>>Status reported: <time datetime="<?= $e($status['checked_at']) ?>"><?= $e($status['checked_at']) ?></time></p>
<?php endif; ?>
<p class="setup-hint" data-update-offline <?= $status['service_online'] ? 'hidden' : '' ?>>The update service has not reported recently. Your running PBX is unaffected. An instance administrator can check the update service on the server.</p>
<progress style="width:100%" max="<?= max(1,(int)$status['total_bytes']) ?>" value="<?= (int)$status['progress_bytes'] ?>" aria-label="Download progress" <?= ($controls === null || $status['state'] === 'downloading') && $status['total_bytes'] > 0 && $status['progress_bytes'] < $status['total_bytes'] ? '' : 'hidden' ?>></progress>
<?php if ($controls !== null): ?>
<p class="setup-hint" data-update-verified <?= $controls['download_verified'] ? '' : 'hidden' ?>>Download complete. The checksum matches the signed release.</p>
<?php endif; ?>
<form method="post" class="setup-form"><?php $csrf(); ?><div class="setup-actions">
<?php foreach (['check'=>'Check for updates','download'=>'Download update','install'=>$controls !== null ? 'Update Now' : 'Install when calls finish'] as $action=>$label): ?>
<button class="setup-button<?= $action === 'install' ? ' primary' : '' ?>" name="action" value="<?= $e($action) ?>" <?= $controls !== null ? 'data-update-action="'.$e($action).'"' : '' ?> <?= $controls !== null && !$controls[$action] ? 'disabled' : '' ?>><?= $e($label) ?></button>
<?php endforeach; ?>
<a class="setup-button" href="?<?= $tenant !== '' ? 'tenant='.$e($tenant) : '' ?>">Refresh status</a></div></form>
<?php if ($controls !== null): ?>
<p class="setup-hint">Update Now queues installation for this instance. It checks the complete package and waits for active calls to finish. A manual request can run outside the scheduled window.</p>
<?php endif; ?>
<p class="setup-hint">The server backs up its current state before installing and restarting. The updater reports whether it restored the previous version or needs administrator recovery. This page reconnects when the server returns.</p>
<?php if ($status['recent']): ?><details><summary>Recent requests</summary><?php foreach ($status['recent'] as $request): ?><p><?= $e(ucfirst($request['action']).' · '.$request['status'].' · '.$request['created_at']) ?><?php if ($request['message']): ?><br><?= $e($request['message']) ?><?php endif; ?></p><?php endforeach; ?></details><?php endif; ?>
</section>
<section class="setup-card"><h2><?= PHP_OS_FAMILY === 'Windows' ? 'Windows server updates' : 'Automatic server updates' ?></h2><p>This server hosts every tenant. Only an instance administrator can change its update settings.</p>
<?php if (PHP_OS_FAMILY === 'Windows'): ?>
<p>Windows checks every five minutes and downloads verified updates automatically. By default an administrator chooses when to install. To stop future scheduled installations, select Download automatically and save. An Update Now request stays in the queue.</p>
<?php endif; ?>
<?php if (PHP_OS_FAMILY === 'Windows' && !$serverPolicy['windows_schedule_available']): ?>
<p class="setup-hint">Install the Windows updater repair to enable scheduled installation. You can still use Update Now.</p>
<?php else: ?>
<form method="post" class="setup-form" data-update-schedule><?php $csrf(); ?><input type="hidden" name="action" value="save_instance">
<?php
$options = ['notify'=>['Let me choose','Check for releases. I decide when to download or install.'],'download'=>['Download automatically','Prepare the verified package. I decide when to install.'],'automatic'=>['Install automatically','Allow the updater to install during the daily window once calls finish.']];
if (PHP_OS_FAMILY === 'Windows') unset($options['notify']);
?>
<fieldset class="update-options"><legend>When a new verified release is available</legend><?php foreach ($options as $value=>$option): ?><label class="update-option"><input type="radio" name="mode" value="<?= $e($value) ?>" <?= $serverPolicy['mode']===$value?'checked':'' ?>><span><strong><?= $e($option[0]) ?></strong><small><?= $e($option[1]) ?></small></span></label><?php endforeach; ?></fieldset>
<?php if (PHP_OS_FAMILY === 'Windows'): ?>
<label class="update-option"><input type="checkbox" name="windows_auto_consent" value="1" <?= $serverPolicy['mode']==='automatic'?'checked':'' ?>><span><strong>I authorize automatic installation and PBX restarts for all tenants during this window.</strong><small>Required only for Install automatically. Selecting Download automatically clears this approval.</small></span></label>
<?php endif; ?>
<div class="form-grid"><label>Daily window starts (UTC)<select name="maintenance_hour"><?php for($hour=0;$hour<24;$hour++): ?><option value="<?= $hour ?>" <?= (int)$serverPolicy['maintenance_hour']===$hour?'selected':'' ?>><?= sprintf('%02d:00',$hour) ?></option><?php endfor; ?></select></label><label>Window length<select name="maintenance_duration"><?php for($hours=1;$hours<=6;$hours++): ?><option value="<?= $hours ?>" <?= (int)$serverPolicy['maintenance_duration']===$hours?'selected':'' ?>><?= $hours ?> <?= $hours===1?'hour':'hours' ?></option><?php endfor; ?></select></label></div>
<p class="setup-hint" data-update-local-window hidden></p>
<p class="setup-hint">The schedule is saved in UTC and applies only to automatic installation. Downloads can run outside the window without interrupting calls. If calls remain active through the window, installation waits for the next one.</p><button class="setup-button primary">Save server settings</button></form>
<?php endif; ?></section>
<?php endif; ?>
<section class="setup-card"><h2>Android app updates</h2>
<p class="setup-hint">Download choices below apply to phones installed from our website or GitHub. Google Play phones use their Play Store download and installation settings.</p>
<?php if (!empty($clientMinimum)): ?><p role="status">Every directly installed Android app on this instance must reach <?= $e($clientMinimum) ?> or later. This includes existing and future tenants and phones outside a tenant. Tenant choices below cannot lower this requirement; they apply after a phone reaches this release.</p><?php endif; ?>
<?php if ($updates->instanceAdmin()): ?><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="save_client_minimum"><label>Minimum direct Android release for every phone<input type="text" name="minimum_version" value="<?= $e($clientMinimum??'') ?>" maxlength="17" placeholder="1.0.11" autocomplete="off" pattern="(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})"></label><p class="setup-hint">Publish and verify the signed Android release, then update this server before setting its minimum. This covers all current phones and future enrollments, including phones with no tenant policy. A blank value removes the instance requirement. Installation still waits for a compatible verified release and safe call conditions; Android confirmation still applies. Google Play requires its own published production release.</p><button class="setup-button primary">Save minimum release</button></form><?php endif; ?>
<?php if (!empty($tenants)): ?><form method="get" class="setup-form"><label>Tenant<select name="tenant"><?php foreach($tenants as $item): ?><option value="<?= $e($item['tenant_uuid']) ?>" <?= $tenant===$item['tenant_uuid']?'selected':'' ?>><?= $e($item['tenant_name']) ?></option><?php endforeach; ?></select></label><button class="setup-button">Open tenant settings</button></form><?php else: ?><p>Create a tenant to configure its Android app updates.</p><?php endif; ?>
<?php if (isset($phonePolicy)): ?><form method="post" class="setup-form"><?php $csrf(); ?><input type="hidden" name="action" value="save_tenant"><fieldset class="update-options"><legend>When a new app version is available</legend><?php foreach (['notify'=>['Let users choose','Each person starts the download and installation.'],'download'=>['Download automatically','Each person chooses when to install.'],'required'=>['Require the update','Download automatically, then ask the person to complete installation.']] as $value=>$option): ?><label class="update-option"><input type="radio" name="mode" value="<?= $e($value) ?>" <?= $phonePolicy['mode']===$value?'checked':'' ?>><span><strong><?= $e($option[0]) ?></strong><small><?= $e($option[1]) ?></small></span></label><?php endforeach; ?></fieldset><button class="setup-button primary">Save Android settings</button></form>
<p class="setup-hint">For the direct APK, required updates wait for the complete verified download and active calls to finish. Android may ask the phone owner to allow installation or confirm the update. If Android prevents reopening, tap the app’s notification.</p><p class="setup-hint">For Google Play phones, Require the update shows a prompt only after a compatible version is confirmed as published in Google Play. The app waits for calls before showing that screen. It cannot pause automatic updates started by Google Play; users control those in Play Store settings.</p><p class="setup-hint">Phones on version 1.0.3 need the first updater-enabled APK installed once. Later releases use these settings. Update the server before installing an app release that needs a newer server.</p><?php endif; ?>
</section>
<p><a class="setup-button" href="/app/pbx_updates/windows_phone.php">Windows phone updates</a></p>
<p><a href="https://github.com/embire2/openwebpbx/releases" target="_blank" rel="noopener noreferrer">Release notes and downloads</a></p>
</main>
<?php require_once PROJECT_ROOT.'/resources/footer.php'; ?>
