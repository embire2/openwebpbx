<?php

/** Root-only preparation of a dedicated SIP account from existing Porta DID stock. */
final class pbx_porta_stock {
    private string $directory;

    public function __construct(private pbx_porta $porta,string $privateIntentDirectory) {
        $directory=rtrim($privateIntentDirectory,'/');
        if(PHP_SAPI!=='cli'||PHP_OS_FAMILY!=='Linux'||!function_exists('posix_geteuid')||posix_geteuid()!==0
            ||$directory===''||realpath($directory)!==$directory||!is_dir($directory)
            ||fileowner($directory)!==0||(fileperms($directory)&0077)!==0){
            throw new RuntimeException('Pre-create a private, root-owned Porta allocation directory.');
        }
        $this->directory=$directory;
    }

    /** The service password is for the encrypted stock importer and must never be printed. */
    public function provision(string $operationUuid,array $dids,int $mainProduct,int $bundle,int $minutes,?int $addonProduct=null,mixed $directBundle=false): array {
        if(!is_bool($directBundle)||($directBundle&&$addonProduct!==null)){
            throw new InvalidArgumentException('Choose a boolean direct bundle option and select only one bundle assignment method.');
        }
        if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$operationUuid)
            ||!array_is_list($dids)||count($dids)<1||count($dids)>2||$mainProduct<1||$bundle<1||$minutes<1
            ||($addonProduct!==null&&($addonProduct<1||$addonProduct===$mainProduct))){
            throw new InvalidArgumentException('Supply an operation UUID, one or two owned DIDs and the approved Porta product, bundle and minutes.');
        }
        $dids=array_map(self::number(...),$dids);
        if(count(array_unique($dids))!==count($dids))throw new InvalidArgumentException('Each DID must be distinct.');
        $lock=$this->lock();
        try{
            return $this->prepare($operationUuid,$dids,$mainProduct,$bundle,$minutes,$addonProduct,$directBundle);
        }finally{
            fclose($lock);
        }
    }

    private static function number(mixed $value): string {
        if(!is_string($value)||!preg_match('/^\+?[1-9][0-9]{7,14}$/D',$value)){
            throw new InvalidArgumentException('Use the full international DID digits from PortaBilling.');
        }
        return ltrim($value,'+');
    }

    private static function id(mixed $value): int {
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false||is_bool($value)||is_float($value))throw new RuntimeException('PortaBilling returned an invalid record identity.');
        return $id;
    }

    private static function optionalId(mixed $value): ?int {
        return in_array($value,[null,'',0,'0'],true)?null:self::id($value);
    }

    private function lock(): mixed {
        $path=$this->directory.'/.stock.lock';
        if(is_link($path)||(file_exists($path)&&!is_file($path)))throw new RuntimeException('Porta allocation lock is invalid.');
        $previous=umask(0077);
        try{$lock=fopen($path,'c');}finally{umask($previous);}
        if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Porta allocation lock is unavailable.');
        return $lock;
    }

    private function receipt(string $file): array {
        if(is_link($file)||!is_file($file)||fileowner($file)!==0||(fileperms($file)&0077)!==0||filesize($file)>8192){
            throw new RuntimeException('The private Porta allocation receipt is invalid.');
        }
        $document=json_decode(file_get_contents($file),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($document)||($document['schema']??null)!==1||!is_array($document['selected']??null)
            ||!is_array($document['requested']??null)||!is_array($document['alias_attempts']??null)
            ||!is_string($document['service_password']??null)||!preg_match('/^Pbx7[a-f0-9]{28}$/D',$document['service_password'])){
            throw new RuntimeException('The private Porta allocation receipt is invalid.');
        }
        return $document;
    }

    private function persist(string $file,array $receipt): void {
        $json=json_encode($receipt,JSON_THROW_ON_ERROR)."\n";
        $tmp=tempnam($this->directory,'.stock-');
        if($tmp===false)throw new RuntimeException('Cannot write the private Porta allocation receipt.');
        try{
            $handle=fopen($tmp,'wb');
            if(!$handle)throw new RuntimeException('Cannot write the private Porta allocation receipt.');
            try{
                if(fwrite($handle,$json)!==strlen($json)||!fflush($handle)||!fsync($handle)){
                    throw new RuntimeException('Cannot save the private Porta allocation receipt.');
                }
            }finally{fclose($handle);}
            if(!rename($tmp,$file))throw new RuntimeException('Cannot replace the private Porta allocation receipt.');
            $directory=fopen($this->directory,'r');
            if(!$directory)throw new RuntimeException('Cannot sync the Porta allocation directory.');
            try{if(!fsync($directory))throw new RuntimeException('Cannot sync the Porta allocation directory.');}
            finally{fclose($directory);}
        }finally{
            if(is_file($tmp))unlink($tmp);
        }
    }

    private function product(int $product): array {
        $info=$this->porta->rpc('Product/get_product_info',['i_product'=>$product])['product_info']??null;
        if(!is_array($info)||self::id($info['i_product']??null)!==$product){
            throw new RuntimeException('PortaBilling did not confirm the approved product.');
        }
        if(self::optionalId($info['i_subscription']??null)!==null||self::optionalId($info['i_reseller_subscription']??null)!==null
            ||!empty($info['product_subscription'])){
            throw new RuntimeException('This Porta product can activate a subscription. Use approved stock without an automatic product charge.');
        }
        return $info;
    }

    private function productBinding(int $product,int $bundle,?int $addon,bool $direct): array {
        $main=$this->product($product);
        $bundleInfo=$this->porta->rpc('DiscountPlan/get_discount_plan_info',['i_vd_plan'=>$bundle])['discount_plan_info']??null;
        if(!is_array($bundleInfo)||self::id($bundleInfo['i_vd_plan']??null)!==$bundle
            ||($bundleInfo['vd_bundle_type']??null)==='prepaid bundle'||!empty($bundleInfo['activation_fee'])&&(float)$bundleInfo['activation_fee']!==0.0){
            throw new RuntimeException('Use a Porta allowance bundle without paid activation or renewal.');
        }
        $role=self::id($main['i_account_role']??null);
        if(!in_array($role,[1,2],true))throw new RuntimeException('Use a Porta Universal or Phone line product for dedicated SIP stock.');
        if($direct){
            if(!in_array($bundleInfo['vd_bundle_type']??null,['quotas','volume discount'],true)){
                throw new RuntimeException('Use a calendar or one-off Porta bundle for direct account assignment.');
            }
        }elseif($addon===null){
            if(self::optionalId($main['i_vd_plan']??null)!==$bundle)throw new RuntimeException('The main product does not carry the approved Porta bundle.');
        }else{
            $allowed=$this->porta->rpc('Product/get_allowed_addons',['i_product'=>$product,'detailed_info'=>1])['product_list']??null;
            if(!is_array($allowed))throw new RuntimeException('PortaBilling did not confirm product compatibility.');
            $ids=array_map(static fn(array $row): int=>self::id($row['i_product']??null),$allowed);
            if(!in_array($addon,$ids,true)||self::optionalId($this->product($addon)['i_vd_plan']??null)!==$bundle){
                throw new RuntimeException('The approved Porta add-on is not compatible or does not carry the required bundle.');
            }
        }
        $realm=$main['realm']??'';
        if(!is_string($realm)||strlen($realm)>120||preg_match('/[\x00-\x20\x7f]/',$realm))throw new RuntimeException('PortaBilling returned an invalid product realm.');
        return ['realm'=>$realm,'role'=>$role];
    }

    private function did(int $owner,string $number): array {
        $reply=$this->porta->rpc('DID/get_customer_numbers',[
            'i_customer'=>$owner,'number'=>$number,'limit'=>3,'offset'=>0,'get_total'=>1,
        ]);
        $rows=$reply['number_list']??null;
        if(!is_array($rows)||count($rows)!==1||self::id($reply['total']??null)!==1){
            throw new RuntimeException('PortaBilling did not return exactly one DID owned by this customer.');
        }
        $row=reset($rows);
        // The API scopes this list by i_customer. A returned owner field must agree with that scope.
        if(!is_array($row)||(array_key_exists('i_customer',$row)&&self::id($row['i_customer'])!==$owner)||self::number($row['did_number']??null)!==$number
            ||!empty($row['extension_id'])||!empty($row['extension_name'])){
            throw new RuntimeException('The exact DID is unavailable to this Porta owner.');
        }
        $account=self::optionalId($row['i_account']??null);
        $master=self::optionalId($row['i_master_account']??null);
        if($account===null&&$master===null&&!empty($row['master_account_id']))throw new RuntimeException('PortaBilling did not confirm this DID is idle.');
        return ['id'=>self::id($row['i_did_number']??null),'account'=>$account,'master'=>$master];
    }

    private function numberAccount(int $owner,string $number): ?int {
        $reply=$this->porta->rpc('Account/get_account_list',[
            'i_customer'=>$owner,'id'=>$number,'limit'=>3,'offset'=>0,'get_total'=>1,
        ]);
        $rows=$reply['account_list']??null;
        $total=$reply['total']??null;
        if(!is_array($rows))throw new RuntimeException('PortaBilling did not confirm availability of the SIP account identity.');
        if($rows===[]&&in_array($total,[0,'0'],true))return null;
        if(count($rows)!==1||self::id($total)!==1)throw new RuntimeException('PortaBilling returned ambiguous SIP account identities.');
        $row=reset($rows);
        if(!is_array($row)||($row['id']??null)!==$number||self::id($row['i_customer']??null)!==$owner){
            throw new RuntimeException('PortaBilling returned an unrelated SIP account identity.');
        }
        return self::id($row['i_account']??null);
    }

    private function matchingAccount(int $id,array $requested,string $note,string $password): array {
        $account=$this->porta->account($id);
        if(self::id($account['i_account']??null)!==$id||self::id($account['i_customer']??null)!==$requested['owner']
            ||($account['id']??null)!==$requested['dids'][0]||($account['note']??null)!==$note
            ||self::id($account['i_product']??null)!==$requested['product']||self::id($account['i_account_role']??null)!==$requested['role']
            ||($requested['realm']!==''&&($account['realm']??null)!==$requested['realm'])
            ||!is_string($account['h323_password']??null)||!hash_equals($password,$account['h323_password'])
            ||!in_array($account['blocked']??null,['N','Y'],true)){
            throw new RuntimeException('The Porta SIP account does not match this private allocation receipt.');
        }
        if($requested['addon']!==null){
            $addons=$account['assigned_addons']??[];
            if(!is_array($addons)||!in_array($requested['addon'],array_map(self::id(...),array_column($addons,'i_product')),true)){
                throw new RuntimeException('PortaBilling did not confirm the approved add-on on the SIP account.');
            }
        }
        if($requested['direct_bundle']&&self::optionalId($account['i_vd_plan']??null)!==$requested['bundle']){
            throw new RuntimeException('PortaBilling did not confirm the direct bundle on the dedicated SIP account.');
        }
        return $account;
    }

    private function prepare(string $operation,array $dids,int $product,int $bundle,int $minutes,?int $addon,bool $direct): array {
        $owner=$this->porta->owner();
        $ownerId=self::id($owner['i_customer']??null);
        $ownerName=$owner['name']??null;
        if(!is_string($ownerName)||$ownerName==='')throw new RuntimeException('PortaBilling did not verify the inventory owner.');
        ['realm'=>$realm,'role'=>$role]=$this->productBinding($product,$bundle,$addon,$direct);
        $requested=['owner'=>$ownerId,'owner_name'=>$ownerName,'dids'=>$dids,'product'=>$product,'realm'=>$realm,
            'bundle'=>$bundle,'minutes'=>$minutes,'addon'=>$addon,'role'=>$role,'direct_bundle'=>$direct];
        $identity=$dids[0];
        $note='OpenWeb PBX stock '.$operation;
        $file=$this->directory.'/'.$operation.'.json';
        $account=$this->numberAccount($ownerId,$identity);
        if(is_file($file)||is_link($file)){
            $receipt=$this->receipt($file);
            $receipt['requested']+=['role'=>2,'direct_bundle'=>false];
            if($receipt['requested']!==$requested)throw new RuntimeException('This Porta allocation operation already has different parameters.');
        }else{
            if($account!==null)throw new RuntimeException('The requested primary DID already has a SIP account.');
            foreach(glob($this->directory.'/*.json',GLOB_NOSORT)?:[] as $previous){
                $claimed=$this->receipt($previous)['requested'];
                if(array_intersect($dids,$claimed['dids']??[]))throw new RuntimeException('A private Porta allocation already claims one of these numbers.');
            }
            $selected=[];
            foreach($dids as $did){
                $row=$this->did($ownerId,$did);
                if($row['account']!==null||$row['master']!==null)throw new RuntimeException('One of the existing DIDs is already in use.');
                $selected[]=$row['id'];
            }
            $receipt=['schema'=>1,'requested'=>$requested,'selected'=>$selected,'service_password'=>'Pbx7'.bin2hex(random_bytes(14)),
                'create_attempted'=>false,'account'=>null,'alias_attempts'=>[],'enable_attempted'=>false];
            $this->persist($file,$receipt);
        }
        $password=$receipt['service_password'];
        if($account===null){
            if(!empty($receipt['create_attempted']))throw new RuntimeException('A prior Porta account creation has no confirmed result. Verify it with the carrier before a retry.');
            foreach($dids as $index=>$did){
                $row=$this->did($ownerId,$did);
                if($row!==['id'=>$receipt['selected'][$index],'account'=>null,'master'=>null])throw new RuntimeException('Porta DID stock changed before account creation.');
            }
            $accountInfo=['i_customer'=>$ownerId,'id'=>$identity,'i_product'=>$product,'i_account_role'=>$role,
                'billing_model'=>1,'i_account_balance_control_type'=>3,'h323_password'=>$password,'note'=>$note,'blocked'=>'Y'];
            if($realm!=='')$accountInfo['realm']=$realm;
            if($addon!==null)$accountInfo['assigned_addons']=[['i_product'=>$addon]];
            if($direct)$accountInfo['i_vd_plan']=$bundle;
            $params=['account_info'=>$accountInfo];
            $this->porta->rpc('Account/validate_account_info',$params);
            $receipt['create_attempted']=true;
            $this->persist($file,$receipt);
            $account=self::id($this->porta->rpc('Account/add_account',$params)['i_account']??null);
        }elseif(empty($receipt['create_attempted'])){
            throw new RuntimeException('An unrelated account appeared after this Porta allocation was prepared.');
        }
        if(isset($receipt['account'])&&$receipt['account']!==$account)throw new RuntimeException('The Porta SIP account identity changed.');
        $current=$this->matchingAccount($account,$requested,$note,$password);
        if($current['blocked']!=='Y'&&empty($receipt['enable_attempted']))throw new RuntimeException('The new SIP account was enabled before the allocation was verified.');
        $receipt['account']=$account;
        $this->persist($file,$receipt);

        foreach($dids as $index=>$did){
            $row=$this->did($ownerId,$did);
            $didId=$receipt['selected'][$index];
            if($row['id']!==$didId)throw new RuntimeException('A Porta DID inventory record changed.');
            if($index===0){
                if($row['account']!==$account||!in_array($row['master'],[null,$account],true)
                    ||self::optionalId($current['i_did_number']??null)!==$didId){
                    throw new RuntimeException('PortaBilling did not link the existing primary DID to the new phone line.');
                }
                continue;
            }
            if($row['master']!==$account){
                if($row['account']!==null||$row['master']!==null||in_array($didId,$receipt['alias_attempts'],true)){
                    throw new RuntimeException('An additional Porta DID is in use or its previous assignment remains unconfirmed.');
                }
                if($current['blocked']!=='Y')throw new RuntimeException('The Porta DID assignment changed after activation.');
                $receipt['alias_attempts'][]=$didId;
                $this->persist($file,$receipt);
                $this->porta->rpc('DID/assign_did_to_account',['i_did_number'=>$didId,'i_master_account'=>$account]);
                $row=$this->did($ownerId,$did);
            }
            if($row['id']!==$didId||$row['master']!==$account||$row['account']===null||$row['account']===$account){
                throw new RuntimeException('PortaBilling did not confirm the additional DID alias.');
            }
            $this->verifyAlias($account,$did,$didId);
        }
        $quota=$this->porta->quota($account,$bundle,$minutes);
        if($current['blocked']==='Y'){
            if(!empty($receipt['enable_attempted']))throw new RuntimeException('The previous Porta activation remains unconfirmed.');
            $receipt['enable_attempted']=true;
            $this->persist($file,$receipt);
            $reply=$this->porta->rpc('Account/update_account',[
                'account_info'=>['i_account'=>$account,'blocked'=>'N'],'release_assigned_did'=>0,
            ]);
            if(self::id($reply['i_account']??null)!==$account)throw new RuntimeException('PortaBilling did not confirm activation of this account.');
            $current=$this->matchingAccount($account,$requested,$note,$password);
        }
        if($current['blocked']!=='N')throw new RuntimeException('The Porta SIP account remains blocked.');
        return ['verified'=>true,'i_customer'=>$ownerId,'i_account'=>$account,'account_id'=>$identity,'service_password'=>$password,
            'dids'=>$dids,'i_product'=>$product,'i_account_role'=>$role,'i_vd_plan'=>$bundle,'quota'=>$quota];
    }

    private function verifyAlias(int $account,string $number,int $did): void {
        $aliases=$this->porta->rpc('Account/get_alias_list',['i_master_account'=>$account,'id'=>$number,'check_did'=>1,'limit'=>3,'offset'=>0]);
        $rows=$aliases['alias_list']??null;
        if(!is_array($rows)||count($rows)!==1)throw new RuntimeException('PortaBilling did not confirm one exact inbound alias.');
        $alias=reset($rows);
        if(!is_array($alias)||($alias['id']??null)!==$number||self::id($alias['i_did_number']??null)!==$did
            ||self::id($alias['i_master_account']??null)!==$account||($alias['blocked']??null)!=='Y'){
            throw new RuntimeException('The Porta DID alias must deliver through the master account without independent SIP registration.');
        }
    }
}
