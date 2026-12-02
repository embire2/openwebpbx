<?php
/** Minibar entries belong to a specific PBX and stay. Until acknowledged they form the PMS delivery queue. */
class pbx_hotel_minibar {
    private PDO $db;
    private const DETAILS = <<<'SQL'
        select c.event_uuid,c.stay_uuid,c.stay_started_at,c.room_number,c.item_code,c.item_name,c.quantity,
               c.created_at,c.posted_at,c.posting_reference,c.phone_ticket,s.folio_reference
        from v_pbx_hotel_minibar_charges c
        join v_pbx_hotel_minibar_stays s using(domain_uuid,stay_uuid)
        SQL;

    public function __construct(?PDO $db=null) {
        $this->db=$db??database::new()->db;
    }

    private function query(string $sql,array $arguments=[]): PDOStatement {
        $statement=$this->db->prepare($sql);
        $statement->execute($arguments);
        return $statement;
    }

    private static function code(mixed $value): string {
        if (!is_string($value) || !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D',$value)) {
            throw new InvalidArgumentException('Use 1 to 32 uppercase letters, numbers, underscores or hyphens for the item code.');
        }
        return $value;
    }

    private static function uuidValue(mixed $value): bool {
        return is_string($value) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value);
    }

    private static function reference(mixed $value,string $field): string {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,95}$/D',$value)) {
            throw new InvalidArgumentException('Enter a valid '.$field.' with up to 96 letters, numbers, periods, colons, underscores or hyphens.');
        }
        return $value;
    }

    private function registerContext(pbx_staff_access $access,bool $forWrite=false): array {
        $config=$access->config($forWrite);
        if (!$access->can('hotel_reception',$config) || !pbx_onboarding::allowsDomain($this->db,$access->domain)) {
            throw new pbx_staff_denied('Minibar access requires hotel reception access to this PBX.');
        }
        return $config;
    }

    public function dashboard(pbx_staff_access $access): array {
        $config=$this->registerContext($access);
        $domain=$access->domain;
        $owner=$access->owner();
        $rooms=$this->query(
            'select r.number,r.room_name,r.occupied,r.stay_uuid,m.folio_reference from v_pbx_hotel_rooms r
             left join v_pbx_hotel_minibar_stays m using(domain_uuid,stay_uuid)
             where r.domain_uuid=? order by r.room_name,r.number',
            [$domain]
        )->fetchAll(PDO::FETCH_ASSOC);
        $rooms=array_values(array_filter(
            $rooms,
            fn(array $room) => $owner || $access->permits('hotel_reception',$room['number'],$config,true)
        ));
        $items=$this->query(
            'select item_code,item_name,enabled from v_pbx_hotel_minibar_items where domain_uuid=?'.
            ($owner?'':' and enabled').' order by item_name,item_code',
            [$domain]
        )->fetchAll(PDO::FETCH_ASSOC);
        $sql=self::DETAILS.' where c.domain_uuid=?';
        $parameters=[$domain];
        if (!$owner) {
            $numbers=array_column($rooms,'number');
            $sql.=$numbers?' and c.room_number in ('.implode(',',array_fill(0,count($numbers),'?')).')':' and false';
            array_push($parameters,...$numbers);
        }
        $activity=$this->query($sql.' order by c.created_at desc,c.event_uuid limit 100',$parameters)->fetchAll(PDO::FETCH_ASSOC);
        return ['owner'=>$owner,'rooms'=>$rooms,'items'=>$items,'activity'=>$activity];
    }

    public function saveItem(pbx_staff_access $access,array $input): void {
        $this->registerContext($access);
        if (!$access->owner()) {
            throw new pbx_staff_denied('A PBX administrator manages the minibar catalog.');
        }
        $code=self::code($input['item_code']??null);
        $name=is_string($input['item_name']??null)?trim($input['item_name']):'';
        if ($name==='' || !mb_check_encoding($name,'UTF-8') || mb_strlen($name)>80 || preg_match('/[\x00-\x1f\x7f]/',$name)) {
            throw new InvalidArgumentException('Enter an item name of up to 80 characters.');
        }
        $enabled=$input['enabled']??'';
        if (!in_array($enabled,['0','1'],true)) {
            throw new InvalidArgumentException('Choose whether this item is available.');
        }
        $this->query(
            'insert into v_pbx_hotel_minibar_items(domain_uuid,item_code,item_name,enabled,updated_by)
             values(?,?,?,cast(? as boolean),?) on conflict(domain_uuid,item_code) do update
             set item_name=excluded.item_name,enabled=excluded.enabled,updated_by=excluded.updated_by,updated_at=now()',
            [$access->domain,$code,$name,$enabled==='1'?'true':'false',$access->actor]
        );
    }

    private static function roomAndStay(array $input): array {
        $room=$input['room_number']??null;
        $stay=$input['stay_uuid']??null;
        if (!is_string($room) || !preg_match('/^[0-9]{1,10}$/D',$room) || !self::uuidValue($stay)) {
            throw new InvalidArgumentException('Select a checked-in room.');
        }
        return [$room,$stay];
    }

    private function lockStay(string $domain,string $room,string $stay): string {
        $started=$this->query(
            'select checked_in_at from v_pbx_hotel_rooms where domain_uuid=? and number=? and occupied and stay_uuid=? for update',
            [$domain,$room,$stay]
        )->fetchColumn();
        if (!$started) {
            throw new UnexpectedValueException('The room or stay has changed. Refresh Minibar and select the current stay.');
        }
        return $started;
    }

    private function storeFolio(string $domain,string $stay,string $folio): void {
        $this->query(
            'insert into v_pbx_hotel_minibar_stays(domain_uuid,stay_uuid,folio_reference)
             values(?,?,?) on conflict(domain_uuid,stay_uuid) do nothing',
            [$domain,$stay,$folio]
        );
        $bound=$this->query(
            'select folio_reference from v_pbx_hotel_minibar_stays where domain_uuid=? and stay_uuid=?',
            [$domain,$stay]
        )->fetchColumn();
        if ($bound!==$folio) {
            throw new UnexpectedValueException('This stay already has a different hotel folio reference. Use its saved reference.');
        }
    }

    public function linkFolio(pbx_staff_access $access,array $input): void {
        [$room,$stay]=self::roomAndStay($input);
        $folio=self::reference($input['folio_reference']??null,'hotel folio reference');
        $this->db->beginTransaction();
        try {
            $config=$this->registerContext($access,true);
            $access->requireNumber('hotel_reception',$room,$config,true);
            $this->lockStay($access->domain,$room,$stay);
            $this->storeFolio($access->domain,$stay,$folio);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function submit(pbx_staff_access $access,array $input): string {
        [$room,$stay]=self::roomAndStay($input);
        $event=$input['event_uuid']??null;
        $code=self::code($input['item_code']??null);
        $folio=self::reference($input['folio_reference']??null,'hotel folio reference');
        $quantity=$input['quantity']??null;
        if (!self::uuidValue($event) || !(is_string($quantity) || is_int($quantity)) ||
            !preg_match('/^[1-9][0-9]?$/D',(string)$quantity)) {
            throw new InvalidArgumentException('Select a checked-in room and enter a quantity from 1 to 99.');
        }
        $domain=$access->domain;
        $this->db->beginTransaction();
        try {
            $config=$this->registerContext($access,true);
            $access->requireNumber('hotel_reception',$room,$config,true);
            $this->query(
                "select pg_advisory_xact_lock(hashtextextended('hotel-minibar:'||?::text||':'||?::text,0))",
                [$domain,$event]
            );
            $prior=$this->query(
                'select c.room_number,c.stay_uuid,c.item_code,c.quantity,c.submitted_by,s.folio_reference
                 from v_pbx_hotel_minibar_charges c join v_pbx_hotel_minibar_stays s using(domain_uuid,stay_uuid)
                 where c.domain_uuid=? and c.event_uuid=?',
                [$domain,$event]
            )->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                if ($prior['submitted_by']!==$access->actor || $prior['room_number']!==$room ||
                    $prior['stay_uuid']!==$stay || $prior['item_code']!==$code ||
                    (int)$prior['quantity']!==(int)$quantity || $prior['folio_reference']!==$folio) {
                    throw new UnexpectedValueException('This entry was already submitted with different details. Refresh Minibar before adding another item.');
                }
                $this->db->commit();
                return $event;
            }
            $started=$this->lockStay($domain,$room,$stay);
            $name=$this->query(
                'select item_name from v_pbx_hotel_minibar_items where domain_uuid=? and item_code=? and enabled for share',
                [$domain,$code]
            )->fetchColumn();
            if ($name===false) {
                throw new InvalidArgumentException('Choose an available minibar item.');
            }
            $this->storeFolio($domain,$stay,$folio);
            $this->query(
                'insert into v_pbx_hotel_minibar_charges(domain_uuid,event_uuid,stay_uuid,stay_started_at,room_number,
                   item_code,item_name,quantity,submitted_by) values(?,?,?,?,?,?,?,?,?)',
                [$domain,$event,$stay,$started,$room,$code,$name,(int)$quantity,$access->actor]
            );
            $this->db->commit();
            return $event;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function connect(string $authorization,string $address): string {
        $key=(new pbx_access_keys($this->db))->authenticate($authorization,$address);
        $domain=$key['domain_uuid']??'';
        if ($key['scopes']!==[pbx_access_keys::HOTEL_MINIBAR_SCOPE] || !is_string($domain) || !is_uuid($domain) ||
            !pbx_onboarding::allowsDomain($this->db,$domain)) {
            throw new pbx_api_access_denied('Use a minibar connector key limited to one active PBX.');
        }
        $requestDomain=pbx_tenant_domains::requestDomain($this->db,$_SERVER);
        if ($requestDomain!=='' && $requestDomain!==$domain) {
            throw new pbx_api_access_denied('This connector key is for a different PBX.');
        }
        return $domain;
    }

    public function pending(string $domain): array {
        $rows=$this->query(
            self::DETAILS.' where c.domain_uuid=? and c.posted_at is null order by c.created_at,c.event_uuid limit 100',
            [$domain]
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['quantity']=(int)$row['quantity'];
            unset($row['posted_at'],$row['posting_reference'],$row['phone_ticket']);
        }
        return $rows;
    }

    public function acknowledge(string $domain,array $payload): array {
        $event=$payload['event_uuid']??null;
        $reference=self::reference($payload['posting_reference']??null,'posting reference');
        if (!self::uuidValue($event)) {
            throw new InvalidArgumentException('A valid event UUID is required.');
        }
        $row=$this->query(
            'update v_pbx_hotel_minibar_charges set posted_at=coalesce(posted_at,now()),
               posting_reference=coalesce(posting_reference,?)
             where domain_uuid=? and event_uuid=? and (posting_reference is null or posting_reference=?)
             returning event_uuid,posted_at,posting_reference',
            [$reference,$domain,$event,$reference]
        )->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
        if ($this->query(
            'select 1 from v_pbx_hotel_minibar_charges where domain_uuid=? and event_uuid=?',[$domain,$event]
        )->fetchColumn()) {
            throw new UnexpectedValueException('The charge already has a different posting reference.');
        }
        throw new OutOfBoundsException('The charge is unavailable to this connector.');
    }
}
