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
        // The event collector can run during a rolling schema upgrade.
        $schema=$db->query("select exists(select 1 from pg_attribute where attrelid=t
            and attname='registration_events' and not attisdropped) from
            (select to_regclass('v_pbx_phone_health_provider_failures') t) s where t is not null")->fetchColumn();
        if ($schema===false && !self::available($db)) return false;
        $tail="jsonb_path_query_array(f.registration_events,'$[0 to 28]')";
        $at="floor(extract(epoch from now()))::bigint";
        $owned="select g.gateway_uuid from v_gateways g join v_domains d using(domain_uuid)
            where g.gateway_uuid=? and g.enabled='true' and d.domain_enabled='true'
            and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
                where s.domain_uuid=g.domain_uuid and not t.enabled)";
        if ($healthy) {
            $history=$schema?",registration_events=jsonb_build_array(jsonb_build_object('at',$at,'state','REGED')) || $tail":'';
            $statement=$db->prepare("update v_pbx_phone_health_provider_failures f set resolved_at=now() $history
                where gateway_uuid=($owned) and resolved_at is null");
            $statement->execute([$gateway]);
        } else {
            $code=$code!==null&&(($code>=300 && $code<=699) || in_array($code,[904,908],true))?$code:null;
            // Local Sofia 904 is meaningful for a retry but is outside the original
            // System Health response_code contract. Keep it in the structured log only.
            $column=$schema?',registration_events':'';
            $initial=$schema?",jsonb_build_array(jsonb_build_object('at',$at,'state',e.state,'code',e.code))":'';
            $history=$schema?",registration_events=excluded.registration_events || $tail":'';
            $statement=$db->prepare("insert into v_pbx_phone_health_provider_failures as f
                (gateway_uuid,failure_state,response_code $column)
                select candidate.gateway_uuid,e.state,nullif(e.code,904) $initial from ($owned) candidate
                cross join (values (?::text,?::smallint)) e(state,code)
                on conflict (gateway_uuid) do update set
                    failure_state=case when f.resolved_at is null then f.failure_state else excluded.failure_state end,
                    response_code=case when f.resolved_at is null then coalesce(f.response_code,excluded.response_code) else excluded.response_code end,
                    first_seen=case when f.resolved_at is null then f.first_seen else excluded.first_seen end,
                    last_seen=now(),resolved_at=null $history");
            $statement->execute([$gateway,$state,$code]);
        }
        return $statement->rowCount()>0;
    }

    /** Retrieve only this PBX's gateway, including the original incident on older installations. */
    public static function forGateway(PDO $db,string $domain,string $gateway): ?array {
        if(!self::available($db))return null;
        $query=$db->prepare("select f.gateway_uuid,f.failure_state,f.response_code,f.first_seen,f.last_seen,f.resolved_at,
            to_jsonb(f)->'registration_events' as events
            from v_pbx_phone_health_provider_failures f join v_gateways g using(gateway_uuid)
            where g.domain_uuid=? and g.gateway_uuid=?");
        $query->execute([$domain,$gateway]);
        $row=$query->fetch(PDO::FETCH_ASSOC);
        if(!$row)return null;
        $events=json_decode($row['events']??'[]',true);
        $row['events']=is_array($events)?array_slice($events,0,30):[];
        return $row;
    }

    public static function forDomain(PDO $db,string $domain): array {
        if (!self::available($db)) return [];
        $statement=$db->prepare("select f.gateway_uuid,f.failure_state,f.response_code,f.first_seen,f.resolved_at
            from v_pbx_phone_health_provider_failures f join v_gateways g using(gateway_uuid) where g.domain_uuid=?");
        $statement->execute([$domain]);
        return $statement->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    }
}
