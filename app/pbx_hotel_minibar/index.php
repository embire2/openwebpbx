<?php
require_once dirname(__DIR__,2).'/resources/require.php';
require_once PROJECT_ROOT.'/resources/check_auth.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (!in_array(PHP_OS_FAMILY,['Linux','Windows'],true)) {
    http_response_code(404);
    exit('Minibar is unavailable on this release.');
}
$url='/app/pbx_hotel_minibar/';
$tokenPath=$url.'index.php';
$error='';
$notice=$_SESSION['pbx_minibar_notice']??'';
unset($_SESSION['pbx_minibar_notice']);
$selection=is_string($_GET['room']??null)?$_GET['room']:'';
$entryID=uuid();
$draft=[];
$access=new pbx_staff_access;
$minibar=new pbx_hotel_minibar;
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        if (!(new token)->validate($tokenPath) || ($_POST['domain_uuid']??null)!==$access->domain) {
            throw new pbx_staff_denied('Your form expired or its PBX changed. Refresh Minibar and try again.');
        }
        $action=$_POST['action']??'';
        if ($action==='record') {
            $draft=$_POST;
            $selection=is_string($_POST['room_number']??null)?$_POST['room_number']:'';
            if (is_string($_POST['event_uuid']??null) && is_uuid($_POST['event_uuid'])) {
                $entryID=$_POST['event_uuid'];
            }
            $minibar->submit($access,$_POST);
            $_SESSION['pbx_minibar_notice']='Minibar entry saved for delivery to your hotel system.';
            header('Location: '.$url.'?room='.rawurlencode($selection),true,303);
        } elseif ($action==='link_folio') {
            $draft=$_POST;
            $selection=is_string($_POST['room_number']??null)?$_POST['room_number']:'';
            $minibar->linkFolio($access,$_POST);
            $_SESSION['pbx_minibar_notice']='Hotel folio linked. Authorized housekeeping phones can now record numeric minibar items.';
            header('Location: '.$url.'?room='.rawurlencode($selection),true,303);
        } elseif ($action==='item') {
            $minibar->saveItem($access,$_POST);
            $_SESSION['pbx_minibar_notice']='Minibar catalog updated.';
            header('Location: '.$url.'#catalog',true,303);
        } else {
            throw new InvalidArgumentException('Choose a minibar action.');
        }
        exit;
    }
} catch (pbx_staff_denied $exception) {
    http_response_code(403);
    $error=$exception->getMessage();
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    $error=$exception->getMessage();
} catch (UnexpectedValueException $exception) {
    http_response_code(409);
    $error=$exception->getMessage();
} catch (Throwable) {
    http_response_code(503);
    $error='Minibar could not save the change. Please try again.';
}
try {
    $data=$minibar->dashboard($access);
} catch (pbx_staff_denied) {
    http_response_code(403);
    exit('Minibar needs hotel reception access to your active PBX.');
} catch (Throwable) {
    http_response_code(503);
    exit('Minibar is temporarily unavailable.');
}
$occupied=array_values(array_filter($data['rooms'],static fn(array $room)=>$room['occupied']&&$room['stay_uuid']));
$selected=null;
foreach ($occupied as $room) {
    if ($room['number']===$selection) {
        $selected=$room;
        break;
    }
}
if (!$selected || ($draft['stay_uuid']??null)!==$selected['stay_uuid']) {
    $entryID=uuid();
    $draft=[];
}
$available=array_values(array_filter($data['items'],static fn(array $item)=>$item['enabled']));
$escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$formToken=(new token)->create($tokenPath);
$csrf=static function() use ($formToken,$escape,$access): void {
    echo '<input type="hidden" name="'.$escape($formToken['name']).'" value="'.$escape($formToken['hash']).'">';
    echo '<input type="hidden" name="domain_uuid" value="'.$escape($access->domain).'">';
};
$document['title']='Hotel Minibar';
require_once PROJECT_ROOT.'/resources/header.php';
?>
<link rel="stylesheet" href="/app/pbx_setup/setup.css?v=4">
<main class="pbx-setup">
<header class="setup-heading">
    <h1>Hotel Minibar</h1>
    <a class="setup-button" href="/app/pbx_setup/hotel.php">Hotel Services</a>
