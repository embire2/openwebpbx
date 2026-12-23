<?php

/** Hosted account signup deliberately uses a separate authentication contract. */
final class pbx_commerce_api {
    public static function matches(string $route): bool {
        return in_array($route,['/commerce/plans','/commerce/paypal/webhook','/commerce/paymento/webhook','/registrations','/registrations/confirm','/registrations/session'],true)
            || preg_match('~^/registrations/[a-f0-9-]{36}(?:/checkout(?:/complete)?|/number|/payment-method/remove)?$~D',$route);
    }

    public static function dispatch(PDO $db,string $route,string $method,array $server,string $canonical): array {
        $webhook=in_array($route,['/commerce/paypal/webhook','/commerce/paymento/webhook'],true);
        $origin=$server['HTTP_ORIGIN']??null;
        if ($origin!==null&&($webhook||!in_array($origin,['https://openwebpbx.com','https://'.$canonical],true)))
            throw new pbx_tenant_api_error(403,'origin_not_allowed','Use the OpenWeb PBX website or your server.');
        $expected=$route==='/commerce/plans'||preg_match('~^/registrations/[a-f0-9-]{36}$~D',$route)?'GET':'POST';
        if ($method!==$expected&& !($route==='/commerce/paymento/webhook'&&$method==='PUT'))
            throw new pbx_tenant_api_error(405,'method_not_allowed','Use '.$expected.' for this endpoint.',['Allow'=>$expected]);
        if (array_diff(array_keys($_GET),['route'])) throw new InvalidArgumentException('Supply request fields in the JSON body.');
        $body='';
        if ($method!=='GET') {
            if (!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD',$server['CONTENT_TYPE']??''))
                throw new pbx_tenant_api_error(415,'json_required','Send application/json.');
            $max=$webhook?131072:16384;
            if ((int)($server['CONTENT_LENGTH']??0)>$max) throw new pbx_tenant_api_error(413,'body_too_large','The request exceeds this endpoint’s size limit.');
            $body=file_get_contents('php://input',false,null,0,$max+1);
            if ($body===false||strlen($body)>$max) throw new pbx_tenant_api_error(413,'body_too_large','The request exceeds this endpoint’s size limit.');
        }
        $commerce=new pbx_commerce($db);
        $billing=pbx_commerce_payments::configured($db);
        if ($route==='/commerce/plans') {
            $plans=$commerce->plans($billing);
            return ['plans'=>$plans,'available_087'=>in_array(true,array_column($plans,'available'),true)
                ?(new pbx_porta_primary($db))->choices():[]];
        }
        if (!$commerce->installed()||!$billing->installed())
            throw new pbx_tenant_api_error(503,'signup_unavailable','Hosted PBX registration is unavailable on this instance.');
        if ($webhook) {
            $headers=[];
            foreach (['paypal-auth-algo','paypal-cert-url','paypal-transmission-id','paypal-transmission-sig',
                'paypal-transmission-time','x-hmac-sha256-signature'] as $name)
                $headers[$name]=$server['HTTP_'.strtoupper(str_replace('-','_',$name))]??'';
            return $billing->receive(explode('/',$route)[2],$body,$headers);
        }

        $input=[];
        if ($method!=='GET') {
            if (!is_object(json_decode($body,false,16,JSON_THROW_ON_ERROR))) throw new InvalidArgumentException('Send a JSON object.');
            $input=json_decode($body,true,16,JSON_THROW_ON_ERROR);
        }
        $signup=new pbx_commerce_signup($db,$commerce->accepting());
        $ip=(string)($server['REMOTE_ADDR']??'');
        if ($route==='/registrations') {
            $plan=$input['plan']??null;
            if (!is_string($plan)) throw new InvalidArgumentException('Choose a hosted plan.');
            pbx_commerce_catalog::plan($plan);
            foreach ($commerce->plans($billing) as $offer)
                if ($offer['code']===$plan&&!$offer['available'])
                    throw new pbx_tenant_api_error(503,'plan_unavailable','This plan is temporarily unavailable.');
            return $signup->start($input,$ip);
        }
        $authorization=(string)($server['HTTP_AUTHORIZATION']??'');
        if ($route==='/registrations/confirm'||$route==='/registrations/session') {
            $session=$route==='/registrations/confirm'?$signup->verify($input,$ip):$signup->login($input,$ip);
            $account=$signup->authenticate('Bearer '.$session['access_token']);
            $commerce->free($account['tenant_uuid']);
            $session['registration']=$commerce->status($account)+['billing'=>$billing->status($account['tenant_uuid'],$commerce)];
            return $session;
        }
        $account=$signup->authenticate($authorization);
        if (!preg_match('~^/registrations/([a-f0-9-]{36})(/checkout(?:/complete)?|/number|/payment-method/remove)?$~D',$route,$parts)
            ||!hash_equals($account['tenant_uuid'],$parts[1]))
            throw new OutOfBoundsException('This hosted registration is unavailable.');
        $tenant=$account['tenant_uuid'];
        if (empty($parts[2])) return $commerce->status($account)+['billing'=>$billing->status($tenant,$commerce)];
        if($parts[2]==='/number'){
            if(array_keys($input)!==['preferred_did']||($input['preferred_did']!==null&&!is_string($input['preferred_did'])))
                throw new InvalidArgumentException('Choose one available number or send null for the next available number.');
            $commerce->chooseNumber($tenant,$input['preferred_did']);
            return ['saved'=>true];
        }
        if ($parts[2]==='/checkout') return $billing->create($tenant,$commerce,$input);
        if ($parts[2]==='/checkout/complete') {
            if (array_keys($input)!==['checkout_uuid']||!is_string($input['checkout_uuid']))
                throw new InvalidArgumentException('Choose your current checkout.');
            return $billing->complete($tenant,$input['checkout_uuid']);
        }
        if ($input) throw new InvalidArgumentException('Send an empty object to remove your saved payment method.');
        return $billing->remove($tenant);
    }
}
