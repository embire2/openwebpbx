<?php

/** Phone-only hotel feature settings for the selected, active PBX. */
final class pbx_hotel_phone {
    private PDO $db;
    private string $domain;
    private pbx_admin $admin;

    public function __construct(?PDO $db=null) {
        $this->db=$db??database::new()->db;
        $this->admin=new pbx_admin($this->db);
        $this->domain=$_SESSION['domain_uuid'];
        if(!$this->query("select 1 from v_domains d where d.domain_uuid=? and d.domain_enabled='true'
            and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
              where s.domain_uuid=d.domain_uuid and not t.enabled)",[$this->domain])->fetchColumn()){
            throw new RuntimeException('Choose an active PBX.');
        }
    }

    private function query(string $sql,array $parameters): PDOStatement {
        $statement=$this->db->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public function settings(): array {
        $row=$this->query("select wake_code,housekeeping_code,array_to_json(housekeeping_phones) as phones
             from v_pbx_hotel_phone_settings where domain_uuid=?",[$this->domain])->fetch(PDO::FETCH_ASSOC);
        return $row?array_replace($row,['phones'=>json_decode($row['phones'],true,512,JSON_THROW_ON_ERROR)])
            :['wake_code'=>'','housekeeping_code'=>'','phones'=>[]];
    }

    public function phoneChoices(?array $config=null): array {
        $config??=$this->admin->config();
        $rooms=array_fill_keys($this->query('select number from v_pbx_hotel_rooms where domain_uuid=?',
            [$this->domain])->fetchAll(PDO::FETCH_COLUMN),true);
        $rows=$this->query("select extension_uuid,extension from v_extensions where domain_uuid=? and enabled='true'",
            [$this->domain])->fetchAll(PDO::FETCH_KEY_PAIR);
        $choices=[];
        foreach($config['users']??[] as $number=>$user){
            $id=$user['extension_uuid']??'';
            if(!empty($user['enabled'])&&is_uuid($id)&&!isset($rooms[$number])&&isset($rows[$id])&&$rows[$id]===($user['auth_id']??null)){
                $choices[$id]=['number'=>(string)$number,'label'=>(string)$number.' · '.($user['name']??'')];
            }
        }
        uasort($choices,static fn(array $left,array $right): int=>strnatcmp($left['number'],$right['number']));
        return $choices;
    }

    private function code(array $input,string $key): string {
        $value=$input[$key]??'';
        if(!is_string($value))throw new InvalidArgumentException('Enter a valid hotel phone code.');
        $value=trim($value);
        if($value!==''&&!preg_match('/^\*88[0-9]{3}$/D',$value)){
            throw new InvalidArgumentException('Use *88 followed by three digits. Leave a code blank to turn it off.');
        }
        return $value;
    }

    private function requireFreeCode(string $code,array $config): void {
        if($code==='')return;
        if(in_array($code,pbx_service_codes::NUMBERS,true)
            ||in_array($code,$config['calling_rules']['emergency_numbers']??[],true)
            ||$this->query("select 1 from v_dialplans where (domain_uuid=? or domain_uuid is null)
                and dialplan_enabled='true' and dialplan_number=?",[$this->domain,$code])->fetchColumn()){
            throw new InvalidArgumentException($code.' is already assigned. Choose a different hotel phone code.');
        }
        foreach($config['outbound_rules']??[] as $rule){
            foreach(explode(',',(string)($rule['prefix']??'')) as $prefix){
                $prefix=trim($prefix);
                if(str_starts_with($prefix,'*')&&str_starts_with($code,$prefix)){
                    throw new InvalidArgumentException($code.' overlaps a provider feature code. Choose a different hotel phone code.');
                }
            }
        }
    }

    public function save(array $input): void {
        $wake=$this->code($input,'wake_code');
        $housekeeping=$this->code($input,'housekeeping_code');
        if($wake!==''&&$wake===$housekeeping)throw new InvalidArgumentException('Use a different code for each menu.');
        $submitted=$input['housekeeping_phones']??[];
        if(!is_array($submitted)||count($submitted)>250)throw new InvalidArgumentException('Choose up to 250 staff phones.');

        $this->db->beginTransaction();
        try{
            $config=$this->admin->config(true);
            $this->requireFreeCode($wake,$config);
            $this->requireFreeCode($housekeeping,$config);
            $choices=$this->phoneChoices($config);
            $ids=[];
            foreach($submitted as $id){
                if(!is_string($id)||!isset($choices[$id]))throw new InvalidArgumentException('Choose enabled staff phones from this PBX.');
                $ids[$id]=$id;
            }
            if($housekeeping!==''&&!$ids)throw new InvalidArgumentException('Choose at least one staff phone for housekeeping.');
            $this->query("insert into v_pbx_hotel_phone_settings(domain_uuid,wake_code,housekeeping_code,housekeeping_phones)
              values (?,?,?,cast(? as uuid[])) on conflict (domain_uuid) do update set
              wake_code=excluded.wake_code,housekeeping_code=excluded.housekeeping_code,housekeeping_phones=excluded.housekeeping_phones",
              [$this->domain,$wake,$housekeeping,'{'.implode(',',$ids).'}']);
            $this->query("insert into v_pbx_hotel_events(event_uuid,domain_uuid,room_number,action,detail,user_uuid)
              values(gen_random_uuid(),?,'','phone_settings','Hotel phone settings saved',?)",[$this->domain,$_SESSION['user_uuid']]);
            $this->db->commit();
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }
}
