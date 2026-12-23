<?php

/** Root-operated BizVoIP PortaBilling connector, scoped to the existing customer. */
class pbx_porta {
    public const BASE = 'https://porta.bizvoip.co.za:8442';
    private ?string $session=null;
    private ?array $verifiedOwner=null;

    public function __construct(private array $config) {
        if (($config['base']??self::BASE)!==self::BASE||
            !is_string($config['login']??null)||!preg_match('/^[A-Za-z0-9_.@+-]{1,128}$/D',$config['login'])||
            !is_string($config['token']??null)||!preg_match('/^[A-Za-z0-9_.-]{16,512}$/D',$config['token'])||
            !is_string($config['customer_name']??null)||!preg_match('/^OpenWeb(?:[ A-Za-z0-9._-]{0,80})$/Di',$config['customer_name'])||
            !is_int($config['customer_id']??null)||$config['customer_id']<1)
            throw new InvalidArgumentException('Set the authorized Porta reseller login and the verified OpenWeb customer ID.');
    }

    public static function configured(): self {
        $file=dirname(config::find()).'/openweb-porta.json';
        if (is_link($file)||!is_file($file)||fileowner($file)!==0||(fileperms($file)&0077)!==0||filesize($file)>16384)
            throw new RuntimeException('Set up the root-only Porta configuration before using carrier automation.');
        $json=json_decode(file_get_contents($file),true,12,JSON_THROW_ON_ERROR);
        return new self($json);
    }

