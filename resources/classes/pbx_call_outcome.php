<?php
/** One interpretation of the switch record for ingestion and older history. */
final class pbx_call_outcome {
    private static function result(string $status, ?bool $answered, int $start=0, ?int $seconds=0): array {
        return ['status'=>$status,'answered'=>$answered,'connected_epoch'=>$start,'talk_seconds'=>$seconds];
    }

    public static function native(array $r): array {
        $status=strtolower((string)($r['status']??''));
        $cause=strtoupper((string)($r['hangup_cause']??''));
        $app=(string)($r['last_app']??'');
        $arg=(string)($r['last_arg']??'');
        $action=(string)($r['voicemail_action']??'');
        $missed=$status==='missed'||filter_var($r['missed_call']??false,FILTER_VALIDATE_BOOLEAN);
        $leg=!empty($r['bridge_uuid']);
        // Earlier releases kept the voicemail application's final playback but
        // discarded the mailbox action. An answered media channel can be a prompt.
        $legacyGreeting=!$leg && $action==='' && (
            ($app==='lua' && $arg==='app.lua voicemail' && $missed) ||
            ($app==='playback' && $missed && ($arg==='silence_stream://200'||str_starts_with($arg,'phrase:voicemail')))
        );
        if($action==='check')return self::result('Mailbox access',false);
        if($action==='save'||$status==='voicemail'||filter_var($r['voicemail_message']??false,FILTER_VALIDATE_BOOLEAN)||$legacyGreeting)
            return self::result('Voicemail',false);

        $start=(int)($r['start_epoch']??0);
        $end=(int)($r['end_epoch']??0);
        $bridge=max((int)($r['bridge_epoch']??0),(int)($r['cc_queue_answered_epoch']??0));
        $explicit=$bridge>0 && $bridge>=$start && $bridge<=$end;
        // A bridge UUID can also be allocated to a failed dial attempt.
        if(!$missed && ($explicit || ($leg && $status==='answered'))) {
            $when=$explicit?$bridge:(int)($r['answer_epoch']??0);
            $duration=$when>0 && $when>=$start && $end>=$when ? $end-$when : null;
            if(!$explicit && isset($r['billsec'])) {
                $billed=max(0,(int)$r['billsec']);
                $duration=min($duration??$billed,$billed);
            }
            $hold=max(0,(int)($r['hold_accum_seconds']??0));
            return self::result('Answered',true,$when,$duration===null?null:max(0,$duration-$hold));
        }
        if($status==='busy'||$cause==='USER_BUSY')return self::result('Busy',false);
        if($cause==='CALL_REJECTED')return self::result('Declined',false);
        if($status==='cancelled'||$cause==='ORIGINATOR_CANCEL')return self::result('Cancelled',false);
        if($missed)return self::result('Missed',false);
        if($status==='failed')return self::result('Failed',false);
        if($status==='no_answer'||in_array($cause,['NO_ANSWER','NO_USER_RESPONSE'],true))return self::result('No answer',false);
        return self::result('Unconfirmed',null,0,null);
    }

    /** Restored history has no switch leg. Retain only what its timestamps establish. */
    public static function historical(array $h): array {
        $answer=!empty($h['answer_time'])?strtotime($h['answer_time']):false;
        $end=!empty($h['end_time'])?strtotime($h['end_time']):false;
        $status=strtoupper((string)$h['end_status']);
        if($status==='VOICEMAIL')return self::result('Voicemail',false);
        if($status==='5'||$h['call_type']==='1')return self::result('Missed',false);
        if($answer!==false && $end!==false && $answer<=$end && in_array($status,['0','ANSWERED'],true))
            return self::result('Answered',true,$answer,$end-$answer);
        return self::native(['hangup_cause'=>$status,'status'=>$status]);
    }
}
