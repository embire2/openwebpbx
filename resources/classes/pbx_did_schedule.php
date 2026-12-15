<?php
/** Time-limited destinations in the canonical incoming route. */
class pbx_did_schedule {
    public const LIMIT=20;
    private const LOCAL_FORMAT='Y-m-d\TH:i';

    private static function timezone(array $config): DateTimeZone {
        return new DateTimeZone($config['timezone']??'UTC');
    }

    private static function epoch(mixed $value,DateTimeZone $zone): int {
        if(!is_string($value)||!preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}$/D',$value))
            throw new InvalidArgumentException('Choose dates and times for the start and end of each scheduled destination.');
        $local=DateTimeImmutable::createFromFormat('!'.self::LOCAL_FORMAT,$value,$zone);
        if(!$local||$local->format(self::LOCAL_FORMAT)!==$value)
            throw new InvalidArgumentException('Choose a valid date and time in '.$zone->getName().'.');
        $epoch=$local->getTimestamp();
        // A wall-clock time repeated at the end of daylight saving needs a different input.
        $wall=$epoch+$local->getOffset();
        foreach($zone->getTransitions($epoch-86400,$epoch+86400)?:[] as $transition){
            $candidate=$wall-$transition['offset'];
            if($candidate!==$epoch&&(new DateTimeImmutable('@'.$candidate))->setTimezone($zone)->format(self::LOCAL_FORMAT)===$value)
                throw new InvalidArgumentException('Choose a time outside the repeated daylight-saving hour in '.$zone->getName().'.');
        }
        return $epoch;
    }

    private static function destination(array $row,array $config): array {
        $value=$row['destination']??null;
        if(is_string($value)&&preg_match('/^Extension:([0-9]{2,10})$/D',$value,$matches)){
            $number=$matches[1];
            if(empty($config['users'][$number]['enabled']))throw new InvalidArgumentException('Choose an enabled extension from this PBX.');
            return ['type'=>'Extension','number'=>$number,'external'=>''];
        }
        if($value==='External:'){
            $number=$row['external']??null;
            if(!is_string($number)||!preg_match('/^\+?[0-9]{1,32}$/D',$number))
                throw new InvalidArgumentException('Enter a valid telephone number for each scheduled external destination.');
            return ['type'=>'External','number'=>'','external'=>$number];
        }
        throw new InvalidArgumentException('Choose an extension or external number for each scheduled destination.');
    }

    public static function normalize(mixed $input,array $config): array {
        if(!is_array($input)||!array_is_list($input)||count($input)>self::LIMIT)
            throw new InvalidArgumentException('Supply a list of up to '.self::LIMIT.' scheduled destinations.');
        $zone=self::timezone($config);
        $rows=[];
        foreach($input as $row){
            if(!is_array($row)||array_diff(array_keys($row),['start_at','end_at','destination','external']))
                throw new InvalidArgumentException('Enter a start, end and destination for each scheduled route.');
            $start=self::epoch($row['start_at']??null,$zone);
            $end=self::epoch($row['end_at']??null,$zone);
            if($end<=$start)throw new InvalidArgumentException('Each scheduled destination must end after it starts.');
            $rows[]=['starts_at'=>$start,'ends_at'=>$end,'destination'=>self::destination($row,$config)];
        }
        usort($rows,static fn(array $a,array $b): int=>$a['starts_at']<=>$b['starts_at']);
        $lastEnd=null;
        foreach($rows as $row){
            if($lastEnd!==null&&$row['starts_at']<$lastEnd)
                throw new InvalidArgumentException('Scheduled destinations for this number cannot overlap.');
            $lastEnd=$row['ends_at'];
        }
        return $rows;
    }

    public static function formRows(array $stored,array $config): array {
        $zone=self::timezone($config);
        $rows=[];
        foreach($stored as $row){
            if(!is_int($row['starts_at']??null)||!is_int($row['ends_at']??null)||!is_array($row['destination']??null))continue;
            $dest=$row['destination'];
            $rows[]=[
                'start_at'=>(new DateTimeImmutable('@'.$row['starts_at']))->setTimezone($zone)->format(self::LOCAL_FORMAT),
                'end_at'=>(new DateTimeImmutable('@'.$row['ends_at']))->setTimezone($zone)->format(self::LOCAL_FORMAT),
                'destination'=>($dest['type']??'').':'.($dest['number']??''),
                'external'=>$dest['external']??'',
            ];
        }
        return $rows;
    }

    /** Keep the admin's current-destination preview aligned with the call engine. */
    public static function current(array $rule,array $config,int $now): ?array {
        foreach($rule['scheduled_routes']??[] as $row){
            if(!is_int($row['starts_at']??null)||!is_int($row['ends_at']??null)||$now<$row['starts_at']||$now>=$row['ends_at'])continue;
            $dest=$row['destination']??null;
            if(!is_array($dest))continue;
            try{
                return self::destination(['destination'=>($dest['type']??'').':'.($dest['number']??''),'external'=>$dest['external']??''],$config);
            }catch(InvalidArgumentException){
                // A subsequently unavailable target leaves the usual route in effect.
            }
        }
        return null;
    }
}
