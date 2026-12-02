BEGIN;

CREATE TABLE IF NOT EXISTS v_pbx_hotel_phone_settings (
 domain_uuid uuid PRIMARY KEY REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
 wake_code text NOT NULL DEFAULT '' CHECK(wake_code='' OR wake_code ~ '^\*88[0-9]{3}$'),
 housekeeping_code text NOT NULL DEFAULT '' CHECK(housekeeping_code='' OR housekeeping_code ~ '^\*88[0-9]{3}$'),
 housekeeping_phones uuid[] NOT NULL DEFAULT '{}',
 CHECK(cardinality(housekeeping_phones)<=250),
 CHECK(wake_code='' OR wake_code<>housekeeping_code),
 CHECK(housekeeping_code='' OR cardinality(housekeeping_phones)>0)
);

-- A recognized code remains local even when dialed by an unauthorized phone.
CREATE OR REPLACE FUNCTION openweb_hotel_phone_access(p_domain uuid,p_code text,p_actor uuid,p_number text,p_auth text)
RETURNS text LANGUAGE sql STABLE AS $action$
 SELECT CASE
  WHEN NOT coalesce(d.domain_enabled,false) OR r.domain_uuid IS NULL OR e.extension_uuid IS NULL
    OR EXISTS(SELECT 1 FROM v_pbx_services s JOIN v_pbx_tenants t USING(tenant_uuid) WHERE s.domain_uuid=h.domain_uuid AND NOT t.enabled)
    OR (r.config->'users'->p_number->>'extension_uuid') IS DISTINCT FROM p_actor::text
    OR (r.config->'users'->p_number->>'auth_id') IS DISTINCT FROM p_auth
    OR (r.config->'users'->p_number->>'enabled') IS DISTINCT FROM 'true' THEN 'denied'
  WHEN h.wake_code=p_code THEN 'wake'
  WHEN p_actor=ANY(h.housekeeping_phones) AND NOT EXISTS(
    SELECT 1 FROM v_pbx_hotel_rooms rr WHERE rr.domain_uuid=h.domain_uuid AND rr.number=p_number
  ) THEN 'housekeeping'
  ELSE 'denied'
 END
 FROM v_pbx_hotel_phone_settings h JOIN v_domains d USING(domain_uuid)
 LEFT JOIN v_pbx_restore r USING(domain_uuid)
 LEFT JOIN v_extensions e ON e.domain_uuid=h.domain_uuid AND e.extension_uuid=p_actor
    AND e.extension=p_auth AND e.enabled='true'
 WHERE h.domain_uuid=p_domain AND p_code<>'' AND p_code IN (h.wake_code,h.housekeeping_code)
$action$;

CREATE OR REPLACE FUNCTION openweb_hotel_phone_action(
 p_domain uuid,p_code text,p_actor uuid,p_number text,p_auth text,p_operation text,p_room text,
 p_value text,p_expected text,p_stay text,p_session uuid
)
RETURNS TABLE(outcome text,local_day text,local_digits text,ticket text,stay text)
LANGUAGE plpgsql AS $action$
DECLARE
 access text;
 current_room v_pbx_hotel_rooms%ROWTYPE;
 active_job v_pbx_jobs%ROWTYPE;
 zone text;
 now_at timestamptz;
 local_now timestamp;
 local_time timestamp;
 wake_at timestamptz;
 selection text;
 event_exists boolean;
