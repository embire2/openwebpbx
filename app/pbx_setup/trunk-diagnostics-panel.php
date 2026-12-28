<?php
// Render only for a saved trunk on the active PBX. The endpoint checks access again.
if (!isset($admin, $view, $row, $key, $e) || $view !== 'voice' || $key === 'new') {
    http_response_code(404);
    exit;
}
$canCheckTrunk = isset($access) && !$access->owner()
    ? $access->permits('providers', $key, $full, true)
    : permission_exists('gateway_edit');
if (!$canCheckTrunk || !is_uuid($row['gateway_uuid'] ?? '') || !isset($readiness['trunks'][$key])) return;
$trunkDiagnosticsShown = true;
$trunkSnapshot = $readiness['trunks'][$key];
$diagnosticsToken = (new token)->create('/app/pbx_setup/trunk-diagnostics.php');
?>
<link rel="stylesheet" href="/app/pbx_setup/trunk-diagnostics.css?v=1">
<script src="/app/pbx_setup/trunk-diagnostics.js?v=1" defer></script>
<section id="trunk-diagnostics" class="trunk-diag" data-trunk-diagnostics aria-labelledby="trunk-diag-title">
    <div class="trunk-diag-head">
        <div>
            <h3 id="trunk-diag-title">SIP trunk diagnostics</h3>
            <strong class="trunk-diag-name"><?= $e($row['name'] ?? $key) ?></strong>
        </div>
        <form data-trunk-check action="/app/pbx_setup/trunk-diagnostics.php" method="post" hidden>
            <input type="hidden" name="domain_uuid" value="<?= $e($_SESSION['domain_uuid']) ?>">
            <input type="hidden" name="gateway_uuid" value="<?= $e($row['gateway_uuid']) ?>">
            <input type="hidden" name="trunk" value="<?= $e($key) ?>">
            <input type="hidden" data-trunk-token name="<?= $e($diagnosticsToken['name']) ?>" value="<?= $e($diagnosticsToken['hash']) ?>">
            <button type="button" data-trunk-pause class="setup-button">Pause live updates</button>
            <button type="submit" data-provider-check class="setup-button primary">Check now</button>
        </form>
    </div>
    <div class="trunk-diag-result">
        <div class="trunk-diag-line">
            <strong data-trunk-status class="trunk-status <?= $e($trunkSnapshot['tone']) ?>" role="status"><?= $e($trunkSnapshot['status']) ?></strong>
            <span data-trunk-sync></span>
        </div>
        <p data-trunk-message><?= $e($trunkSnapshot['next_step']) ?></p>
        <p data-trunk-advice hidden><strong>Next step</strong> <span data-trunk-next></span></p>
        <dl data-trunk-details hidden></dl>
    </div>
    <p data-trunk-notice role="status" hidden></p>
    <noscript><p>Enable JavaScript for live updates and the connection log.</p></noscript>
    <details data-trunk-log open hidden>
        <summary>Connection and error log <span>Newest first · UTC</span></summary>
        <ol data-trunk-events aria-label="SIP connection events" tabindex="0"></ol>
        <p data-trunk-empty>No events recorded for this trunk.</p>
    </details>
    <p class="setup-hint">Live updates check the saved trunk every 5 seconds. <strong>Check now</strong> also checks the provider address. Your unsaved changes stay in the editor. No registration or call is started.</p>
</section>
