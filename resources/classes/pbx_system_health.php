<?php
/** Read-only system checks and an allowlisted diagnostic export. */
final class pbx_system_health {
    public function __construct(private PDO $db) {}

    private static function check(string $id,string $title,string $state,string $message,string $next='',array $detail=[]): array {
        return ['id'=>$id,'title'=>$title,'state'=>$state,'message'=>$message,'next_step'=>$next]+$detail;
    }

    public function snapshot(string $domain,bool $allowInstanceDetails=true): array {
        if ($domain!==($_SESSION['domain_uuid']??null) || !(new pbx_staff_access($this->db,$domain))->owner()) {
            throw new DomainException('PBX administrator access is required.');
        }
        $query=$this->db->prepare("select d.domain_name,h.checked_at,h.available
            from v_domains d join v_pbx_restore r using(domain_uuid)
            left join v_pbx_phone_health_state h using(domain_uuid)
            where d.domain_uuid=? and d.domain_enabled='true'
            and not exists(select 1 from v_pbx_services s join v_pbx_tenants t using(tenant_uuid)
                where s.domain_uuid=d.domain_uuid and not t.enabled)");
        $query->execute([$domain]);
        $scope=$query->fetch(PDO::FETCH_ASSOC);
        if (!$scope) throw new DomainException('This PBX is unavailable.');
        $now=time();
        $checks=[
            self::check('database','Configuration database','success','The PBX could read its configuration.'),
            self::core(),
            self::observer($scope,$now),
            self::certificate(self::certificateProbe(self::certificateHost(
                (string)$scope['domain_name'],pbx_paths::host(),$_SERVER['HTTP_HOST']??null
            )),$now),
        ];
        $instance=$allowInstanceDetails&&(new pbx_backups($this->db))->canView();
        if ($instance) {
            $checks[]=self::volume('state-storage','System storage',pbx_paths::state());
            $checks[]=self::volume('phone-storage','Phone media storage',pbx_paths::storage());
            $checks[]=$this->backup($now);
        }
        return ['schema'=>1,'checked_at'=>gmdate('c',$now),'scope'=>$instance?'instance':'pbx','checks'=>$checks];
    }

    private static function core(): array {
        $transport=stream_context_create(['http'=>['timeout'=>0.8,'follow_location'=>0]]);
        $raw=@file_get_contents('http://127.0.0.1:8087/health',false,$transport,0,16385);
        $body=is_string($raw)&&strlen($raw)<=16384?json_decode($raw,true,16):null;
        return match (is_array($body)?($body['state']??null):null) {
            'Running'=>self::check('core','PBX background service','success','The background service is responding.'),
            'Registration required','Setup required'=>self::check('core','PBX background service','warning',
                'The background service is responding and setup still needs attention.','Ask the instance administrator to finish server setup.'),
            default=>self::check('core','PBX background service','danger',
                'The background service did not confirm readiness.','Ask the instance administrator to review service health and any running maintenance.')
        };
    }

    public static function observer(array $row,int $now): array {
        $checked=is_string($row['checked_at']??null)?strtotime($row['checked_at']):false;
        if ($checked===false || $checked>$now+30 || $checked<=$now-pbx_phone_health::FRESH_SECONDS) {
            return self::check('observer','Phone service monitor','unavailable',
                'A recent phone check is unavailable.','Ask the instance administrator to check the monitoring service.');
        }
        $stamp=['last_checked_at'=>gmdate('c',$checked)];
        if (!filter_var($row['available']??false,FILTER_VALIDATE_BOOLEAN)) {
            return self::check('observer','Phone service monitor','warning',
                'The phone monitor could not confirm all phone or security checks.',
                'Review open phone incidents and check the phone service.',$stamp);
        }
        return self::check('observer','Phone service monitor','success','The phone monitor completed its recent checks.','',$stamp);
    }

    public static function certificateHost(string $domain,string $portal,mixed $requestHost): string {
        // A shared HTTPS portal can serve an active PBX whose SIP realm differs.
        // Accept only the configured portal or the selected PBX's own host.
        $host=is_string($requestHost)?strtolower($requestHost):'';
        if (str_ends_with($host,':443')) $host=substr($host,0,-4);
        return in_array($host,[strtolower($domain),strtolower($portal)],true)?$host:$domain;
    }

    private static function certificateProbe(string $host): ?array {
        // The host comes from the selected PBX record. It controls only SNI and
        // name verification. The probe always connects to the local listener.
        if (!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || !str_contains($host,'.') || strlen($host)>253) return null;
        foreach ([true,false] as $verify) {
            $context=stream_context_create(['ssl'=>[
                'peer_name'=>$host,'SNI_enabled'=>true,'capture_peer_cert'=>true,
                'verify_peer'=>$verify,'verify_peer_name'=>$verify,
            ]]);
            $socket=@stream_socket_client('tls://127.0.0.1:443',$code,$error,0.65,STREAM_CLIENT_CONNECT,$context);
            if (!is_resource($socket)) continue;
            $cert=stream_context_get_options($socket)['ssl']['peer_certificate']??null;
            fclose($socket);
            $info=$cert instanceof OpenSSLCertificate?openssl_x509_parse($cert):false;
            if (is_array($info) && is_int($info['validTo_time_t']??null)) {
                return ['expires_at'=>$info['validTo_time_t'],'trusted'=>$verify];
            }
        }
        return null;
    }

    public static function certificate(?array $certificate,int $now): array {
        $title='PBX HTTPS certificate';
        if ($certificate===null) return self::check('https',$title,'unavailable',
            'The local HTTPS certificate could not be checked.','Ask the instance administrator to review the PBX HTTPS listener.');
        $expires=$certificate['expires_at'];
        $stamp=['expires_at'=>gmdate('c',$expires)];
        $renew='Ask the instance administrator to review certificate renewal and the PBX hostname.';
        if ($expires<=$now) return self::check('https',$title,'danger','The presented HTTPS certificate has expired.',$renew,$stamp);
        if ($certificate['trusted']!==true) return self::check('https',$title,'danger',
            'The local HTTPS check could not verify this certificate for the PBX hostname.',$renew,$stamp);
        if ($expires<=$now+14*86400) return self::check('https',$title,'warning',
            'The HTTPS certificate expires within 14 days.',$renew,$stamp);
        return self::check('https',$title,'success','The local HTTPS listener presented a trusted certificate for this PBX.','',$stamp);
    }

    private static function volume(string $id,string $title,string $path): array {
        return self::storage($id,$title,@disk_free_space($path),@disk_total_space($path));
    }

    public static function storage(string $id,string $title,int|float|false $free,int|float|false $total): array {
        if ($free===false || $total===false || $total<=0 || $free<0 || $free>$total) {
            return self::check($id,$title,'unavailable','Storage capacity could not be read.','Check the storage volume.');
        }
        $available=(int)floor($free*100/$total);
        $state=match(true) {
            $available<3 || $free<1073741824=>'danger',
            $available<10 || $free<5368709120=>'warning',
            default=>'success',
        };
        return self::check($id,$title,$state,'Available capacity: '.$available.'%.',
            $state==='success'?'':'Review backup and media retention before freeing space or expanding the volume.',
            ['free_percent'=>$available,'free_gib'=>round($free/1073741824,1)]);
    }

    private function backup(int $now): array {
        try {
            $row=$this->db->query("select s.enabled,j.state,j.updated_at,b.completed_at,b.remote_status
                from v_pbx_backup_settings s join v_pbx_backup_status j using(singleton)
                left join lateral (select completed_at,remote_status from v_pbx_backups
                    where status='ready' order by completed_at desc nulls last limit 1) b on true
                where s.singleton=1")->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) { $row=false; }
        return self::backupState($row?:null,$now);
    }

    public static function backupState(?array $row,int $now): array {
        $title='Scheduled instance backups';
        if ($row===null) return self::check('backup',$title,'unavailable',
            'The backup monitor could not be read.','Open Backups to review the service.');
        $last=is_string($row['completed_at']??null)?strtotime($row['completed_at']):false;
        $updated=is_string($row['updated_at']??null)?strtotime($row['updated_at']):false;
        $stamp=$last===false?[]:['last_completed_at'=>gmdate('c',$last)];
        $state=$row['state']??'';
        $next='Open Backups to review the saved schedule and the latest result.';
        if ($state==='failed') return self::check('backup',$title,'danger','The latest backup operation failed.',$next,$stamp);
        if (in_array($state,['creating','checking','sending'],true)) {
            if ($updated===false || $updated<=$now-600) return self::check('backup',$title,'warning',
                'The latest backup operation has stopped reporting progress.',$next,$stamp);
            return self::check('backup',$title,'success','A backup operation is reporting progress.','',$stamp);
        }
        if (!filter_var($row['enabled']??false,FILTER_VALIDATE_BOOLEAN)) {
            return self::check('backup',$title,'disabled','Scheduled backups are off.',$next,$stamp);
        }
        if ($last===false || $last>$now+30 || $last<=$now-29*3600) {
            return self::check('backup',$title,'warning','No ready backup was recorded in the expected daily window.',$next,$stamp);
        }
        if (($row['remote_status']??null)==='failed') {
            return self::check('backup',$title,'warning','A local backup completed. Its remote copy failed.',$next,$stamp);
        }
        return self::check('backup',$title,'success','A recent encrypted backup is recorded.','',$stamp);
    }
}
