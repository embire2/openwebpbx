<?php
if (!isset($hotelOperations, $hotelHome, $hotelWakeups, $hotelWakeupPage, $csrf, $e, $hotelScope)) { http_response_code(404); exit; }
$hotelOwner = $hotelScope['owner'];
$hotelReception = $hotelOwner || $hotelScope['reception'] !== [];
$hotelBase = strtok($hotelHome, '?');

if ($hotelWakeupPage):
    $jobs = $hotelOperations->jobs('wakeup');
?>
<p>Guests press 1 to confirm. The phone system retries unanswered calls within the delivery window.</p>
<p><a class="setup-button" href="<?= $e($hotelHome) ?>">Back to rooms</a></p>
<div class="setup-table-wrap"><table class="setup-table">
    <thead><tr><th scope="col">Room Phone</th><th scope="col">Status</th><th scope="col">Next Attempt</th><th scope="col">Attempts</th><th scope="col">Result</th><th scope="col">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($jobs as $job): ?>
        <tr><td><?= $e($job['target_number']) ?></td><td><?= $e(ucfirst($job['state'])) ?></td>
            <td><?= $e($job['due_at']) ?></td><td><?= $e($job['attempts'].' / '.$job['max_attempts']) ?></td>
            <td><?= $e($job['last_result']) ?></td>
            <td><?php if ($job['current_stay'] && in_array($job['state'], ['waiting','starting','failed'], true)):
                $retry = $job['state'] === 'failed'; ?>
                <form method="post" action="<?= $e($hotelWakeups) ?>">
                    <?php $csrf(); ?>
                    <input type="hidden" name="action" value="job_action">
                    <input type="hidden" name="job" value="<?= $e($job['job_uuid']) ?>">
                    <input type="hidden" name="job_revision" value="<?= $e($job['revision']) ?>">
                    <button class="setup-button" name="job_action" value="<?= $retry?'retry':'cancel' ?>"><?= $retry?'Retry':'Cancel' ?></button>
                </form>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; if ($jobs === []): ?><tr><td colspan="6">No wake-up calls in your rooms.</td></tr><?php endif; ?>
    </tbody>
</table></div>
<?php
else:
    $roomSearch = is_string($_GET['room_search'] ?? null) ? mb_substr(trim($_GET['room_search']), 0, 120) : '';
    $roomSearch = preg_replace('/[\x00-\x1f\x7f]/', '', $roomSearch);
    $roomStatus = is_string($_GET['room_status'] ?? null) && isset(pbx_operations::ROOM_STATUSES[$_GET['room_status']]) ? $_GET['room_status'] : '';
    $rooms = $hotelOperations->rooms($roomSearch, $roomStatus);
    $allRooms = ($roomSearch !== '' || $roomStatus !== '') && $hotelReception ? $hotelOperations->rooms() : $rooms;
    $vacant = [];
    foreach ($allRooms as $room) {
        if ($room['reception_access'] && !$room['occupied']) $vacant[$room['number'].':'.$room['revision']] = $room['room_name'].' · '.$room['number'];
    }
    $hotelFields = static function (string $action, ?array $room = null) use ($csrf, $e): void {
        $csrf();
        echo '<input type="hidden" name="action" value="hotel_action"><input type="hidden" name="hotel_action" value="'.$e($action).'">';
        if ($room !== null) {
            echo '<input type="hidden" name="number" value="'.$e($room['number']).'"><input type="hidden" name="room_revision" value="'.$e($room['revision']).'">';
        }
    };
?>
<?php if ($hotelReception): ?>
<p>Check guests in and out, manage room phones, and schedule wake-up calls. Checking a room in, out or moving a guest clears the room mailbox index and active greeting. Outside calls are blocked in vacant rooms.</p>
<div class="setup-actions">
    <a class="setup-button" href="<?= $e($hotelWakeups) ?>">Wake-up Calls</a>
    <a class="setup-button" href="/app/pbx_hotel_minibar/">Minibar</a>
    <?php if ($hotelOwner): ?><a class="setup-button" href="/app/pbx_setup/hotel-phone-settings.php">Hotel Phone Menus</a><?php endif; ?>
</div>
<?php else: ?>
<p>Find your assigned rooms and record their housekeeping status.</p>
<?php endif; ?>
<?php if ($hotelOwner):
    $roomNumbers = array_column($allRooms, 'number');
    $choices = [''=>'Choose a room phone'];
    foreach ($c['users'] ?? [] as $number=>$user) {
        if (!in_array((string)$number, $roomNumbers, true)) $choices[$number] = $number.' · '.$user['name'];
    }
?>
<details>
    <summary>Add Room</summary>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields('add_room'); ?>
        <div class="setup-fields">
            <?php $select('number','Room Phone',$choices,'','required'); ?>
            <?php $input('room_name','Room Name','','text','required maxlength="80"'); ?>
        </div>
        <button class="setup-button primary" type="submit">Add Room</button>
    </form>
