BEGIN;

CREATE TABLE IF NOT EXISTS v_pbx_hotel_minibar_items (
 domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
 item_code text NOT NULL CHECK(item_code ~ '^[A-Z0-9][A-Z0-9_-]{0,31}$'),
 item_name text NOT NULL CHECK(length(item_name) BETWEEN 1 AND 80),
 enabled boolean NOT NULL DEFAULT true,
 updated_at timestamptz NOT NULL DEFAULT now(),
 updated_by uuid NOT NULL,
 PRIMARY KEY(domain_uuid,item_code)
);

CREATE TABLE IF NOT EXISTS v_pbx_hotel_minibar_stays (
 domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
 stay_uuid uuid NOT NULL,
 folio_reference text NOT NULL CHECK(folio_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,95}$'),
 PRIMARY KEY(domain_uuid,stay_uuid)
);

CREATE TABLE IF NOT EXISTS v_pbx_hotel_minibar_charges (
 domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
 event_uuid uuid NOT NULL,
 stay_uuid uuid NOT NULL,
 stay_started_at timestamptz NOT NULL,
 room_number text NOT NULL CHECK(room_number ~ '^[0-9]{1,10}$'),
 item_code text NOT NULL CHECK(item_code ~ '^[A-Z0-9][A-Z0-9_-]{0,31}$'),
 item_name text NOT NULL CHECK(length(item_name) BETWEEN 1 AND 80),
 quantity integer NOT NULL CHECK(quantity BETWEEN 1 AND 99),
 submitted_by uuid NOT NULL,
 phone_session_uuid uuid,
 phone_ticket text CHECK(phone_ticket ~ '^[0-9]{1,8}$'),
 created_at timestamptz NOT NULL DEFAULT now(),
 posted_at timestamptz,
 posting_reference text CHECK(posting_reference ~ '^[A-Za-z0-9][A-Za-z0-9._:-]{0,95}$'),
 PRIMARY KEY(domain_uuid,event_uuid),
 FOREIGN KEY(domain_uuid,stay_uuid) REFERENCES v_pbx_hotel_minibar_stays(domain_uuid,stay_uuid) ON DELETE CASCADE,
 CHECK((posted_at IS NULL) = (posting_reference IS NULL)),
 CHECK((phone_session_uuid IS NULL) = (phone_ticket IS NULL))
);
CREATE INDEX IF NOT EXISTS pbx_minibar_pending
 ON v_pbx_hotel_minibar_charges(domain_uuid,created_at,event_uuid) WHERE posted_at IS NULL;
CREATE INDEX IF NOT EXISTS pbx_minibar_room_activity
 ON v_pbx_hotel_minibar_charges(domain_uuid,room_number,created_at DESC,event_uuid);

CREATE UNIQUE INDEX IF NOT EXISTS pbx_minibar_phone_session
 ON v_pbx_hotel_minibar_charges(domain_uuid,phone_session_uuid) WHERE phone_session_uuid IS NOT NULL;

CREATE OR REPLACE FUNCTION openweb_hotel_minibar_phone_available(
 p_domain uuid,p_code text,p_actor uuid,p_number text,p_auth text,p_room text,p_stay uuid
) RETURNS text LANGUAGE sql STABLE AS $function$
 SELECT CASE WHEN openweb_hotel_phone_access(p_domain,p_code,p_actor,p_number,p_auth)='housekeeping'
  AND EXISTS(SELECT 1 FROM v_pbx_hotel_rooms r JOIN v_pbx_hotel_minibar_stays s USING(domain_uuid,stay_uuid)
             WHERE r.domain_uuid=p_domain AND r.number=p_room AND r.stay_uuid=p_stay AND r.occupied)
  AND EXISTS(SELECT 1 FROM v_pbx_hotel_minibar_items i
             WHERE i.domain_uuid=p_domain AND i.enabled AND i.item_code ~ '^[0-9]{1,4}$')
 THEN 'yes' ELSE 'no' END
$function$;

CREATE OR REPLACE FUNCTION openweb_hotel_minibar_phone_record(
 p_domain uuid,p_code text,p_actor uuid,p_number text,p_auth text,p_room text,p_stay uuid,
 p_item text,p_quantity integer,p_ticket text,p_session uuid
) RETURNS text LANGUAGE plpgsql AS $function$
DECLARE
 event_id uuid;
 stay_start timestamptz;
 label text;
 prior v_pbx_hotel_minibar_charges%ROWTYPE;
BEGIN
 PERFORM 1 FROM v_pbx_hotel_phone_settings WHERE domain_uuid=p_domain FOR SHARE;
 IF openweb_hotel_phone_access(p_domain,p_code,p_actor,p_number,p_auth) IS DISTINCT FROM 'housekeeping' THEN
  RETURN 'denied';
 END IF;
 IF p_stay IS NULL OR p_session IS NULL OR p_room IS NULL OR p_room !~ '^[0-9]{1,10}$'
    OR p_item IS NULL OR p_item !~ '^[0-9]{1,4}$' OR p_quantity IS NULL OR p_quantity NOT BETWEEN 1 AND 99
    OR p_ticket IS NULL OR p_ticket !~ '^[0-9]{1,8}$' THEN
  RETURN 'invalid';
 END IF;

 -- Both the browser and the handset lock the event before locking its room.
 -- The receipt number allows a staff member to retry after a call drops.
 event_id := substring(encode(sha256(convert_to('hotel-minibar-phone:'||p_domain::text||':'||
              p_stay::text||':'||p_ticket,'UTF8')),'hex'),1,32)::uuid;
 PERFORM pg_advisory_xact_lock(hashtextextended('hotel-minibar:'||p_domain::text||':'||event_id::text,0));
 SELECT checked_in_at INTO stay_start FROM v_pbx_hotel_rooms
 WHERE domain_uuid=p_domain AND number=p_room AND occupied AND stay_uuid=p_stay FOR UPDATE;
 IF stay_start IS NULL THEN
  RETURN 'changed';
 END IF;

 SELECT * INTO prior FROM v_pbx_hotel_minibar_charges WHERE domain_uuid=p_domain AND event_uuid=event_id;
 IF FOUND THEN
  IF prior.phone_ticket=p_ticket AND prior.stay_uuid=p_stay AND prior.item_code=p_item AND prior.quantity=p_quantity THEN
   RETURN 'saved';
  END IF;
  RETURN 'changed';
 END IF;
 IF NOT EXISTS(SELECT 1 FROM v_pbx_hotel_minibar_stays WHERE domain_uuid=p_domain AND stay_uuid=p_stay) THEN
  RETURN 'changed';
 END IF;
 SELECT item_name INTO label FROM v_pbx_hotel_minibar_items
 WHERE domain_uuid=p_domain AND item_code=p_item AND enabled FOR SHARE;
 IF NOT FOUND THEN
  RETURN 'invalid';
 END IF;

 INSERT INTO v_pbx_hotel_minibar_charges(domain_uuid,event_uuid,stay_uuid,stay_started_at,room_number,
     item_code,item_name,quantity,submitted_by,phone_session_uuid,phone_ticket)
 VALUES(p_domain,event_id,p_stay,stay_start,p_room,p_item,label,p_quantity,p_actor,p_session,p_ticket)
 ON CONFLICT DO NOTHING;
 RETURN CASE WHEN FOUND THEN 'saved' ELSE 'changed' END;
END
$function$;

COMMIT;
