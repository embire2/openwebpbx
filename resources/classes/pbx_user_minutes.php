<?php
/** Per-extension outbound allowances. Call timing and debit live on the carrier leg. */
final class pbx_user_minutes {
    public const LABELS = [
        'national'=>'National All Network Calling Minutes',
        'international'=>'International Calling Minutes',
        'combined'=>'Combined National and International Calling Minutes',
    ];
    public const MAX = 999999;

    private static function installed(PDO $db): bool {
        return (bool)$db->query("select to_regclass('v_pbx_user_minute_balance') is not null")->fetchColumn();
    }

    /** A finite allowance selects its mode. Null only removes the named limit. */
    public static function configure(PDO $db, array &$user, array $in, bool $administrator): void {
        $changes=[];
        foreach (self::LABELS as $pool=>$label) {
            $field=$pool.'_minutes';
            $mode=$field.'_mode';
            if (!array_key_exists($field,$in) && !array_key_exists($mode,$in)) continue;
            if (!$administrator) throw new pbx_staff_denied('Only a PBX administrator can change calling minutes.');
            $value=$in[$field]??null;
            if (array_key_exists($mode,$in)) {
                if ($in[$mode]==='unlimited') $value=null;
                elseif ($in[$mode]!=='limited' || $value===null)
                    throw new InvalidArgumentException('Choose Default - Unlimited or enter a value for '.$label.'.');
            }
            if ($value===null) {
                $changes[$field]=null;
                continue;
            }
            if (!(is_int($value) || is_string($value)) || !preg_match('/^[0-9]{1,6}$/D',(string)$value)) {
                throw new InvalidArgumentException('Enter a whole number of minutes from 0 to '.self::MAX.' for '.$label.'.');
            }
            $changes[$field]=(int)$value;
        }
        $separate=isset($changes['national_minutes']) || isset($changes['international_minutes']);
        if (isset($changes['combined_minutes'])) {
            if ($separate) throw new InvalidArgumentException('Choose one combined allowance or separate national and international limits.');
            $changes['national_minutes']=$changes['international_minutes']=null;
        } elseif ($separate) {
            $changes['combined_minutes']=null;
        }

        // Validate the final policy before altering the user, including partial edits to email.
        $updated=$user;
        foreach ($changes as $field=>$value) {
            if ($value===null) unset($updated[$field]);
            else $updated[$field]=$value;
        }
        if ((!empty($updated['combined_minutes']) || !empty($updated['national_minutes']) || !empty($updated['international_minutes']))
            && !filter_var($updated['email']??'',FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter the user’s email on General so they can receive calling minute alerts.');
        }
        if (isset($updated['combined_minutes']) || isset($updated['national_minutes']) || isset($updated['international_minutes'])) {
            if (!self::installed($db)) throw new RuntimeException('The server needs the calling minutes database update.');
            // Older schemas can read separate balances but cannot enforce a combined cap.
            if (isset($updated['combined_minutes']) && !$db->query("select exists(select 1 from pg_constraint
                where conrelid=to_regclass('v_pbx_user_minutes') and conname='openweb_user_minutes_pool_v2'
                and contype='c' and convalidated)")->fetchColumn()) {
                throw new RuntimeException('The server needs the combined calling minutes database update.');
            }
        }
        $user=$updated;
    }

    /** Totals include connected time on the current provider leg, excluding ringing. */
    public static function status(PDO $db,string $domain,array $user,string $zone): array {
        $start=(new DateTimeImmutable('now',new DateTimeZone($zone)))->modify('first day of this month');
        $month=$start->format('Y-m-d');
        $status=['timezone'=>$zone,'period_start'=>$month,'resets_on'=>$start->modify('+1 month')->format('Y-m-d')];
        $balances=[];
        if (isset($user['extension_uuid']) && self::installed($db)) {
            $s=$db->prepare("select pool,live_seconds,lease_uuid is not null as in_use
                from v_pbx_user_minute_balance where domain_uuid=? and extension_uuid=? and period_start=?");
            $s->execute([$domain,$user['extension_uuid'],$month]);
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $balances[$row['pool']]=$row;
        }
        foreach (self::LABELS as $pool=>$label) {
            $limit=$status[$pool.'_minutes']=$user[$pool.'_minutes']??null;
            $used=(int)($balances[$pool]['live_seconds']??0);
            $status['usage'][$pool]=[
                'used_seconds'=>$used,
                'remaining_seconds'=>$limit===null?null:max(0,$limit*60-$used),
                'in_use'=>(bool)($balances[$pool]['in_use']??false),
            ];
        }
        return $status;
    }

    /** Called by the existing global mail dispatcher on both platforms.
     * Commit each batch with its queue IDs. Failed inserts can be retried
     * without losing a threshold or duplicating an earlier queue entry.
     */
    public static function queueAlerts(PDO $db): int {
        if (PHP_SAPI!=='cli' || $db->inTransaction()) throw new RuntimeException('Run from the mail dispatcher.');
        if (!self::installed($db)) return 0;
        $db->beginTransaction();
        try {
            $db->exec('select openweb_user_minutes_capture()');
            // Never resolve a pending alert by caller ID, number or domain alone.
            $alerts=$db->query("select a.*,m.owner_number,r.config->'users'->m.owner_number->>'email' as recipient
                from v_pbx_user_minute_alerts a join v_pbx_user_minutes m using(domain_uuid,extension_uuid,pool,period_start)
                join v_domains d on d.domain_uuid=a.domain_uuid and d.domain_enabled::text='true'
                join v_pbx_restore r on r.domain_uuid=a.domain_uuid
                where a.queued_at is null
                  and r.config->'users'->m.owner_number->>'extension_uuid'=a.extension_uuid::text
                  and r.config->'users'->m.owner_number->>'enabled'='true'
                  and not exists (select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
                      where s.domain_uuid=a.domain_uuid and not t.enabled)
                order by a.reached_at,a.threshold limit 100 for update of a skip locked")->fetchAll(PDO::FETCH_ASSOC);
            $add=$db->prepare("insert into v_email_queue(email_queue_uuid,domain_uuid,hostname,email_date,email_from,email_to,email_subject,email_body,email_status)
                values(?,?,?,now(),'',?,?,?,'waiting')");
            $mark=$db->prepare("update v_pbx_user_minute_alerts set queued_at=now(),queue_uuid=?
                where domain_uuid=? and extension_uuid=? and pool=? and period_start=? and threshold=? and queued_at is null");
            $count=0;
            foreach ($alerts as $a) {
                $email=$a['recipient']??'';
                if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL) || preg_match('/[\x00-\x1f\x7f]/',$email)) continue;
                $label=self::LABELS[$a['pool']];
                $level=(int)$a['threshold'];
                $extension=htmlspecialchars($a['owner_number'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $month=(new DateTimeImmutable($a['period_start']))->format('F Y');
                $scope=$a['pool']==='combined'?'National and international calls share this allowance.':'Your other calling allowance is separate.';
                $body='<h1>'.$level.'% of your '.$label.' used</h1><p>Extension '.$extension.' reached '.$level.'% of its '
                    .(int)$a['limit_minutes'].' minute allowance for '.$month.'.</p><p>'
                    .($level===100?'This allowance is exhausted. Calls in this category require a new allowance or an increase from your PBX administrator.'
                        :'Check with your PBX administrator if you need more minutes.')
                    .'</p><p>Monthly allowances renew on the first day of the month in your PBX time zone. '.$scope.'</p>';
                $id=uuid();
                $add->execute([$id,$a['domain_uuid'],gethostname(),$email,'OpenWeb PBX · '.$level.'% of your '.$label.' used',$body]);
                $mark->execute([$id,$a['domain_uuid'],$a['extension_uuid'],$a['pool'],$a['period_start'],$level]);
                $count++;
            }
            $db->commit();
            return $count;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}