</details>
<?php endif; ?>
<form method="get" action="<?= $e($hotelBase) ?>" class="setup-form" role="search" aria-label="Search hotel rooms">
    <input type="hidden" name="view" value="hotel">
    <div class="setup-fields">
        <?php $input('room_search','Room Name or Phone',$roomSearch,'search','maxlength="120"'); ?>
        <?php $select('room_status','Room Status',[''=>'All statuses']+pbx_operations::ROOM_STATUSES,$roomStatus); ?>
    </div>
    <div class="setup-actions">
        <button class="setup-button" type="submit">Find Rooms</button>
        <?php if ($roomSearch !== '' || $roomStatus !== ''): ?><a href="<?= $e($hotelHome) ?>">Clear Filters</a><?php endif; ?>
    </div>
</form>
<?php if ($rooms === []): ?><p role="status">No rooms match your search and room access.</p><?php endif; ?>
<?php foreach ($rooms as $room): $reception = $room['reception_access']; ?>
<details class="setup-card">
    <summary><strong><?= $e($room['room_name']) ?></strong> · <?= $e($room['number']) ?>
        · <?= $room['occupied']?'Occupied':'Vacant' ?> · <?= $e(pbx_operations::ROOM_STATUSES[$room['room_status']]) ?></summary>
    <?php if ($reception && $room['occupied']): ?><p>Guest: <?= $e($room['guest_name']) ?></p><?php endif; ?>
    <?php if ($reception): ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields($room['occupied']?'check_out':'check_in', $room); ?>
        <?php if (!$room['occupied']): ?>
            <?php $input('guest_name','Guest Name','','text','required maxlength="80" autocomplete="off"'); ?>
        <?php else: ?>
            <?php $check('confirm_checkout','Clear this room’s mailbox and check out the guest'); ?>
        <?php endif; ?>
        <button class="setup-button primary" type="submit"><?= $room['occupied']?'Check Out':'Check In' ?></button>
    </form>
    <?php if ($room['occupied']): ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields('update_guest',$room); ?>
        <?php $input('guest_name','Guest Name',$room['guest_name'],'text','required maxlength="80" autocomplete="off"'); ?>
        <button class="setup-button" type="submit">Update Guest Name</button>
    </form>
    <?php if ($vacant !== []): ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields('move_room',$room); ?>
        <?php $select('destination','Move Guest to Room',[''=>'Choose a vacant room']+$vacant,'','required'); ?>
        <?php $check('confirm_move','Clear both room mailbox indexes and move the guest'); ?>
        <button class="setup-button" type="submit">Move Guest</button>
    </form>
    <?php endif; endif; endif; ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields($reception?'room_settings':'housekeeping_status',$room); ?>
        <div class="setup-fields">
            <?php $select('room_status','Room Status',pbx_operations::ROOM_STATUSES,$room['room_status']); ?>
            <?php if ($reception): $check('do_not_disturb','Do Not Disturb',(bool)$room['do_not_disturb']); endif; ?>
        </div>
        <button class="setup-button" type="submit"><?= $reception?'Save Room Settings':'Save Room Status' ?></button>
    </form>
    <?php if ($reception && $room['occupied']): ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields('wakeup',$room); ?>
        <h3>Wake-up Call</h3>
        <div class="setup-fields">
            <?php $input('wake_at','Date and Time','','datetime-local','required'); ?>
            <?php $select('timezone','Timezone',array_combine(DateTimeZone::listIdentifiers(),DateTimeZone::listIdentifiers()),$c['timezone']??'UTC'); ?>
        </div>
        <button class="setup-button" type="submit">Schedule Wake-up Call</button>
    </form>
    <?php elseif ($hotelOwner && !$room['occupied']): ?>
    <form method="post" action="<?= $e($hotelHome) ?>" class="setup-form">
        <?php $hotelFields('remove_room',$room); ?>
        <button class="setup-button" type="submit">Remove Room</button>
    </form>
    <?php endif; ?>
</details>
<?php endforeach; ?>
<?php if ($hotelReception): ?>
<h3>Recent Activity</h3>
<div class="setup-table-wrap"><table class="setup-table">
    <thead><tr><th scope="col">Time</th><th scope="col">Room</th><th scope="col">Action</th><th scope="col">Changed By</th><th scope="col">Details</th></tr></thead>
    <tbody>
    <?php $events = $hotelOperations->events(); foreach ($events as $event): ?>
        <tr><td><?= $e($event['created_at']) ?></td><td><?= $e($event['room_number']) ?></td>
            <td><?= $e(ucwords(str_replace('_',' ',$event['action']))) ?></td>
            <td<?php if ($hotelOwner && $event['user_uuid'] !== null): ?> title="<?= $e('Staff account reference '.$event['user_uuid']) ?>"<?php endif; ?>><?= $e($event['staff_name'] ?? ($event['user_uuid'] === null?'Phone menu':'PBX staff')) ?></td>
            <td><?= $e($event['detail']) ?></td></tr>
    <?php endforeach; if ($events === []): ?><tr><td colspan="5">No room changes recorded.</td></tr><?php endif; ?>
    </tbody>
</table></div>
<?php endif; endif; ?>