    protected function exchange(string $method,array $request): array {
        if (!preg_match('~^[A-Za-z][A-Za-z0-9]+/[A-Za-z][A-Za-z0-9_]+$~D',$method))
            throw new InvalidArgumentException('Invalid Porta API operation.');
        $curl=curl_init(self::BASE.'/rest/'.$method);
        if (!$curl) throw new RuntimeException('The Porta connection is unavailable.');
        $reply='';
        curl_setopt_array($curl,[
            CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($request,JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>20,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $part)use(&$reply):int {
                if (strlen($reply)+strlen($part)>2097152) return 0;
                $reply.=$part;
                return strlen($part);
            },
        ]);
        $ok=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if (!$ok) throw new RuntimeException('The Porta API request did not return a complete response.');
        $data=json_decode($reply,true,28,JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Porta returned an invalid response.');
        if (isset($data['faultcode'])) {
            $fault=is_string($data['faultcode'])&&preg_match('/^[a-zA-Z0-9_.-]{1,160}$/D',$data['faultcode'])
                ?$data['faultcode']:'unrecognized_fault';
            throw new RuntimeException('Porta rejected '.$method.' ('.$fault.').');
        }
        if ($status<200||$status>=300) throw new RuntimeException('Porta returned HTTP '.$status.' for '.$method.'.');
        return $data;
    }

    public function rpc(string $method,array $params): array {
        if (in_array($method,['Account/add_account','Account/update_account','Account/update_alias','DID/assign_did_to_customer',
            'DID/assign_did_to_account'],true)&&($this->config['provisioning_enabled']??false)!==true)
            throw new DomainException('Porta stock changes are paused while the operator confirms the customer.');
        if (!$this->session) {
            $result=$this->exchange('Session/login',['params'=>['login'=>$this->config['login'],'token'=>$this->config['token']]]);
            $id=$result['session_id']??null;
            if (!is_string($id)||!preg_match('/^[A-Za-z0-9_-]{16,256}$/D',$id))
                throw new RuntimeException('Porta did not provide a valid reseller session.');
            $this->session=$id;
        }
        return $this->exchange($method,['auth_info'=>['session_id'=>$this->session],'params'=>(object)$params]);
    }

    public function close(): void {
        if (!$this->session) return;
        try { $this->rpc('Session/logout',[]); }
        catch(Throwable) { /* The remote session also has a server-side expiry. */ }
        finally { $this->session=null;$this->verifiedOwner=null; }
    }

    public function owner(): array {
        if ($this->verifiedOwner!==null) return $this->verifiedOwner;
        $data=$this->rpc('Customer/get_customer_info',['i_customer'=>$this->config['customer_id']])['customer_info']??[];
        if ((int)($data['i_customer']??0)!==$this->config['customer_id']||
            ($data['name']??null)!==$this->config['customer_name']||
            in_array($data['bill_status']??null,['C','E','D','S'],true))
            throw new DomainException('Porta did not confirm the configured OpenWeb customer.');
        return $this->verifiedOwner=['i_customer'=>$this->config['customer_id'],'name'=>$this->config['customer_name'],
            'currency'=>$data['iso_4217']??null,'customer_type'=>(int)($data['i_customer_type']??0),
            'provisioning_enabled'=>($this->config['provisioning_enabled']??false)===true];
    }

    public function account(int $id): array {
        $owner=$this->owner();
        if ($id<1) throw new InvalidArgumentException('Choose a Porta account.');
        $account=$this->rpc('Account/get_account_info',['i_account'=>$id,'detailed_info'=>1,'get_auth_info'=>1])['account_info']??[];
        if ((int)($account['i_account']??0)!==$id||(int)($account['i_customer']??0)!==$owner['i_customer'])
            throw new DomainException('The Porta account does not belong to the verified OpenWeb customer.');
        return $account;
    }

    public function inventory(int $limit=100,int $offset=0): array {
        $owner=$this->owner();
        $list=$this->rpc('DID/get_number_list',[
            'i_customer'=>$owner['i_customer'],'country'=>'ZA','use_did_location'=>1,'check_usage'=>1,
            'limit'=>$limit,'offset'=>$offset,'get_total'=>1,
        ]);
        $items=[];
        foreach ($list['number_list']??[] as $row) {
            if ((int)($row['i_customer']??0)!==$owner['i_customer']||!empty($row['i_account'])||
                !preg_match('/^27[1-8][0-9]{8}$/D',(string)($row['number']??''))||empty($row['i_did_number'])) continue;
            $items[]=['i_did_number'=>(int)$row['i_did_number'],'number'=>'+'.$row['number']];
        }
        return ['unassigned'=>$items,'total_owned_numbers'=>(int)($list['total']??0),'offset'=>$offset];
    }

    /** Inspect zero-fee offers for the verified owner without reserving numbers. */
    public function availableNumbers(int $limit=30,int $offset=0,?string $number=null): array {
        $owner=$this->owner();
        if ($owner['currency']!=='ZAR') throw new DomainException('The verified OpenWeb customer is not billed in ZAR.');
        if ($number!==null&&!preg_match('/^\+27[1-8][0-9]{8}$/D',$number))
            throw new InvalidArgumentException('Use the assigned South African number in +27 format.');
        $filters=$number===null?[]:['number'=>substr($number,1)];
        $reply=$this->rpc('DID/get_number_list',$filters+[
            'available_to_customer'=>$owner['i_customer'],'country'=>'ZA','use_did_location'=>1,
            'usage'=>'I','check_usage'=>1,'max_activation_fee'=>0,'max_periodic_fee'=>0,
            'estimate_cost'=>['i_customer'=>$owner['i_customer'],'iso_4217'=>'ZAR'],
            'limit'=>$limit,'offset'=>$offset,'get_total'=>1,
        ]);
        $offers=[];
        foreach ($reply['number_list']??[] as $row) {
            if (!empty($row['i_customer'])||!empty($row['i_account'])||!empty($row['i_master_account'])||
                ($row['external']??0)==1||!is_numeric($row['activation_fee']??null)||!is_numeric($row['periodic_fee']??null)||
                (float)$row['activation_fee']!==0.0||(float)$row['periodic_fee']!==0.0||!preg_match('/^27[1-8][0-9]{8}$/D',(string)($row['number']??''))) continue;
            $matched=array_values(array_filter($row['estimated_cost_list']??[],static fn(array $quote):bool=>
                (int)($quote['i_customer']??0)===$owner['i_customer']));
            if (count($matched)!==1) continue;
            $cost=$matched[0]['cost']??[];
            if (!is_numeric($cost['activation_fee']??null)||!is_numeric($cost['periodic_fee']??null)||
                (float)$cost['activation_fee']!==0.0||(float)$cost['periodic_fee']!==0.0) continue;
            $offers[]=['number'=>'+'.$row['number'],'i_did_number'=>(int)$row['i_did_number'],
                'activation_fee_cents'=>0,'periodic_fee_cents'=>0];
        }
        return ['zero_fee_offers'=>$offers,'provider_total'=>(int)($reply['total']??0),'offset'=>$offset];
    }

    public function assignNumber(string $number): array {
        if (!preg_match('/^\+27[1-8][0-9]{8}$/D',$number))
            throw new InvalidArgumentException('Use a South African number in +27 format.');
        $owner=$this->owner()['i_customer'];
        $digits=substr($number,1);
        $read=function() use($digits):array {
            $row=$this->rpc('DID/get_number_info',['number'=>$digits,'check_usage'=>1])['number_info']??[];
            if ((string)($row['number']??'')!==$digits||!is_numeric($row['i_did_number']??null)||
                (int)$row['i_did_number']<1||!empty($row['i_account'])||!empty($row['i_master_account']))
                throw new DomainException('The exact number is unavailable for customer inventory.');
            return $row;
        };
        $before=$read();
        $id=(int)$before['i_did_number'];
        if ((int)($before['i_customer']??0)!==$owner) {
            if (!empty($before['i_customer'])) throw new DomainException('The number belongs to another carrier customer.');
            $offers=$this->availableNumbers(3,0,$number)['zero_fee_offers'];
            if (count($offers)!==1||$offers[0]['number']!==$number||$offers[0]['i_did_number']!==$id)
                throw new DomainException('Porta did not verify a zero-fee offer for this exact number and customer.');
            $this->rpc('DID/assign_did_to_customer',['i_customer'=>$owner,'i_did_number'=>$id]);
            $after=$read();
            if ((int)($after['i_customer']??0)!==$owner||(int)$after['i_did_number']!==$id)
                throw new RuntimeException('Porta did not confirm assignment. Inspect the same number before retrying.');
        }
        return ['number'=>$number,'i_did_number'=>$id,'i_customer'=>$owner];
    }

    public function quota(int $account,int $bundle,int $minutes): array {
        if ($bundle<1||$minutes<1||$minutes>500) throw new InvalidArgumentException('Choose an approved minute bundle.');
        $this->account($account);
        $data=$this->rpc('Account/get_full_vd_counter_info',['i_account'=>$account,'with_discount_info'=>1,'separate_units'=>0]);
        $matches=[];
        foreach ($data['counter_list']??[] as $counter) {
            if ((int)($counter['i_vd_plan']??0)!==$bundle) continue;
            $unit=strtolower((string)($counter['unit']??''));
            $factor=in_array($unit,['minute','minutes'],true)?60:(in_array($unit,['second','seconds'],true)?1:0);
            $allocated=$counter['allocated_amount']??null;
            if (!$factor||!is_numeric($allocated)||((float)$allocated)*$factor!==((float)$minutes)*60) continue;
            $matches[]=['i_vd_plan'=>$bundle,'allocated_minutes'=>$minutes,'period_from'=>$counter['period_from']??null,
                'period_to'=>$counter['period_to']??null,'remaining_seconds'=>is_numeric($counter['remaining']??null)?(int)floor((float)$counter['remaining']*$factor):null];
        }
        if (count($matches)!==1) throw new DomainException('Porta did not report the exact minute allowance for this account.');
        return $matches[0];
    }

    private function tariff(int $product): array {
        $rating=$this->rpc('Product/get_service_and_rating_list',[
            'i_product'=>$product,'show_routing_list'=>1,
        ])['service_and_rating_list']??[];
        $ids=[];
        foreach ($rating as $route) if ((int)($route['i_service']??0)===3&&(int)($route['i_tariff']??0)>0)
            $ids[(int)$route['i_tariff']]=true;
        if (count($ids)!==1) throw new DomainException('The product does not resolve to one confirmed voice tariff.');
        $id=key($ids);
        $tariff=$this->rpc('Tariff/get_tariff_info',['i_tariff'=>$id])['tariff_info']??[];
        $currency=strtoupper((string)($tariff['currency']??''));
        if ((int)($tariff['i_tariff']??0)!==$id||(int)($tariff['i_service']??0)!==3||
            !preg_match('/^[A-Z]{3}$/D',$currency)) throw new DomainException('Porta did not confirm the tariff and currency.');
        return ['id'=>$id,'currency'=>$currency];
    }

    private function simulatedPrice(array $tariff,string $number,string $origination,int $seconds): int {
        $quote=$this->rpc('Tariff/test_tariff_rating',['i_tariff'=>$tariff['id'],'destination'=>substr($number,1),
            'origination'=>$origination,'mode'=>1,'unit_quantity'=>$seconds]);
        $charge=$quote['charged_amount']??null;
        if ((int)($quote['unit_amount']??0)!==$seconds||!is_numeric($charge)||(float)$charge<0||(float)$charge>10000)
            throw new DomainException('Porta did not rate the simulated call.');
        return (int)round((float)$charge*1000000);
    }

    public function compare(int $account,string $local,string $international): array {
        if (!preg_match('/^\+27([1-7][0-9]|8[1-47])[0-9]{7}$/D',$local)||
            !preg_match('/^\+(?!27)[1-9][0-9]{6,14}$/D',$international))
            throw new InvalidArgumentException('Use a standard +27 local number and one international destination in + format.');
        $record=$this->account($account);
        $product=(int)($record['i_product']??0);
        $origination=(string)($record['id']??'');
        if (!$product||!preg_match('/^[1-9][0-9]{6,14}$/D',$origination))
            throw new DomainException('The Porta account does not have a confirmed phone product and caller identity.');
        $localTariff=$this->tariff($product);
        $internationalTariff=$localTariff;
        $testDurations=[1,60,600];
        $localCosts=[];
        $internationalCosts=[];
        $allowed=$localTariff['currency']===$internationalTariff['currency'];
        foreach ($testDurations as $seconds) {
            $localCosts[$seconds]=$this->simulatedPrice($localTariff,$local,$origination,$seconds);
            $internationalCosts[$seconds]=$this->simulatedPrice($internationalTariff,$international,$origination,$seconds);
            $allowed=$allowed&&$internationalCosts[$seconds]*5<=$localCosts[$seconds]*6;
        }
        return ['local'=>['number'=>$local,'currency'=>$localTariff['currency'],'price_micros'=>$localCosts[60]],
            'international'=>['number'=>$international,'currency'=>$internationalTariff['currency'],'price_micros'=>$internationalCosts[60]],
            'simulated_charge_micros'=>['local'=>$localCosts,'international'=>$internationalCosts],
            'eligible'=>$allowed,'max_percent_of_local'=>120];
    }
}
