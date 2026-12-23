<?php
if (PHP_SAPI!=='cli') exit(2);
require dirname(__DIR__).'/resources/classes/pbx_porta.php';

final class offline_porta extends pbx_porta {
    public int $international=1380000;
    public bool $otherOwner=false;
    public bool $extraTariff=false;
    public bool $unknownCurrency=false;
    public int $assignments=0;
    public int $didOwner=0;

    protected function exchange(string $method,array $request): array {
        $p=(array)$request['params'];
        switch ($method) {
            case 'Session/login':
                if (($p['login']??null)!=='test@example.invalid'||empty($p['token'])) throw new RuntimeException('Missing authorization.');
                return ['session_id'=>'synthetic_session_one'];
            case 'Customer/get_customer_info':
                return ['customer_info'=>['i_customer'=>15,'name'=>'OpenWeb Reseller','i_customer_type'=>1,'iso_4217'=>'ZAR']];
            case 'Account/get_account_info':
                return ['account_info'=>['i_account'=>$p['i_account'],'i_customer'=>$this->otherOwner?19:15,'id'=>'27210000001','i_product'=>2992]];
            case 'Product/get_service_and_rating_list':
                $rows=[['i_tariff'=>4394,'i_service'=>3]];
                if ($this->extraTariff) $rows[]=['i_tariff'=>4396,'i_service'=>3];
                return ['service_and_rating_list'=>$rows];
            case 'Tariff/get_tariff_info':
                return ['tariff_info'=>['i_tariff'=>$p['i_tariff'],'i_service'=>3,
                    'currency'=>$this->unknownCurrency?'':'ZAR']];
            case 'Tariff/test_tariff_rating':
                $price=str_starts_with($p['destination'],'27')?1150000:$this->international;
                return ['charged_amount'=>$price*max(1,$p['unit_quantity']/60)/1000000,'unit_amount'=>$p['unit_quantity']];
            case 'Account/get_full_vd_counter_info':
                return ['counter_list'=>[['i_vd_plan'=>12,'unit'=>'minute','allocated_amount'=>15,'remaining'=>'14.5']]];
            case 'DID/get_number_info':
                return ['number_info'=>['number'=>$p['number'],'i_customer'=>$this->didOwner,'i_did_number'=>8]];
            case 'DID/assign_did_to_customer':
                $this->assignments++;
                $this->didOwner=$p['i_customer'];
                return ['success'=>1];
            case 'DID/get_number_list':
                if (isset($p['available_to_customer'])) return ['number_list'=>[
                    ['number'=>'27210000008','i_did_number'=>8,'activation_fee'=>0,'periodic_fee'=>0,'estimated_cost_list'=>[
                        ['i_customer'=>15,'cost'=>['activation_fee'=>0,'periodic_fee'=>0]],
                    ]],
                    ['number'=>'27210000009','i_did_number'=>9,'activation_fee'=>0,'periodic_fee'=>1,'estimated_cost_list'=>[
                        ['i_customer'=>15,'cost'=>['activation_fee'=>0,'periodic_fee'=>0]],
                    ]],
                ],'total'=>2];
                return ['number_list'=>[
                    ['i_customer'=>15,'number'=>'27210000002','i_did_number'=>2],
                    ['i_customer'=>15,'number'=>'27210000003','i_did_number'=>3,'i_account'=>9],
                    ['i_customer'=>19,'number'=>'27210000004','i_did_number'=>4],
                ],'total'=>3];
            case 'Session/logout':
                return ['success'=>1];
        }
        throw new RuntimeException('Unexpected method.');
    }
}

$fixture=new offline_porta(['login'=>'test@example.invalid','token'=>'synthetic-credential-1234',
    'customer_name'=>'OpenWeb Reseller','customer_id'=>15,'provisioning_enabled'=>true]);
$check=0;
function expect(bool $value,string $name): void {
    global $check;
    if (!$value) throw new RuntimeException('Check failed: '.$name);
    $check++;
}
function denies(callable $action,string $name): void {
    try { $action(); }
    catch (DomainException|InvalidArgumentException) { expect(true,$name); return; }
    throw new RuntimeException('Expected refusal: '.$name);
}

$paused=new offline_porta(['login'=>'test@example.invalid','token'=>'synthetic-credential-1234',
    'customer_name'=>'OpenWeb Reseller','customer_id'=>15,'provisioning_enabled'=>false]);
denies(fn()=>$paused->rpc('Account/update_alias',['alias_info'=>['blocked'=>'Y']]),'alias changes require a provisioning connector');
expect($fixture->owner()['i_customer']===15,'exact OpenWeb customer');
expect(count($fixture->inventory()['unassigned'])===1,'assigned and foreign DID records excluded');
expect(count($fixture->availableNumbers()['zero_fee_offers'])===1,'verified owner and provider charges are both zero');
denies(fn()=>$fixture->assignNumber('+27210000009'),'DID with a fee cannot be assigned');
$fixture->didOwner=19;
denies(fn()=>$fixture->assignNumber('+27210000008'),'another customer’s DID cannot be transferred');
$fixture->didOwner=0;
expect($fixture->assignNumber('+27210000008')['i_customer']===15,'only the authenticated existing OpenWeb customer receives the DID');
expect($fixture->assignNumber('+27210000008')['i_customer']===15&&$fixture->assignments===1,'retry preserves existing customer assignment');
expect($fixture->quota(42,12,15)['remaining_seconds']===870,'Porta 15-minute quota verified');
denies(fn()=>$fixture->quota(42,12,10),'reject quota for a different bundle amount');
$quote=fn()=>$fixture->compare(42,'+27821234567','+442079460001');
expect($quote()['eligible']===true,'20 percent boundary is accepted');
expect($quote()['local']['price_micros']===1150000,'one-minute baseline');
$fixture->international=1380001;
expect($quote()['eligible']===false,'above 20 percent rejected');
$fixture->international=1200000;
$fixture->unknownCurrency=true;
denies($quote,'an unverified tariff currency is refused');
$fixture->unknownCurrency=false;
$fixture->extraTariff=true;
denies($quote,'ambiguous tariff denied');
$fixture->otherOwner=true;
denies($quote,'another customer’s account denied');
denies(fn()=>$fixture->compare(42,'+27821234567','+27860000000'),'South African service ranges do not fall back to international');
$fixture->close();
echo "$check Porta owner, quota and tariff checks passed.\n";