</header>
<?php if ($error): ?><p class="setup-message error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="setup-message" role="status"><?= $escape($notice) ?></p><?php endif; ?>
<section class="setup-card">
    <h2>Record an item</h2>
    <?php if (!$occupied): ?>
        <p>Check in an accessible room to add minibar items.</p>
    <?php elseif (!$available): ?>
        <p>Add an available item to the minibar catalog first.</p>
    <?php else: ?>
        <form method="get" action="<?= $escape($url) ?>" class="setup-form">
            <label>Room
                <select name="room" required>
                    <option value="">Choose a checked-in room</option>
                    <?php foreach ($occupied as $room): ?>
                    <option value="<?= $escape($room['number']) ?>" <?= $selected&&$selected['number']===$room['number']?'selected':'' ?>>
                        <?= $escape($room['room_name'].' · '.$room['number']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="setup-button" type="submit">Select room</button>
        </form>
        <?php if ($selected): ?>
        <form method="post" action="<?= $escape($url.'?room='.rawurlencode($selection)) ?>" class="setup-form">
            <?php $csrf(); ?>
            <input type="hidden" name="room_number" value="<?= $escape($selected['number']) ?>">
            <input type="hidden" name="stay_uuid" value="<?= $escape($selected['stay_uuid']) ?>">
            <input type="hidden" name="event_uuid" value="<?= $escape($entryID) ?>">
            <div class="setup-fields">
                <label>Hotel folio reference
                    <input name="folio_reference" maxlength="96" autocomplete="off" required
                        <?php if ($selected['folio_reference']!==null): ?>readonly<?php endif; ?>
                        value="<?= $escape($selected['folio_reference']??(is_string($draft['folio_reference']??null)?$draft['folio_reference']:'')) ?>">
                </label>
                <label>Minibar item
                    <select name="item_code" required>
                        <?php foreach ($available as $item): ?>
                        <option value="<?= $escape($item['item_code']) ?>" <?= ($draft['item_code']??null)===$item['item_code']?'selected':'' ?>><?= $escape($item['item_name'].' · '.$item['item_code']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Quantity<input name="quantity" type="number" min="1" max="99" value="<?= $escape(is_string($draft['quantity']??null)?$draft['quantity']:'1') ?>" required></label>
            </div>
            <p class="setup-hint">Use the folio reference in your hotel system. It stays with this guest’s stay, including room moves.</p>
            <button class="setup-button primary" type="submit" name="action" value="record">Record item</button>
            <?php if ($selected['folio_reference']===null): ?>
            <button class="setup-button" type="submit" name="action" value="link_folio">Link folio for phone entry</button>
            <?php endif; ?>
        </form>
        <?php elseif ($selection!==''): ?>
        <p role="status">Select a current checked-in room you can manage.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($data['owner']): ?>
<section class="setup-card" id="catalog">
    <h2>Catalog</h2>
    <form method="post" action="<?= $escape($url) ?>#catalog" class="setup-form">
        <?php $csrf(); ?>
        <input type="hidden" name="action" value="item">
        <div class="setup-fields">
            <label>Item code<input name="item_code" maxlength="32" required pattern="[A-Z0-9][A-Z0-9_\-]{0,31}"></label>
            <label>Item name<input name="item_name" maxlength="80" required></label>
            <label>Availability<select name="enabled"><option value="1">Available</option><option value="0">Unavailable</option></select></label>
        </div>
        <p class="setup-hint">Use the matching item code from your hotel system. Saving an existing code edits it.</p>
        <button class="setup-button" type="submit">Save catalog item</button>
    </form>
    <?php if ($data['items']): ?>
    <ul>
        <?php foreach ($data['items'] as $item): ?>
        <li><?= $escape($item['item_name'].' · '.$item['item_code'].' · '.($item['enabled']?'Available':'Unavailable')) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
<section class="setup-card">
    <h2>Connect a hotel system</h2>
    <p>Create a key for this PBX with only the minibar connector permission. Configure your connector to retrieve and acknowledge entries at <code><?= $escape(pbx_paths::url().$url.'pms.php') ?></code>.</p>
    <a class="setup-button" href="/app/pbx_api_keys/?purpose=minibar&amp;domain=<?= $escape(rawurlencode($access->domain)) ?>#create-api-key">Create connector key</a>
</section>
<?php endif; ?>

<section class="setup-card">
    <h2>Recent minibar entries</h2>
    <?php if ($data['activity']): ?>
    <div style="overflow:auto">
        <table>
            <thead><tr><th scope="col">Recorded</th><th scope="col">Room</th><th scope="col">Folio</th><th scope="col">Item</th><th scope="col">Quantity</th><th scope="col">Entry</th><th scope="col">Delivery</th></tr></thead>
            <tbody>
            <?php foreach ($data['activity'] as $entry): ?>
            <tr>
                <td><?= $escape($entry['created_at']) ?></td>
                <td><?= $escape($entry['room_number']) ?></td>
                <td><?= $escape($entry['folio_reference']) ?></td>
                <td><?= $escape($entry['item_name']) ?></td>
                <td><?= $escape($entry['quantity']) ?></td>
                <td><?= $escape($entry['phone_ticket']!==null?'Phone · '.$entry['phone_ticket']:'Web') ?></td>
                <td><?= $escape($entry['posted_at']?'Posted · '.$entry['posting_reference']:'Waiting for hotel system') ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <p>No entries yet.</p>
    <?php endif; ?>
</section>
</main>
<?php require_once PROJECT_ROOT.'/resources/footer.php'; ?>