BEGIN
 -- Serialize against a settings save and against front-desk room/stay changes.
 PERFORM 1 FROM v_pbx_hotel_phone_settings WHERE domain_uuid=p_domain FOR SHARE;
 access := openweb_hotel_phone_access(p_domain,p_code,p_actor,p_number,p_auth);
 IF access IS NULL OR access='denied' OR p_room !~ '^[0-9]{2,10}$' THEN
  RETURN QUERY SELECT 'denied',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 IF access='wake' AND p_room<>p_number THEN
  RETURN QUERY SELECT 'denied',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 SELECT rr.* INTO current_room FROM v_pbx_hotel_rooms rr
 WHERE rr.domain_uuid=p_domain AND rr.number=p_room FOR UPDATE;
 IF NOT FOUND OR (access='wake' AND (NOT current_room.occupied OR current_room.stay_uuid IS NULL)) THEN
  RETURN QUERY SELECT CASE WHEN access='wake' THEN 'vacant' ELSE 'unknown_room' END,''::text,''::text,''::text,''::text;
  RETURN;
 END IF;

 IF access='housekeeping' THEN
  IF p_operation='room' THEN
   RETURN QUERY SELECT 'room_found',''::text,''::text,extract(epoch FROM current_room.updated_at)::text,coalesce(current_room.stay_uuid::text,'');
   RETURN;
  END IF;
  selection := CASE p_value WHEN '1' THEN 'clean' WHEN '2' THEN 'dirty' WHEN '3' THEN 'inspected' WHEN '4' THEN 'maintenance' END;
  IF p_operation<>'status' OR selection IS NULL THEN
   RETURN QUERY SELECT 'invalid',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  IF current_room.stay_uuid::text IS DISTINCT FROM nullif(p_stay,'') THEN
   RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  SELECT EXISTS(SELECT 1 FROM v_pbx_hotel_events ev WHERE ev.event_uuid=p_session AND ev.domain_uuid=p_domain
    AND ev.room_number=p_room AND ev.action='phone_room_status' AND ev.detail=selection||' by phone '||p_number) INTO event_exists;
  IF event_exists THEN
   RETURN QUERY SELECT 'saved',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  IF extract(epoch FROM current_room.updated_at)::text IS DISTINCT FROM p_expected THEN
   RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  -- One input session can save a room status at most once.
  INSERT INTO v_pbx_hotel_events(event_uuid,domain_uuid,room_number,action,detail)
  VALUES(p_session,p_domain,p_room,'phone_room_status',selection||' by phone '||p_number) ON CONFLICT DO NOTHING;
  IF NOT FOUND THEN
   RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  UPDATE v_pbx_hotel_rooms SET room_status=selection,updated_at=clock_timestamp() WHERE domain_uuid=p_domain AND number=p_room;
  RETURN QUERY SELECT 'saved',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;

 SELECT r.config->>'timezone' INTO zone FROM v_pbx_restore r WHERE r.domain_uuid=p_domain;
 IF zone IS NULL OR NOT EXISTS(SELECT 1 FROM pg_timezone_names z WHERE z.name=zone) THEN
  RETURN QUERY SELECT 'unavailable',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;

 -- No work or former-guest information is exposed across a checkout or room move.
 IF p_operation IN ('schedule','cancel') AND current_room.stay_uuid::text IS DISTINCT FROM p_stay THEN
  RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 SELECT j.* INTO active_job FROM v_pbx_jobs j WHERE j.domain_uuid=p_domain AND j.kind='wakeup'
  AND j.queue_number='' AND j.target_number=p_room AND j.hotel_stay_uuid=current_room.stay_uuid
  AND j.state IN ('waiting','starting','calling');

 now_at := statement_timestamp();
 local_now := now_at AT TIME ZONE zone;
 IF p_operation='review' THEN
  IF active_job.job_uuid IS NULL THEN
   RETURN QUERY SELECT 'no_wake',''::text,''::text,''::text,current_room.stay_uuid::text;
  ELSE
   local_time := active_job.due_at AT TIME ZONE zone;
   RETURN QUERY SELECT CASE WHEN active_job.state='calling' THEN 'in_progress' ELSE 'wake_found' END,
     lower(to_char(local_time,'FMDay')),to_char(local_time,'HH24MI'),active_job.job_uuid::text,current_room.stay_uuid::text;
  END IF;
  RETURN;
 END IF;
 IF p_operation='cancel' THEN
  UPDATE v_pbx_jobs SET state='cancelled',last_result='Cancelled from room phone',updated_at=clock_timestamp(),
     lease_until=NULL,agent_number=NULL,call_uuid=NULL
   WHERE domain_uuid=p_domain AND kind='wakeup' AND queue_number='' AND target_number=p_room
    AND hotel_stay_uuid=current_room.stay_uuid AND job_uuid::text=p_expected AND state IN ('waiting','starting');
  IF NOT FOUND THEN
   RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
   RETURN;
  END IF;
  INSERT INTO v_pbx_hotel_events(domain_uuid,event_uuid,room_number,action,detail)
  VALUES(p_domain,gen_random_uuid(),p_room,'phone_wake_cancel','Cancelled from room phone');
  RETURN QUERY SELECT 'cancelled',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 IF p_operation NOT IN ('quote','schedule') OR p_value !~ '^([01][0-9]|2[0-3])[0-5][0-9]$' THEN
  RETURN QUERY SELECT 'invalid',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 IF active_job.job_uuid IS NOT NULL THEN
  RETURN QUERY SELECT 'already_set',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 local_time := date_trunc('day',local_now) + make_interval(hours=>left(p_value,2)::int,mins=>right(p_value,2)::int);
 IF local_time<=local_now THEN local_time:=local_time+interval '1 day'; END IF;
 wake_at:=local_time AT TIME ZONE zone;
 -- Spring-forward times must round-trip. On a fall-back day PostgreSQL selects
 -- the standard-time (later) occurrence of an ambiguous local wall-clock time.
 IF (wake_at AT TIME ZONE zone)<>local_time OR wake_at<=now_at THEN
  RETURN QUERY SELECT 'invalid',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 IF p_operation='quote' THEN
  RETURN QUERY SELECT 'wake_quote',lower(to_char(local_time,'FMDay')),p_value,extract(epoch FROM wake_at)::text,current_room.stay_uuid::text;
  RETURN;
 END IF;
 IF extract(epoch FROM wake_at)::text IS DISTINCT FROM p_expected THEN
  RETURN QUERY SELECT 'changed',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 INSERT INTO v_pbx_jobs(job_uuid,domain_uuid,kind,target_number,internal_target,request_key,due_at,expires_at,hotel_stay_uuid)
 VALUES(gen_random_uuid(),p_domain,'wakeup',p_room,true,'wakeup/phone/'||p_session::text,wake_at,wake_at+interval '20 minutes',current_room.stay_uuid)
 ON CONFLICT DO NOTHING;
 IF NOT FOUND THEN
  RETURN QUERY SELECT 'already_set',''::text,''::text,''::text,''::text;
  RETURN;
 END IF;
 INSERT INTO v_pbx_hotel_events(domain_uuid,event_uuid,room_number,action,detail)
 VALUES(p_domain,gen_random_uuid(),p_room,'phone_wake_schedule',to_char(local_time,'YYYY-MM-DD HH24:MI')||' '||zone);
 RETURN QUERY SELECT 'saved',''::text,''::text,''::text,''::text;
END
$action$;

COMMIT;
