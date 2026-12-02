<?php
/** Store structured local registration evidence without SIP text, headers or credentials. */
final class pbx_provider_health_evidence {
    public static function available(PDO $db): bool {
        return (bool)$db->query("select to_regclass('v_pbx_phone_health_provider_failures') is not null")->fetchColumn();
    }

    public static function accept(PDO $db,array $event): bool {
        if (PHP_SAPI!=='cli' || ($event['Event-Subclass']??null)!=='sofia::gateway_state') return false;
        $raw=$event['Gateway']??null;
        $reported=$event['State']??null;
        if (!is_string($raw) || !is_string($reported) || !is_uuid($raw) || strlen($reported)>16) return false;
        $gateway=strtolower($raw);
        $state=strtoupper($reported);
        $status=$event['Status']??null;
        $code=(is_string($status)||is_int($status)) && preg_match('/^[1-9][0-9]{2}$/D',(string)$status) ? (int)$status : null;
        $healthy=$state==='REGED';
        if (!$healthy && !in_array($state,['FAILED','FAIL_WAIT','EXPIRED','REJECTED','TIMEOUT'],true)) return false;
        if (!self::available($db)) return false;
        $owned="select g.gateway_uuid from v_gateways g join v_domains d using(domain_uuid)
            where g.gateway_uuid=? and g.enabled='true' and d.domain_enabled='true'
            and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
                where s.domain_uuid=g.domain_uuid and not t.enabled)";
        if ($healthy) {
            $statement=$db->prepare("update v_pbx_phone_health_provider_failures set resolved_at=now()
                where gateway_uuid=($owned) and resolved_at is null");
            $statement->execute([$gateway]);
        } else {
            $code=$code!==null&&(($code>=300 && $code<=699) || $code===908)?$code:null;
            $statement=$db->prepare("insert into v_pbx_phone_health_provider_failures
                (gateway_uuid,failure_state,response_code) select candidate.gateway_uuid,?,?::smallint from ($owned) candidate
                on conflict (gateway_uuid) do update set
                    failure_state=case when v_pbx_phone_health_provider_failures.resolved_at is null
                        then v_pbx_phone_health_provider_failures.failure_state else excluded.failure_state end,
                    response_code=case when v_pbx_phone_health_provider_failures.resolved_at is null
                        then coalesce(v_pbx_phone_health_provider_failures.response_code,excluded.response_code) else excluded.response_code end,
                    first_seen=case when v_pbx_phone_health_provider_failures.resolved_at is null
                        then v_pbx_phone_health_provider_failures.first_seen else excluded.first_seen end,
                    last_seen=now(),resolved_at=null");
            $statement->execute([$state,$code,$gateway]);
        }
        return $statement->rowCount()>0;
    }

    public static function forDomain(PDO $db,string $domain): array {
        if (!self::available($db)) return [];
        $statement=$db->prepare("select f.gateway_uuid,f.failure_state,f.response_code,f.first_seen,f.resolved_at
            from v_pbx_phone_health_provider_failures f join v_gateways g using(gateway_uuid) where g.domain_uuid=?");
        $statement->execute([$domain]);
        return $statement->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    }
}
