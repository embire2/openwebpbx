<?php
require_once dirname(__DIR__, 2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

if (!in_array(PHP_OS_FAMILY,['Linux','Windows'],true) || !(new pbx_staff_access)->owner()) {
    http_response_code(403);
    exit('PBX administrator access required.');
}

const VC_RECORDINGS_PATH = '/app/pbx_vc_recordings/';
const VC_RECORDINGS_PAGE_SIZE = 25;

// The selected PBX is authoritative. A token issued on another PBX is invalid here.
$domain = $_SESSION['domain_uuid'];
$tokenKey = VC_RECORDINGS_PATH.$domain;
$db = database::new()->db;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 10000],
]) ?: 1;
$error = '';
$notice = '';
$email = '';
$recordings = [];
$hasNext = false;
$ready = false;
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

try {
    if (!(new pbx_admin($db))->restored()) {
        throw new DomainException('Open a configured PBX to use VC Recordings.');
    }

    $email = pbx_vc_recordings::email($db, $domain);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!(new token)->validate($tokenKey)) {
            throw new DomainException('The form expired or you switched PBXs. Refresh the page and try again.');
        }
        try {
            $address = $_POST['email'] ?? null;
            if (!is_string($address)) {
                throw new InvalidArgumentException('Enter a valid email address.');
            }
            $address = trim($address);
            pbx_vc_recordings::saveEmail($db, $domain, $address);
            $_SESSION['pbx_vc_recordings_notice'][$domain] = $address === ''
                ? 'Email delivery turned off.'
                : 'Email delivery saved.';
            header('Location: '.PROJECT_PATH.VC_RECORDINGS_PATH, true, 303);
            exit;
        } catch (InvalidArgumentException $ex) {
            http_response_code(400);
            $error = $ex->getMessage();
        }
    }

    $recordings = pbx_vc_recordings::listing($db, $domain, $page - 1, VC_RECORDINGS_PAGE_SIZE);
    $hasNext = count($recordings) > VC_RECORDINGS_PAGE_SIZE;
    if ($hasNext) {
        array_pop($recordings);
    }
    $notice = $_SESSION['pbx_vc_recordings_notice'][$domain] ?? '';
    unset($_SESSION['pbx_vc_recordings_notice'][$domain]);
    $csrf = (new token)->create($tokenKey);
    $ready = true;
} catch (DomainException $ex) {
    http_response_code(403);
    $error = $ex->getMessage();
} catch (Throwable) {
    http_response_code(503);
    $error = 'VC Recordings is unavailable. Please try again later.';
}

$deliveryLabels = [
    'disabled' => 'Off',
    'pending' => 'Pending',
    'queued' => 'Queued',
    'waiting' => 'Queued',
    'trying' => 'Sending',
    'sent' => 'Sent',
    'failed' => 'Delivery failed',
    'skipped' => 'Not emailed',
];
$document['title'] = 'VC Recordings · Admin';
require_once PROJECT_ROOT.'/resources/header.php';
?>
<link rel="stylesheet" href="<?= PROJECT_PATH ?>/app/pbx_setup/setup.css?v=5">
<main class="pbx-setup">
    <header class="setup-heading">
        <div>
            <span class="setup-eyebrow">OPENWEB PBX · VOICE &amp; CHAT</span>
            <h1>VC Recordings</h1>
            <p>Listen to calls recorded through incoming destinations in <?= $escape($_SESSION['domain_name']) ?>.</p>
        </div>
        <a class="setup-button" href="<?= PROJECT_PATH ?>/app/pbx_setup/?view=voice">Voice &amp; Chat</a>
    </header>
    <?php if ($error !== ''): ?>
        <div class="setup-message error" role="alert"><?= $escape($error) ?></div>
    <?php endif; ?>
    <?php if ($notice !== ''): ?>
        <div class="setup-message" role="status"><?= $escape($notice) ?></div>
    <?php endif; ?>
    <?php if ($ready): ?>
        <section class="setup-card">
            <h2>Email Recordings</h2>
            <p>Send a Play recording link for each new recording using this server’s outgoing mail settings. Leave the address blank to turn email delivery off.</p>
            <form method="post" action="<?= PROJECT_PATH.VC_RECORDINGS_PATH ?>" class="setup-form">
                <input type="hidden" name="<?= $escape($csrf['name']) ?>" value="<?= $escape($csrf['hash']) ?>">
                <label for="vc-email">Recipient email
                    <input id="vc-email" name="email" type="email" autocomplete="email" maxlength="254" value="<?= $escape($email) ?>" aria-describedby="vc-email-help">
                </label>
                <p class="setup-hint" id="vc-email-help">Anyone with the emailed link can listen for up to seven days. In email apps that block embedded audio, the Play recording link opens a browser.</p>
                <div class="setup-actions">
                    <button type="submit" class="setup-button primary">Save Email Settings</button>
                </div>
            </form>
        </section>
        <section class="setup-card">
            <h2>Recent recordings</h2>
            <p>Recordings are kept for seven days. To record incoming calls, select <strong>Record All Calls</strong> when editing a DID number.</p>
            <a class="setup-button" href="<?= PROJECT_PATH ?>/app/pbx_setup/?view=incoming">DID Numbers</a>
            <?php if (!$recordings): ?>
                <p>No recordings on this page.</p>
            <?php else: ?>
                <div class="setup-table-wrap">
                    <table class="setup-table">
                        <thead>
                            <tr><th scope="col">Recorded at</th><th scope="col">Caller</th><th scope="col">DID Number</th><th scope="col">Email</th><th scope="col">Play</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recordings as $recording): ?>
                                <?php $file = PROJECT_PATH.VC_RECORDINGS_PATH.'media.php?id='.rawurlencode($recording['recording_uuid']); ?>
                                <tr>
                                    <td><?= $escape($recording['created_at']) ?></td>
                                    <td><?= $escape($recording['caller_id'] ?: 'Unknown') ?></td>
                                    <td><?= $escape($recording['destination_number'] ?: 'Unknown') ?></td>
                                    <td><?= $escape($deliveryLabels[$recording['delivery_state']] ?? '—') ?></td>
                                    <td>
                                        <audio class="admin-audio" controls preload="none" src="<?= $escape($file) ?>" aria-label="Call recording">
                                            <a href="<?= $escape($file) ?>">Play recording</a>
                                        </audio>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($page > 1 || $hasNext): ?>
                <nav class="setup-actions" aria-label="Recording pages">
                    <?php if ($page > 1): ?>
                        <a class="setup-button" href="?page=<?= $page - 1 ?>">Previous</a>
                    <?php endif; ?>
                    <span>Page <?= $page ?></span>
                    <?php if ($hasNext): ?>
                        <a class="setup-button" href="?page=<?= $page + 1 ?>">Next</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php require_once PROJECT_ROOT.'/resources/footer.php'; ?>
