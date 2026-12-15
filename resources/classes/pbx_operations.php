<?php
/** Call requests and Hotel Services within the current configured PBX. */
class pbx_operations {
    public const ROOM_STATUSES = [
        'clean' => 'Clean', 'dirty' => 'Dirty', 'inspected' => 'Inspected', 'maintenance' => 'Maintenance',
    ];

    private readonly PDO $db;
    private readonly string $domain;
    private readonly pbx_staff_access $access;

    public function __construct(?PDO $db = null, ?pbx_staff_access $access = null) {
        $this->db = $db ?? database::new()->db;
        $this->access = $access ?? new pbx_staff_access($this->db);
        $this->domain = $this->access->domain;
    }

    private function query(string $sql, array $params = []): PDOStatement {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function hotelScope(?array $config = null): array {
        $config ??= $this->access->config();
        $owner = $this->access->owner();
        $reception = $owner ? [] : $this->access->departments('hotel_reception', $config);
        $housekeeping = $owner ? [] : $this->access->departments('hotel_housekeeping', $config);
        if (!$owner && $reception === [] && $housekeeping === []) {
            throw new pbx_staff_denied('Hotel Services are unavailable for your role.');
        }
        return ['owner' => $owner, 'reception' => $reception, 'housekeeping' => $housekeeping];
    }

    private function allowedRoom(array $scope, array $config, string $number, string $capability): bool {
        if ($scope['owner']) return true;
        if (!isset($config['users'][$number])) return false;
        $departments = pbx_departments::memberships($config, $number);
        return $departments !== [] && array_diff($departments, $scope[$capability]) === [];
    }

    private function requireRoom(array $scope, array $config, string $number, string $capability): void {
        if (!$this->allowedRoom($scope, $config, $number, $capability)) {
            throw new pbx_staff_denied('Your role does not allow this action for that room.');
        }
    }

    private function callbackAuthority(): void {
        if (!$this->access->owner()) throw new pbx_staff_denied('Administrator access is required for queue callbacks.');
    }

    public function jobs(string $kind): array {
        if (!in_array($kind, ['callback','wakeup'], true)) throw new InvalidArgumentException('Choose a call type.');
        $config = $this->access->config();
        if ($kind === 'callback') {
            $this->callbackAuthority();
        } else {
            $scope = $this->hotelScope($config);
            if (!$scope['owner'] && $scope['reception'] === []) throw new pbx_staff_denied('Wake-up calls require reception access.');
        }
        $args = [$this->domain, $kind];
        $where = 'j.domain_uuid=? and j.kind=?';
        if ($kind === 'wakeup' && !$scope['owner']) {
            $numbers = $this->visibleNumbers($scope, $config, 'reception');
            if ($numbers === []) return [];
            $where .= ' and j.target_number in ('.$this->placeholders($numbers).')';
            array_push($args, ...$numbers);
        }
        if ($kind === 'callback') {
            return $this->query(
                'select job_uuid,queue_number,target_number,state,due_at,created_at,attempts,max_attempts,last_result
                 from v_pbx_jobs j where '.$where.' order by created_at desc limit 200',
                $args
            )->fetchAll(PDO::FETCH_ASSOC);
        }
        $jobs = $this->query(
            "select j.job_uuid,j.queue_number,j.target_number,j.state,j.due_at,j.created_at,j.updated_at,j.attempts,j.max_attempts,
                    j.last_result,coalesce(r.occupied and r.stay_uuid=j.hotel_stay_uuid,false) as current_stay
             from v_pbx_jobs j left join v_pbx_hotel_rooms r on r.domain_uuid=j.domain_uuid and r.number=j.target_number
             where $where order by j.created_at desc limit 200",
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($jobs as &$job) $job['revision'] = $this->jobRevision($job);
        return $jobs;
    }

    public function jobAction(string $id, string $action, ?string $kind = null, ?string $revision = null): void {
        if (!is_uuid($id) || !in_array($action, ['cancel','retry'], true)) {
            throw new InvalidArgumentException('Choose a call request.');
        }
        $this->db->beginTransaction();
        try {
            $config = $this->access->config(true);
            $target = $this->query(
                'select kind,target_number from v_pbx_jobs where domain_uuid=? and job_uuid=?',
                [$this->domain, $id]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$target || ($kind !== null && $kind !== $target['kind'])) {
                throw new InvalidArgumentException('This call request is unavailable.');
            }
            $number = $target['target_number'];
            $wakeup = $target['kind'] === 'wakeup';
            if ($wakeup) {
                $this->requireRoom($this->hotelScope($config), $config, $number, 'reception');
                $room = $this->room($number);
            } else {
                $this->callbackAuthority();
            }
            $job = $this->query(
                'select * from v_pbx_jobs where domain_uuid=? and job_uuid=? and target_number=? for update',
                [$this->domain, $id, $number]
            )->fetch(PDO::FETCH_ASSOC);
            if (!$job || ($revision !== null && !hash_equals($this->jobRevision($job), $revision))) {
                throw new InvalidArgumentException('This call request changed. Refresh and try again.');
            }
            if ($wakeup && (!$room || !$room['occupied'] || $room['stay_uuid'] === null || $room['stay_uuid'] !== $job['hotel_stay_uuid'])) {
                throw new InvalidArgumentException('This wake-up call belongs to an earlier stay.');
            }
            if ($action === 'cancel') {
                $change = $this->query(
                    "update v_pbx_jobs set state='cancelled',updated_at=clock_timestamp(),last_result=?,
                     lease_until=null where domain_uuid=? and job_uuid=? and state in ('waiting','starting')",
                    [$wakeup?'Cancelled by staff':'Cancelled by administrator', $this->domain, $id]
                );
            } else {
                if ($wakeup && $this->activeWakeup($number)) throw new InvalidArgumentException('This room already has an active wake-up call.');
                $ttl = $wakeup ? '20 minutes' : '1 day';
                $change = $this->query(
                    "update v_pbx_jobs set state='waiting',attempts=0,due_at=now(),expires_at=now()+interval '$ttl',
                     last_result='Retry requested',updated_at=clock_timestamp(),agent_number=null,lease_until=null,call_uuid=null
                     where domain_uuid=? and job_uuid=? and state='failed'",
                    [$this->domain, $id]
                );
            }
            if (!$change->rowCount()) throw new InvalidArgumentException('This request has changed. Calls already in progress cannot be cancelled here.');
            if ($wakeup) $this->audit($number, 'wakeup_'.$action, $id);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    /** Entries for housekeepers omit guest names, stay identifiers and do-not-disturb state. */
    public function rooms(string $search = '', string $status = ''): array {
        $config = $this->access->config();
        $scope = $this->hotelScope($config);
        if ($status !== '' && !isset(self::ROOM_STATUSES[$status])) throw new InvalidArgumentException('Choose a room status.');
        $search = mb_strtolower(trim($this->text(['search'=>$search], 'search', 120)));
        $rows = $this->query(
            'select * from v_pbx_hotel_rooms where domain_uuid=? order by room_name,number',
            [$this->domain]
        )->fetchAll(PDO::FETCH_ASSOC);
        $visible = [];
        foreach ($rows as $row) {
            $number = $row['number'];
            $reception = $this->allowedRoom($scope, $config, $number, 'reception');
            if (!$reception && !$this->allowedRoom($scope, $config, $number, 'housekeeping')) continue;
            if ($status !== '' && $row['room_status'] !== $status) continue;
            if ($search !== '' && !str_contains(mb_strtolower($row['room_name'].' '.$number), $search)) continue;
            $row['revision'] = $this->roomRevision($row);
            $row['reception_access'] = $reception;
            if (!$reception) unset($row['guest_name'], $row['do_not_disturb'], $row['checked_in_at'], $row['stay_uuid']);
            $visible[] = $row;
        }
        return $visible;
    }

    public function events(): array {
        $config = $this->access->config();
        $scope = $this->hotelScope($config);
        if (!$scope['owner'] && $scope['reception'] === []) return [];
        $args = [$this->domain];
        $where = 'e.domain_uuid=?';
        if (!$scope['owner']) {
            $numbers = $this->visibleNumbers($scope, $config, 'reception');
            if ($numbers === []) return [];
            $where .= ' and e.room_number in ('.$this->placeholders($numbers).')';
            array_push($args, ...$numbers);
        }
        $detail = $scope['owner'] ? '' : ",'move_from','move_to'";
        return $this->query(
            "select e.room_number,e.action,e.created_at,e.user_uuid,
                    case when e.action in ('check_in','update_guest'$detail) then '' else e.detail end as detail,
                    u.username as staff_name
             from v_pbx_hotel_events e left join v_users u on u.user_uuid=e.user_uuid and u.domain_uuid=e.domain_uuid
             where $where order by e.created_at desc,e.event_uuid desc limit 100",
            $args
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    private function visibleNumbers(array $scope, array $config, string $capability): array {
        $numbers = [];
        foreach (array_keys($config['users'] ?? []) as $key) {
            $number = (string)$key;
            if ($this->allowedRoom($scope, $config, $number, $capability)) $numbers[] = $number;
        }
        return $numbers;
    }

    private function placeholders(array $values): string {
        return implode(',', array_fill(0, count($values), '?'));
    }

    private function text(array $input, string $key, int $max = 80): string {
        $value = $input[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException('Enter a valid '.str_replace('_',' ',$key).'.');
        }
        return trim($value);
    }

    private function number(array $in, string $key): string {
        $number = $this->text($in, $key, 10);
        if (!preg_match('/^[0-9]{1,10}$/D', $number)) throw new InvalidArgumentException('Choose a room phone from this PBX.');
        return $number;
    }

    private function room(string $number): array|false {
        return $this->query(
            'select * from v_pbx_hotel_rooms where domain_uuid=? and number=? for update',
            [$this->domain, $number]
        )->fetch(PDO::FETCH_ASSOC);
    }

    private function roomRevision(array $room): string {
        return hash('sha256', $this->domain.'|'.$room['number'].'|'.$room['updated_at'].'|'.($room['stay_uuid'] ?? ''));
    }

    private function jobRevision(array $job): string {
        return hash('sha256', $this->domain.'|'.$job['job_uuid'].'|'.$job['target_number'].'|'.$job['updated_at'].'|'.$job['state']);
    }

    private function requireRevision(array $in, string $field, array $room, bool $required): void {
        if (!$required && !array_key_exists($field, $in)) return;
        if (!hash_equals($this->roomRevision($room), $this->text($in, $field, 64))) {
            throw new InvalidArgumentException('This room changed. Refresh the room list and try again.');
        }
    }

    public function hotelAction(array $in, bool $web = false): void {
        $action = $this->text($in, 'action');
        if (!in_array($action, ['add_room','remove_room','check_in','check_out','update_guest','move_room','room_settings','housekeeping_status','wakeup'], true)) {
            throw new InvalidArgumentException('Choose a hotel action.');
        }
        if ($web && $action === 'check_out' && ($in['confirm_checkout'] ?? null) !== '1') {
            throw new InvalidArgumentException('Confirm checkout and mailbox clearing.');
        }
        if ($web && $action === 'move_room' && ($in['confirm_move'] ?? null) !== '1') {
            throw new InvalidArgumentException('Confirm the room move and mailbox clearing.');
        }
        $number = $this->number($in, 'number');
        $this->db->beginTransaction();
        $mailboxes = [];
        try {
            $config = $this->access->config(true);
            $scope = $this->hotelScope($config);
            if (in_array($action, ['add_room','remove_room'], true) && !$scope['owner']) throw new pbx_staff_denied('Room setup requires administrator access.');
            if ($action !== 'housekeeping_status' || !$this->allowedRoom($scope, $config, $number, 'housekeeping')) {
                $this->requireRoom($scope, $config, $number, 'reception');
            }
            if (!isset($config['users'][$number])) throw new InvalidArgumentException('Choose a room phone from this PBX.');
            $room = $this->room($number);
            if ($action === 'add_room') {
                $this->addRoom($in, $number, $room);
            } else {
                if (!$room) throw new InvalidArgumentException('Choose a room.');
                $this->requireRevision($in, 'room_revision', $room, $web || !$scope['owner']);
                $detail = '';
                switch ($action) {
                    case 'check_in':
                        if ($room['occupied']) throw new InvalidArgumentException('Check out the previous guest first.');
                        $name = $this->guestName($in);
                        $this->query(
                            'update v_pbx_hotel_rooms set occupied=true,guest_name=?,do_not_disturb=false,checked_in_at=clock_timestamp(),
                             stay_uuid=?,updated_at=clock_timestamp() where domain_uuid=? and number=?',
                            [$name, uuid(), $this->domain, $number]
                        );
                        $mailboxes = [$number];
                        break;
                    case 'check_out':
                        $this->occupied($room);
                        $active = $this->query(
                            "select state from v_pbx_jobs where domain_uuid=? and kind='wakeup' and target_number=?
                             and state in ('waiting','starting','calling') for update",
                            [$this->domain,$number]
                        )->fetchAll(PDO::FETCH_COLUMN);
                        if (in_array('calling', $active, true)) {
                            throw new InvalidArgumentException('Wait until the in-progress wake-up call ends before checking out.');
                        }
                        $this->vacate($number);
                        $this->query(
                            "update v_pbx_jobs set state='cancelled',lease_until=null,last_result='Room checked out',updated_at=clock_timestamp()
                             where domain_uuid=? and target_number=? and kind='wakeup' and state in ('waiting','starting')",
                            [$this->domain, $number]
                        );
                        $mailboxes = [$number];
                        break;
                    case 'update_guest':
                        $this->occupied($room);
                        $this->query('update v_pbx_hotel_rooms set guest_name=?,updated_at=clock_timestamp() where domain_uuid=? and number=?',
                            [$this->guestName($in), $this->domain, $number]);
                        break;
                    case 'move_room':
                        $destination = $this->moveRoom($in, $config, $scope, $room, $web || !$scope['owner']);
                        $mailboxes = [$number,$destination];
                        $this->audit($number,'move_from',$destination);
                        $this->audit($destination,'move_to',$number);
                        break;
                    case 'room_settings':
                    case 'housekeeping_status':
                        $detail = $this->roomSettings($in, $number, $action === 'room_settings');
                        break;
                    case 'wakeup':
                        $detail = $this->scheduleWakeup($in, $room);
                        break;
                    case 'remove_room':
                        if ($room['occupied']) throw new InvalidArgumentException('Check out this room first.');
                        $this->query('delete from v_pbx_hotel_rooms where domain_uuid=? and number=?', [$this->domain,$number]);
                        break;
                }
                if ($action !== 'move_room') $this->audit($number, $action, $detail);
            }
            if ($mailboxes !== []) $this->resetMailboxes($mailboxes, $config);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
        if ($mailboxes !== []) $this->invalidateMailboxes($mailboxes);
    }

    private function addRoom(array $in, string $number, array|false $room): void {
        if ($room) throw new InvalidArgumentException('This phone is already a room.');
        $name = $this->text($in, 'room_name');
        if ($name === '') throw new InvalidArgumentException('Enter a room name.');
        $this->query(
            'insert into v_pbx_hotel_rooms(domain_uuid,number,room_name) values(?,?,?)',
            [$this->domain, $number, $name]
        );
        $this->audit($number, 'add_room', $name);
    }

    private function guestName(array $in): string {
        $name = $this->text($in, 'guest_name');
        if ($name === '') throw new InvalidArgumentException('Enter the guest name.');
        return $name;
    }

    private function occupied(array $room): void {
        if (!$room['occupied'] || $room['stay_uuid'] === null) throw new InvalidArgumentException('Check in the guest first.');
    }

    private function vacate(string $number): void {
        $this->query(
            "update v_pbx_hotel_rooms set occupied=false,guest_name='',do_not_disturb=false,room_status='dirty',
             checked_in_at=null,stay_uuid=null,updated_at=clock_timestamp() where domain_uuid=? and number=?",
            [$this->domain,$number]
        );
    }

    private function moveRoom(array $in, array $config, array $scope, array $source, bool $web): string {
        $this->occupied($source);
        $number = $source['number'];
        // The room selector carries the destination revision without browser scripting.
        if ($web && !isset($in['destination_number'])) {
            $choice = $this->text($in,'destination',80);
            [$in['destination_number'], $in['destination_revision']] = array_pad(explode(':', $choice, 2), 2, '');
        }
        $destination = $this->number($in,'destination_number');
        $this->requireRoom($scope, $config, $destination, 'reception');
        if ($destination === $number || !isset($config['users'][$destination])) throw new InvalidArgumentException('Choose a different room.');
        $target = $this->room($destination);
        if (!$target || $target['occupied']) throw new InvalidArgumentException('Choose a vacant room.');
        $this->requireRevision($in, 'destination_revision', $target, $web);
        $active = $this->query(
            "select target_number,state,hotel_stay_uuid from v_pbx_jobs
             where domain_uuid=? and kind='wakeup' and target_number in (?,?) and state in ('waiting','starting','calling') for update",
            [$this->domain,$number,$destination]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($active as $job) {
            if ($job['target_number'] !== $number || $job['state'] !== 'waiting' || $job['hotel_stay_uuid'] !== $source['stay_uuid']) {
                throw new InvalidArgumentException('Resolve this room’s active wake-up call before moving the guest.');
            }
        }
        $this->vacate($number);
        $this->query(
            'update v_pbx_hotel_rooms set occupied=true,guest_name=?,do_not_disturb=cast(? as boolean),checked_in_at=?,stay_uuid=?,
             updated_at=clock_timestamp() where domain_uuid=? and number=?',
            [$source['guest_name'], $source['do_not_disturb']?'true':'false', $source['checked_in_at'], $source['stay_uuid'], $this->domain, $destination]
        );
        $this->query(
            "update v_pbx_jobs set target_number=?,updated_at=clock_timestamp()
             where domain_uuid=? and kind='wakeup' and target_number=? and hotel_stay_uuid=? and state='waiting'",
            [$destination,$this->domain,$number,$source['stay_uuid']]
        );
        return $destination;
    }

    private function roomSettings(array $in, string $number, bool $reception): string {
        $status = $this->text($in, 'room_status');
        if (!isset(self::ROOM_STATUSES[$status])) throw new InvalidArgumentException('Choose a room status.');
        $dnd = $reception ? ',do_not_disturb=cast(? as boolean)' : '';
        $args = $reception ? [$status,empty($in['do_not_disturb'])?'false':'true'] : [$status];
        $this->query(
            'update v_pbx_hotel_rooms set room_status=?,updated_at=clock_timestamp()'.$dnd.' where domain_uuid=? and number=?',
            [...$args,$this->domain,$number]
        );
        return $reception ? $status.(!empty($in['do_not_disturb']) ? ' · Do Not Disturb on' : ' · Do Not Disturb off') : $status;
    }

    private function activeWakeup(string $number): bool {
        return (bool)$this->query(
            "select 1 from v_pbx_jobs where domain_uuid=? and target_number=? and kind='wakeup' and state in ('waiting','starting','calling')",
            [$this->domain,$number]
        )->fetchColumn();
    }

    private function scheduleWakeup(array $in, array $room): string {
        $this->occupied($room);
        $zone = $this->text($in, 'timezone');
        if (!in_array($zone, DateTimeZone::listIdentifiers(), true)) throw new InvalidArgumentException('Choose a timezone.');
        $value = $this->text($in, 'wake_at', 16);
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone($zone));
        $now = time();
        if (!$time || $time->format('Y-m-d\TH:i') !== $value || $time->getTimestamp() <= $now || $time->getTimestamp() > $now + 604800) {
            throw new InvalidArgumentException('Choose a wake-up time within the next seven days.');
        }
        if ($this->activeWakeup($room['number'])) throw new InvalidArgumentException('This room already has an active wake-up call.');
        $id = uuid();
        $this->query(
            "insert into v_pbx_jobs(job_uuid,domain_uuid,kind,target_number,internal_target,request_key,due_at,expires_at,hotel_stay_uuid)
             values(?,?,'wakeup',?,true,?,?,?,?)",
            [$id,$this->domain,$room['number'],'wakeup/'.$id,$time->format(DATE_ATOM),$time->modify('+20 minutes')->format(DATE_ATOM),$room['stay_uuid']]
        );
        $this->query('update v_pbx_hotel_rooms set updated_at=clock_timestamp() where domain_uuid=? and number=?', [$this->domain,$room['number']]);
        return $time->format('Y-m-d H:i').' '.$zone;
    }

    private function audit(string $number, string $action, string $detail): void {
        $this->query(
            'insert into v_pbx_hotel_events(event_uuid,domain_uuid,room_number,action,detail,user_uuid) values(?,?,?,?,?,?)',
            [uuid(),$this->domain,$number,$action,$detail,$this->access->actor]
        );
    }

    private function resetMailboxes(array $numbers, array $config): void {
        foreach ($numbers as $number) {
            $mailbox = $config['users'][$number]['voicemail_uuid'] ?? '';
            if ($mailbox === '') continue;
            $this->query('delete from v_voicemail_messages where domain_uuid=? and voicemail_uuid=?', [$this->domain,$mailbox]);
            $this->query("delete from v_pbx_media where domain_uuid=? and owner_number=? and category='voicemails'", [$this->domain,$number]);
            $this->query(
                'update v_voicemails set greeting_id=null,voicemail_password=null,voicemail_tutorial=true where domain_uuid=? and voicemail_uuid=?',
                [$this->domain,$mailbox]
            );
            $config['users'][$number]['greeting_id'] = '';
        }
        $this->query('update v_pbx_restore set config=cast(? as jsonb) where domain_uuid=?', [json_encode($config,JSON_THROW_ON_ERROR),$this->domain]);
    }

    private function invalidateMailboxes(array $numbers): void {
        settings::clear_cache();
        $cache = new cache;
        foreach ($numbers as $number) $cache->delete('voicemail:'.$_SESSION['domain_name'].':'.$number);
    }
}
